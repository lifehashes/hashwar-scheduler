<?php
declare(strict_types=1);

/**
 * rebuild_glyph_stats.php
 *
 * Rebuilds:
 *  - hshwr_glyph_career     (aggregated career stats per glyph)
 *  - hshwr_glyph_series_log (per-series log per glyph)
 *
 * Weekly series grand finales (phase_id = 3) remain `entry_kind = 'SERIES'`
 * (reserving `PLAYOFF` strictly for actual postseason playoff events if merged
 * later), and no synthetic `group_label = 'F'` is injected.
 *
 * Medal assignment uses `series_participants` (`phase_id = 3`) as the source of
 * truth for grand finale tournaments:
 *  - MATCH 1/1 winner -> GOLD, loser -> SILVER
 *  - MATCH 1/2 and MATCH 2/2 losers -> BRONZE (2 per completed series)
 *
 * Finale qualification is derived from phase membership in `series_participants`:
 *  - In `phase_id = 3` AND in `phase_id = 2` -> REDEMPTION
 *  - In `phase_id = 3` AND NOT in `phase_id = 2` -> DIRECT
 *
 * Supports both CLI and temporary browser-bypass execution.
 */

include_once __DIR__ . '/../../../priv/db_conf_laniakea.php';

$isCli = (PHP_SAPI === 'cli');

// Temporary browser bypass flag for local/restricted hosting triggers.
// Remove or gate behind proper auth/CSRF once CLI/token triggers are restored.
$allowBrowserBypass = true;

if (!$isCli) {
    header('Content-Type: text/plain; charset=utf-8');

    if (!$allowBrowserBypass) {
        http_response_code(403);
        exit("Forbidden: browser execution disabled.\n");
    }

    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }

    $bypassParam = $_GET['bypass'] ?? '1';
    if ($bypassParam !== '1' && $bypassParam !== 'true') {
        http_response_code(400);
        exit("Missing bypass flag.\n");
    }
}

/**
 * Normalize glyph names with a collation-safe key so accent/case variants
 * merge consistently in PHP and do not collide on MySQL PRIMARY/UNIQUE keys.
 */
function canonicalGlyphKey(string $name): string
{
    $upper = trim($name);
    if ($upper === '') {
        return '';
    }

    if (function_exists('mb_strtoupper')) {
        $upper = mb_strtoupper($upper, 'UTF-8');
    } else {
        $upper = strtoupper($upper);
    }

    $upper = preg_replace('/\s+/u', ' ', $upper) ?? $upper;

    if (class_exists('Normalizer')) {
        $decomposed = Normalizer::normalize($upper, Normalizer::FORM_D);
        if ($decomposed !== false) {
            $upper = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $upper;
        }
    }

    $translit = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $upper);
    if (is_string($translit) && $translit !== '') {
        $upper = $translit;
    }

    $upper = preg_replace('/\s+/', ' ', strtoupper(trim($upper))) ?? strtoupper(trim($upper));
    return $upper;
}

function normalizeGlyphName(string $name): string
{
    $key = canonicalGlyphKey($name);
    if ($key !== '') {
        return $key;
    }

    $fallback = trim($name);
    if (function_exists('mb_strtoupper')) {
        return mb_strtoupper($fallback, 'UTF-8');
    }
    return strtoupper($fallback);
}

function getDbPdo(): PDO
{
    global $pdo;
    if (isset($pdo) && $pdo instanceof PDO) {
        return $pdo;
    }

    if (function_exists('db')) {
        $conn = db();
        if ($conn instanceof PDO) {
            return $conn;
        }
    }

    throw new RuntimeException('No PDO database handle available.');
}

/**
 * @param array<string, array<string, mixed>> $career
 * @return array<string, mixed>
 */
function &ensureCareerEntry(array &$career, string $glyphName): array
{
    $key = normalizeGlyphName($glyphName);
    if (!isset($career[$key])) {
        $career[$key] = [
            'glyph_name'            => $key,
            'series_count'          => 0,
            'gold_count'            => 0,
            'silver_count'          => 0,
            'bronze_count'          => 0,
            'playoff_appearances'   => 0,
            'playoff_wins'          => 0,
            'direct_qual_count'     => 0,
            'redemption_qual_count' => 0,
            'last_series_id'        => null,
            'last_schedule_id'      => null,
        ];
    }
    return $career[$key];
}

function qualRank(string $qual): int
{
    return match (strtoupper($qual)) {
        'DIRECT'     => 2,
        'REDEMPTION' => 1,
        default      => 0,
    };
}

/**
 * @param array<string, array<string, mixed>> $logs
 * @return array<string, mixed>
 */
function &ensureLogEntry(
    array &$logs,
    string $glyphName,
    string $entryKind,
    int $scheduleId,
    int $seriesId,
    ?string $groupLabel
): array {
    $normGlyph = normalizeGlyphName($glyphName);
    $scopeKey  = $entryKind . ':' . $scheduleId . ':' . $seriesId;
    $key       = $normGlyph . '|' . $scopeKey;

    if (!isset($logs[$key])) {
        $logs[$key] = [
            'glyph_name'           => $normGlyph,
            'schedule_id'          => $scheduleId > 0 ? $scheduleId : null,
            'series_id'            => $seriesId > 0 ? $seriesId : null,
            'entry_kind'           => $entryKind,
            'scope_key'            => $scopeKey,
            'group_label'          => ($groupLabel !== null && $groupLabel !== '') ? $groupLabel : null,
            'finale_qualification' => 'NONE',
            'medal'                => 'NONE',
            'is_playoff_winner'    => 0,
        ];
    } elseif ($logs[$key]['group_label'] === null && $groupLabel !== null && $groupLabel !== '') {
        $logs[$key]['group_label'] = $groupLabel;
    }

    return $logs[$key];
}

function medalRank(string $medal): int
{
    return match (strtoupper($medal)) {
        'GOLD'   => 3,
        'SILVER' => 2,
        'BRONZE' => 1,
        default  => 0,
    };
}

try {
    $pdo = getDbPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // -------------------------------------------------------------------------
    // 1. Load schedule metadata (actual columns: entry_kind, start_date, end_date)
    // -------------------------------------------------------------------------
    $scheduleRows = $pdo->query("
        SELECT
            id,
            season_year,
            entry_kind,
            series_code,
            start_date,
            end_date
        FROM `hshwr_schedule`
        ORDER BY start_date ASC, id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $scheduleBySeries = [];
    $scheduleById     = [];
    foreach ($scheduleRows as $row) {
        $schedId  = (int)$row['id'];
        $seriesId = (int)preg_replace('/\D+/', '', (string)$row['series_code']);
        $scheduleById[$schedId] = $row;
        if ($seriesId > 0 && !isset($scheduleBySeries[$seriesId])) {
            $scheduleBySeries[$seriesId] = $row;
        }
    }

    // -------------------------------------------------------------------------
    // 2. Load participants & tournament mappings from series_participants
    // -------------------------------------------------------------------------
    $participantRows = $pdo->query("
        SELECT
            series_id,
            tournament_id,
            glyph_name,
            group_label,
            phase_id,
            status
        FROM `series_participants`
        WHERE glyph_name IS NOT NULL
          AND TRIM(glyph_name) <> ''
        ORDER BY series_id ASC, phase_id ASC, id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    /** @var array<int, array<int, bool>> $finaleTournamentsBySeries */
    $finaleTournamentsBySeries = [];
    /** @var array<int, array<string, bool>> $phase2GlyphsBySeries */
    $phase2GlyphsBySeries = [];
    /** @var array<int, array<string, bool>> $phase3GlyphsBySeries */
    $phase3GlyphsBySeries = [];
    /** @var array<int, int> $tournamentToSeries */
    $tournamentToSeries = [];
    /** @var array<string, array<string, mixed>> $career */
    $career = [];
    /** @var array<string, array<string, mixed>> $logs */
    $logs = [];
    /** @var array<string, bool> $seenSeriesParticipation */
    $seenSeriesParticipation = [];

    foreach ($participantRows as $p) {
        $seriesId     = (int)$p['series_id'];
        $tournamentId = (int)$p['tournament_id'];
        $phaseId      = (int)$p['phase_id'];
        $rawGroup     = isset($p['group_label']) ? trim((string)$p['group_label']) : '';
        $groupLabel   = ($rawGroup !== '' && strtoupper($rawGroup) !== 'F') ? $rawGroup : null;
        $glyph        = normalizeGlyphName((string)$p['glyph_name']);

        if ($glyph === '' || $seriesId <= 0) {
            continue;
        }

        if ($tournamentId > 0) {
            $tournamentToSeries[$tournamentId] = $seriesId;
        }

        if ($phaseId === 2) {
            $phase2GlyphsBySeries[$seriesId][$glyph] = true;
        } elseif ($phaseId === 3) {
            $phase3GlyphsBySeries[$seriesId][$glyph] = true;
            if ($tournamentId > 0) {
                $finaleTournamentsBySeries[$seriesId][$tournamentId] = true;
            }
        }

        $schedRow  = $scheduleBySeries[$seriesId] ?? null;
        $schedId   = $schedRow ? (int)$schedRow['id'] : 0;
        // Weekly series finales (phase_id = 3) remain SERIES entries; reserve PLAYOFF
        // strictly for dedicated postseason playoff schedules if ever merged.
        $schedKind = strtoupper((string)($schedRow['entry_kind'] ?? 'SERIES'));
        $entryKind = ($schedKind === 'PLAYOFF') ? 'PLAYOFF' : 'SERIES';

        $cEntry = &ensureCareerEntry($career, $glyph);

        $participationKey = $glyph . '|' . $seriesId;
        if (!isset($seenSeriesParticipation[$participationKey])) {
            $seenSeriesParticipation[$participationKey] = true;
            $cEntry['series_count']++;
        }

        if ($cEntry['last_series_id'] === null || $seriesId >= (int)$cEntry['last_series_id']) {
            $cEntry['last_series_id'] = $seriesId;
            if ($schedId > 0) {
                $cEntry['last_schedule_id'] = $schedId;
            }
        }

        $lEntry = &ensureLogEntry($logs, $glyph, $entryKind, $schedId, $seriesId, $groupLabel);
        unset($cEntry, $lEntry);
    }

    // Derive finale_qualification strictly from phase_id = 3 vs phase_id = 2 membership.
    foreach ($logs as &$entry) {
        $seriesId = (int)($entry['series_id'] ?? 0);
        $glyph    = (string)($entry['glyph_name'] ?? '');
        if ($seriesId <= 0 || $glyph === '') {
            continue;
        }

        if (isset($phase3GlyphsBySeries[$seriesId][$glyph])) {
            $qual = isset($phase2GlyphsBySeries[$seriesId][$glyph]) ? 'REDEMPTION' : 'DIRECT';
            if (qualRank($qual) > qualRank((string)$entry['finale_qualification'])) {
                $entry['finale_qualification'] = $qual;
            }
        }
    }
    unset($entry);

    // -------------------------------------------------------------------------
    // 3. Aggregate match & round totals across tournaments
    // -------------------------------------------------------------------------
    $matchRows = $pdo->query("
        SELECT
            m.id AS match_id,
            m.tournament_id,
            m.match_designation,
            m.p1_glyph_name,
            m.p2_glyph_name,
            COALESCE(SUM(mr.p1_final_score), 0) AS p1_score,
            COALESCE(SUM(mr.p2_final_score), 0) AS p2_score
        FROM `matches` m
        LEFT JOIN `match_rounds` mr
            ON mr.match_id = m.id
        GROUP BY
            m.id,
            m.tournament_id,
            m.match_designation,
            m.p1_glyph_name,
            m.p2_glyph_name
        ORDER BY m.tournament_id ASC, m.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    /** @var array<int, array<int, array<string, mixed>>> $matchesByTournament */
    $matchesByTournament = [];

    foreach ($matchRows as $m) {
        $tournamentId = (int)$m['tournament_id'];
        $p1Glyph      = normalizeGlyphName((string)$m['p1_glyph_name']);
        $p2Glyph      = normalizeGlyphName((string)$m['p2_glyph_name']);
        $p1Score      = (int)$m['p1_score'];
        $p2Score      = (int)$m['p2_score'];
        $designation  = (string)$m['match_designation'];

        $matchesByTournament[$tournamentId][] = [
            'match_id'          => (int)$m['match_id'],
            'tournament_id'     => $tournamentId,
            'match_designation' => $designation,
            'p1_glyph'          => $p1Glyph,
            'p2_glyph'          => $p2Glyph,
            'p1_score'          => $p1Score,
            'p2_score'          => $p2Score,
        ];

        $seriesId  = $tournamentToSeries[$tournamentId] ?? 0;
        $schedRow  = $scheduleBySeries[$seriesId] ?? null;
        $isPlayoff = (strtoupper((string)($schedRow['entry_kind'] ?? 'SERIES')) === 'PLAYOFF');

        if ($isPlayoff && $p1Score !== $p2Score) {
            $winner = ($p1Score > $p2Score) ? $p1Glyph : $p2Glyph;
            if ($winner !== '') {
                $cWin = &ensureCareerEntry($career, $winner);
                $cWin['playoff_wins']++;
                unset($cWin);
            }
        }
    }

    // -------------------------------------------------------------------------
    // 4. Assign medals strictly from phase_id = 3 finale tournaments
    //    - MATCH 1/1: winner = GOLD, loser = SILVER
    //    - MATCH 1/2 & MATCH 2/2: losers = BRONZE
    // -------------------------------------------------------------------------
    $medalsAssigned = ['GOLD' => 0, 'SILVER' => 0, 'BRONZE' => 0];
    $finaleWarnings = [];

    foreach ($finaleTournamentsBySeries as $seriesId => $tournamentMap) {
        $schedRow  = $scheduleBySeries[$seriesId] ?? null;
        $schedId   = $schedRow ? (int)$schedRow['id'] : 0;
        $schedKind = strtoupper((string)($schedRow['entry_kind'] ?? 'SERIES'));
        $entryKind = ($schedKind === 'PLAYOFF') ? 'PLAYOFF' : 'SERIES';

        foreach (array_keys($tournamentMap) as $tournamentId) {
            $tMatches = $matchesByTournament[$tournamentId] ?? [];
            if (empty($tMatches)) {
                $finaleWarnings[] = "Series {$seriesId} finale tournament {$tournamentId} has no matches.";
                continue;
            }

            $seriesBronzeGlyphs = [];

            foreach ($tMatches as $m) {
                $desig   = strtoupper($m['match_designation']);
                $p1      = $m['p1_glyph'];
                $p2      = $m['p2_glyph'];
                $p1Score = $m['p1_score'];
                $p2Score = $m['p2_score'];

                if ($p1 === '' || $p2 === '' || $p1Score === $p2Score) {
                    continue;
                }

                $winner = ($p1Score > $p2Score) ? $p1 : $p2;
                $loser  = ($p1Score > $p2Score) ? $p2 : $p1;

                if (str_contains($desig, 'MATCH 1/1')) {
                    $wLog = &ensureLogEntry($logs, $winner, $entryKind, $schedId, $seriesId, null);
                    if (medalRank((string)$wLog['medal']) < medalRank('GOLD')) {
                        $wLog['medal'] = 'GOLD';
                    }
                    if ($entryKind === 'PLAYOFF') {
                        $wLog['is_playoff_winner'] = 1;
                    }
                    $medalsAssigned['GOLD']++;
                    unset($wLog);

                    $lLog = &ensureLogEntry($logs, $loser, $entryKind, $schedId, $seriesId, null);
                    if (medalRank((string)$lLog['medal']) < medalRank('SILVER')) {
                        $lLog['medal'] = 'SILVER';
                    }
                    $medalsAssigned['SILVER']++;
                    unset($lLog);
                } elseif (str_contains($desig, 'MATCH 1/2') || str_contains($desig, 'MATCH 2/2')) {
                    $bLog = &ensureLogEntry($logs, $loser, $entryKind, $schedId, $seriesId, null);
                    if (medalRank((string)$bLog['medal']) < medalRank('BRONZE')) {
                        $bLog['medal'] = 'BRONZE';
                    }
                    $medalsAssigned['BRONZE']++;
                    $seriesBronzeGlyphs[$loser] = true;
                    unset($bLog);
                }
            }

            if (count($seriesBronzeGlyphs) !== 2) {
                $finaleWarnings[] = sprintf(
                    'Series %d (tournament %d) produced %d distinct bronze glyph(s): %s',
                    $seriesId,
                    $tournamentId,
                    count($seriesBronzeGlyphs),
                    implode(', ', array_keys($seriesBronzeGlyphs))
                );
            }
        }
    }

    // -------------------------------------------------------------------------
    // 5. Roll up medal & qualification counts from logs into career stats
    // -------------------------------------------------------------------------
    $seenQualBySeries = [];
    foreach ($logs as $entry) {
        $glyph  = (string)$entry['glyph_name'];
        $medal  = (string)$entry['medal'];
        $qual   = (string)$entry['finale_qualification'];
        $series = (int)($entry['series_id'] ?? 0);
        $cEntry = &ensureCareerEntry($career, $glyph);

        if ($medal === 'GOLD') {
            $cEntry['gold_count']++;
        } elseif ($medal === 'SILVER') {
            $cEntry['silver_count']++;
        } elseif ($medal === 'BRONZE') {
            $cEntry['bronze_count']++;
        }

        if ($qual === 'DIRECT' || $qual === 'REDEMPTION') {
            $qKey = $glyph . '|' . $series . '|' . $qual;
            if (!isset($seenQualBySeries[$qKey])) {
                $seenQualBySeries[$qKey] = true;
                if ($qual === 'DIRECT') {
                    $cEntry['direct_qual_count']++;
                } else {
                    $cEntry['redemption_qual_count']++;
                }
            }
        }
        unset($cEntry);
    }

    // -------------------------------------------------------------------------
    // 6. Transactional rebuild write into hshwr_glyph_career & hshwr_glyph_series_log
    // -------------------------------------------------------------------------
    $pdo->beginTransaction();

    $pdo->exec('DELETE FROM `hshwr_glyph_series_log`');
    $pdo->exec('DELETE FROM `hshwr_glyph_career`');

    $insertCareer = $pdo->prepare("
        INSERT INTO `hshwr_glyph_career` (
            `glyph_name`,
            `series_count`,
            `gold_count`,
            `silver_count`,
            `bronze_count`,
            `playoff_appearances`,
            `playoff_wins`,
            `direct_qual_count`,
            `redemption_qual_count`,
            `last_series_id`,
            `last_schedule_id`
        ) VALUES (
            :glyph_name,
            :series_count,
            :gold_count,
            :silver_count,
            :bronze_count,
            :playoff_appearances,
            :playoff_wins,
            :direct_qual_count,
            :redemption_qual_count,
            :last_series_id,
            :last_schedule_id
        )
        ON DUPLICATE KEY UPDATE
            `series_count`          = `series_count` + VALUES(`series_count`),
            `gold_count`            = `gold_count` + VALUES(`gold_count`),
            `silver_count`          = `silver_count` + VALUES(`silver_count`),
            `bronze_count`          = `bronze_count` + VALUES(`bronze_count`),
            `playoff_appearances`   = `playoff_appearances` + VALUES(`playoff_appearances`),
            `playoff_wins`          = `playoff_wins` + VALUES(`playoff_wins`),
            `direct_qual_count`     = `direct_qual_count` + VALUES(`direct_qual_count`),
            `redemption_qual_count` = `redemption_qual_count` + VALUES(`redemption_qual_count`),
            `last_series_id`        = GREATEST(COALESCE(`last_series_id`, 0), COALESCE(VALUES(`last_series_id`), 0)),
            `last_schedule_id`      = GREATEST(COALESCE(`last_schedule_id`, 0), COALESCE(VALUES(`last_schedule_id`), 0))
    ");

    foreach ($career as $row) {
        $insertCareer->execute([
            ':glyph_name'            => $row['glyph_name'],
            ':series_count'          => $row['series_count'],
            ':gold_count'            => $row['gold_count'],
            ':silver_count'          => $row['silver_count'],
            ':bronze_count'          => $row['bronze_count'],
            ':playoff_appearances'   => $row['playoff_appearances'],
            ':playoff_wins'          => $row['playoff_wins'],
            ':direct_qual_count'     => $row['direct_qual_count'],
            ':redemption_qual_count' => $row['redemption_qual_count'],
            ':last_series_id'        => $row['last_series_id'],
            ':last_schedule_id'      => $row['last_schedule_id'],
        ]);
    }

    $insertLog = $pdo->prepare("
        INSERT INTO `hshwr_glyph_series_log` (
            `glyph_name`,
            `schedule_id`,
            `series_id`,
            `entry_kind`,
            `scope_key`,
            `group_label`,
            `finale_qualification`,
            `medal`,
            `is_playoff_winner`
        ) VALUES (
            :glyph_name,
            :schedule_id,
            :series_id,
            :entry_kind,
            :scope_key,
            :group_label,
            :finale_qualification,
            :medal,
            :is_playoff_winner
        )
    ");

    foreach ($logs as $entry) {
        $insertLog->execute([
            ':glyph_name'           => $entry['glyph_name'],
            ':schedule_id'          => $entry['schedule_id'],
            ':series_id'            => $entry['series_id'],
            ':entry_kind'           => $entry['entry_kind'],
            ':scope_key'            => $entry['scope_key'],
            ':group_label'          => $entry['group_label'],
            ':finale_qualification' => $entry['finale_qualification'],
            ':medal'                => $entry['medal'],
            ':is_playoff_winner'    => $entry['is_playoff_winner'],
        ]);
    }

    $pdo->commit();

    echo "OK: Rebuilt glyph career stats.\n";
    echo "Career rows: " . count($career) . "\n";
    echo "Log rows:    " . count($logs) . "\n";
    echo sprintf(
        "Medals assigned: GOLD=%d, SILVER=%d, BRONZE=%d\n",
        $medalsAssigned['GOLD'],
        $medalsAssigned['SILVER'],
        $medalsAssigned['BRONZE']
    );

    if (!empty($finaleWarnings)) {
        echo "Warnings:\n";
        foreach ($finaleWarnings as $w) {
            echo "  - {$w}\n";
        }
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
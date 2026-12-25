<?php
declare(strict_types=1);

/**
 * rebuild_glyph_stats.php
 *
 * Rebuilds:
 *  - hshwr_glyph_career     (aggregated career stats per glyph)
 *  - hshwr_glyph_series_log (per-series log per glyph)
 *
 * Supports CLI execution, gated browser-bypass execution, and direct
 * in-process invocation via rebuildGlyphStats(PDO $pdo).
 */

if (!defined('HSHWR_REBUILD_SKIP_BOOTSTRAP')) {
    include_once __DIR__ . '/../../../priv/db_conf_laniakea.php';

    $isCli = (PHP_SAPI === 'cli');

    // Temporary browser bypass flag for standalone triggers; disable once
    // internal/API triggers are verified in production.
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
}

/**
 * Normalize glyph names with a collation-safe key so accent/case variants
 * merge consistently in PHP and do not collide on MySQL PRIMARY/UNIQUE keys.
 */
function hshwrCanonicalGlyphKey(string $name): string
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

    return preg_replace('/\s+/', ' ', strtoupper(trim($upper))) ?? strtoupper(trim($upper));
}

function hshwrNormalizeGlyphName(string $name): string
{
    $key = hshwrCanonicalGlyphKey($name);
    if ($key !== '') {
        return $key;
    }

    $fallback = trim($name);
    if (function_exists('mb_strtoupper')) {
        return mb_strtoupper($fallback, 'UTF-8');
    }
    return strtoupper($fallback);
}

/**
 * @param array<string, array<string, mixed>> $career
 * @return array<string, mixed>
 */
function &hshwrEnsureCareerEntry(array &$career, string $glyphName): array
{
    $key = hshwrNormalizeGlyphName($glyphName);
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

function hshwrQualRank(string $qual): int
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
function &hshwrEnsureLogEntry(
    array &$logs,
    string $glyphName,
    string $entryKind,
    int $scheduleId,
    int $seriesId,
    ?string $groupLabel
): array {
    $normGlyph = hshwrNormalizeGlyphName($glyphName);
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

function hshwrMedalRank(string $medal): int
{
    return match (strtoupper($medal)) {
        'GOLD'   => 3,
        'SILVER' => 2,
        'BRONZE' => 1,
        default  => 0,
    };
}

/**
 * Rebuilds hshwr_glyph_career and hshwr_glyph_series_log from canonical
 * hshwr_series_participants, hshwr_series, hshwr_schedule, matches, and match_rounds.
 *
 * @return array<string, mixed>
 */
function rebuildGlyphStats(PDO $pdo): array
{
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // 1. Load schedule + series metadata
    $scheduleRows = $pdo->query("
        SELECT
            hs.id AS schedule_id,
            hs.season_year,
            hs.entry_kind,
            hs.series_code,
            hs.start_date,
            hs.end_date,
            s.id AS hshwr_series_id
        FROM `hshwr_schedule` hs
        LEFT JOIN `hshwr_series` s
            ON s.schedule_id = hs.id
        ORDER BY hs.start_date ASC, hs.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $scheduleBySeriesId = [];
    $scheduleById       = [];
    $seriesIdByHshwrId  = [];

    foreach ($scheduleRows as $row) {
        $schedId       = (int)$row['schedule_id'];
        $hshwrSeriesId = !empty($row['hshwr_series_id']) ? (int)$row['hshwr_series_id'] : 0;
        $seriesCodeNum = (int)preg_replace('/\D+/', '', (string)($row['series_code'] ?? ''));
        $seriesId      = $seriesCodeNum > 0 ? $seriesCodeNum : ($hshwrSeriesId > 0 ? $hshwrSeriesId : $schedId);

        $scheduleById[$schedId] = $row;
        if ($hshwrSeriesId > 0) {
            $seriesIdByHshwrId[$hshwrSeriesId] = $seriesId;
        }
        if ($seriesId > 0 && !isset($scheduleBySeriesId[$seriesId])) {
            $scheduleBySeriesId[$seriesId] = $row;
        }
    }

    // 2. Load canonical participants from hshwr_series_participants
    $participantRows = $pdo->query("
        SELECT
            hsp.hshwr_series_id,
            hsp.schedule_id,
            hsp.tournament_id,
            hsp.glyph_name,
            hsp.glyph_key,
            hsp.group_label,
            hsp.phase_id,
            hsp.status,
            hs.id AS resolved_schedule_id,
            hs.entry_kind AS sched_entry_kind,
            hs.series_code AS sched_series_code,
            s.series_type AS series_type
        FROM `hshwr_series_participants` hsp
        LEFT JOIN `hshwr_series` s
            ON s.id = hsp.hshwr_series_id
        LEFT JOIN `hshwr_schedule` hs
            ON hs.id = COALESCE(s.schedule_id, hsp.schedule_id)
        WHERE COALESCE(hsp.status, 'active') <> 'inactive'
          AND (
              (hsp.glyph_name IS NOT NULL AND TRIM(hsp.glyph_name) <> '')
              OR (hsp.glyph_key IS NOT NULL AND TRIM(hsp.glyph_key) <> '')
          )
        ORDER BY COALESCE(s.schedule_id, hsp.schedule_id) ASC, hsp.phase_id ASC, hsp.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    /** @var array<int, array<int, bool>> $finaleTournamentsBySeries */
    $finaleTournamentsBySeries = [];
    /** @var array<int, array<string, bool>> $phase2GlyphsBySeries */
    $phase2GlyphsBySeries = [];
    /** @var array<int, array<string, bool>> $phase3GlyphsBySeries */
    $phase3GlyphsBySeries = [];
    /** @var array<int, int> $tournamentToSeries */
    $tournamentToSeries = [];
    /** @var array<int, int> $tournamentToSchedule */
    $tournamentToSchedule = [];
    /** @var array<string, array<string, mixed>> $career */
    $career = [];
    /** @var array<string, array<string, mixed>> $logs */
    $logs = [];
    /** @var array<string, bool> $seenSeriesParticipation */
    $seenSeriesParticipation = [];
    /** @var array<string, bool> $seenPlayoffAppearance */
    $seenPlayoffAppearance = [];

    foreach ($participantRows as $p) {
        $hshwrSeriesId = (int)($p['hshwr_series_id'] ?? 0);
        $schedId       = (int)($p['resolved_schedule_id'] ?? $p['schedule_id'] ?? 0);
        $tournamentId  = (int)($p['tournament_id'] ?? 0);
        $phaseId       = (int)($p['phase_id'] ?? 0);
        $rawGroup      = isset($p['group_label']) ? trim((string)$p['group_label']) : '';
        $isFinaleRow   = ($phaseId === 3 || strcasecmp($rawGroup, 'f') === 0);
        $groupLabel    = ($rawGroup !== '' && strcasecmp($rawGroup, 'f') !== 0) ? $rawGroup : null;

        $rawName = trim((string)($p['glyph_name'] ?? ''));
        if ($rawName === '') {
            $rawName = trim((string)($p['glyph_key'] ?? ''));
        }
        $glyph = hshwrNormalizeGlyphName($rawName);
        if ($glyph === '') {
            continue;
        }

        $codeNum  = (int)preg_replace('/\D+/', '', (string)($p['sched_series_code'] ?? ''));
        $seriesId = $codeNum > 0
            ? $codeNum
            : ($seriesIdByHshwrId[$hshwrSeriesId] ?? ($hshwrSeriesId > 0 ? $hshwrSeriesId : $schedId));

        if ($seriesId <= 0) {
            continue;
        }

        if ($tournamentId > 0) {
            $tournamentToSeries[$tournamentId]   = $seriesId;
            $tournamentToSchedule[$tournamentId] = $schedId;
        }

        if ($phaseId === 2) {
            $phase2GlyphsBySeries[$seriesId][$glyph] = true;
        } elseif ($isFinaleRow) {
            $phase3GlyphsBySeries[$seriesId][$glyph] = true;
            if ($tournamentId > 0) {
                $finaleTournamentsBySeries[$seriesId][$tournamentId] = true;
            }
        }

        $schedKind = strtoupper((string)($p['sched_entry_kind'] ?? $p['series_type'] ?? 'SERIES'));
        $entryKind = ($schedKind === 'PLAYOFF') ? 'PLAYOFF' : 'SERIES';

        $cEntry = &hshwrEnsureCareerEntry($career, $glyph);

        $scopeToken = $schedId > 0 ? "sched:{$schedId}" : "series:{$seriesId}";
        $participationKey = $glyph . '|' . $scopeToken;
        if (!isset($seenSeriesParticipation[$participationKey])) {
            $seenSeriesParticipation[$participationKey] = true;
            if ($entryKind === 'PLAYOFF') {
                $cEntry['playoff_appearances']++;
                $seenPlayoffAppearance[$participationKey] = true;
            } else {
                $cEntry['series_count']++;
            }
        } elseif ($entryKind === 'PLAYOFF' && !isset($seenPlayoffAppearance[$participationKey])) {
            $seenPlayoffAppearance[$participationKey] = true;
            $cEntry['playoff_appearances']++;
        }

        if ($cEntry['last_series_id'] === null || $seriesId >= (int)$cEntry['last_series_id']) {
            $cEntry['last_series_id'] = $seriesId;
            if ($schedId > 0) {
                $cEntry['last_schedule_id'] = $schedId;
            }
        }

        $lEntry = &hshwrEnsureLogEntry($logs, $glyph, $entryKind, $schedId, $seriesId, $groupLabel);
        unset($cEntry, $lEntry);
    }

    // Derive finale_qualification strictly from phase 3 / 'f' vs phase 2 membership.
    foreach ($logs as &$entry) {
        $seriesId = (int)($entry['series_id'] ?? 0);
        $glyph    = (string)($entry['glyph_name'] ?? '');
        if ($seriesId <= 0 || $glyph === '') {
            continue;
        }

        if (isset($phase3GlyphsBySeries[$seriesId][$glyph])) {
            $qual = isset($phase2GlyphsBySeries[$seriesId][$glyph]) ? 'REDEMPTION' : 'DIRECT';
            if (hshwrQualRank($qual) > hshwrQualRank((string)$entry['finale_qualification'])) {
                $entry['finale_qualification'] = $qual;
            }
        }
    }
    unset($entry);

    // 3. Aggregate match & round totals across tournaments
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
        $p1Glyph      = hshwrNormalizeGlyphName((string)$m['p1_glyph_name']);
        $p2Glyph      = hshwrNormalizeGlyphName((string)$m['p2_glyph_name']);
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

        $seriesId = $tournamentToSeries[$tournamentId] ?? 0;
        $schedId  = $tournamentToSchedule[$tournamentId] ?? 0;
        $schedRow = $scheduleById[$schedId] ?? ($scheduleBySeriesId[$seriesId] ?? null);
        $isPlayoff = (strtoupper((string)($schedRow['entry_kind'] ?? 'SERIES')) === 'PLAYOFF');

        if ($isPlayoff && $p1Score !== $p2Score) {
            $winner = ($p1Score > $p2Score) ? $p1Glyph : $p2Glyph;
            if ($winner !== '') {
                $cWin = &hshwrEnsureCareerEntry($career, $winner);
                $cWin['playoff_wins']++;
                unset($cWin);
            }
        }
    }

    // 4. Assign medals strictly from finale tournaments
    //    - 1/1: winner = GOLD, loser = SILVER
    //    - 1/2 & 2/2: losers = BRONZE
    $medalsAssigned = ['GOLD' => 0, 'SILVER' => 0, 'BRONZE' => 0];
    $finaleWarnings = [];

    foreach ($finaleTournamentsBySeries as $seriesId => $tournamentMap) {
        foreach (array_keys($tournamentMap) as $tournamentId) {
            $schedId   = $tournamentToSchedule[$tournamentId] ?? 0;
            $schedRow  = $scheduleById[$schedId] ?? ($scheduleBySeriesId[$seriesId] ?? null);
            $schedKind = strtoupper((string)($schedRow['entry_kind'] ?? 'SERIES'));
            $entryKind = ($schedKind === 'PLAYOFF') ? 'PLAYOFF' : 'SERIES';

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

                if (str_contains($desig, '1/1')) {
                    $wLog = &hshwrEnsureLogEntry($logs, $winner, $entryKind, $schedId, $seriesId, null);
                    if (hshwrMedalRank((string)$wLog['medal']) < hshwrMedalRank('GOLD')) {
                        $wLog['medal'] = 'GOLD';
                    }
                    if ($entryKind === 'PLAYOFF') {
                        $wLog['is_playoff_winner'] = 1;
                    }
                    $medalsAssigned['GOLD']++;
                    unset($wLog);

                    $lLog = &hshwrEnsureLogEntry($logs, $loser, $entryKind, $schedId, $seriesId, null);
                    if (hshwrMedalRank((string)$lLog['medal']) < hshwrMedalRank('SILVER')) {
                        $lLog['medal'] = 'SILVER';
                    }
                    $medalsAssigned['SILVER']++;
                    unset($lLog);
                } elseif (str_contains($desig, '1/2') || str_contains($desig, '2/2')) {
                    $bLog = &hshwrEnsureLogEntry($logs, $loser, $entryKind, $schedId, $seriesId, null);
                    if (hshwrMedalRank((string)$bLog['medal']) < hshwrMedalRank('BRONZE')) {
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

    // 5. Roll up medal & qualification counts from logs into career stats
    $seenQualBySeries = [];
    foreach ($logs as $entry) {
        $glyph  = (string)$entry['glyph_name'];
        $medal  = (string)$entry['medal'];
        $qual   = (string)$entry['finale_qualification'];
        $scope  = (string)$entry['scope_key'];
        $cEntry = &hshwrEnsureCareerEntry($career, $glyph);

        if ($medal === 'GOLD') {
            $cEntry['gold_count']++;
        } elseif ($medal === 'SILVER') {
            $cEntry['silver_count']++;
        } elseif ($medal === 'BRONZE') {
            $cEntry['bronze_count']++;
        }

        if ($qual === 'DIRECT' || $qual === 'REDEMPTION') {
            $qKey = $glyph . '|' . $scope . '|' . $qual;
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

    // 6. Transactional rebuild write into hshwr_glyph_career & hshwr_glyph_series_log
    $pdo->beginTransaction();

    try {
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
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'career_rows'     => count($career),
        'log_rows'        => count($logs),
        'medals_assigned' => $medalsAssigned,
        'warnings'        => $finaleWarnings,
    ];
}

if (!defined('HSHWR_REBUILD_SKIP_BOOTSTRAP')) {
    try {
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new RuntimeException('No PDO database handle available.');
        }

        $summary = rebuildGlyphStats($pdo);

        echo "OK: Rebuilt glyph career stats.\n";
        echo "Career rows: " . $summary['career_rows'] . "\n";
        echo "Log rows:    " . $summary['log_rows'] . "\n";
        echo sprintf(
            "Medals assigned: GOLD=%d, SILVER=%d, BRONZE=%d\n",
            $summary['medals_assigned']['GOLD'],
            $summary['medals_assigned']['SILVER'],
            $summary['medals_assigned']['BRONZE']
        );

        if (!empty($summary['warnings'])) {
            echo "Warnings:\n";
            foreach ($summary['warnings'] as $w) {
                echo "  - {$w}\n";
            }
        }
    } catch (Throwable $e) {
        http_response_code(500);
        echo "ERROR: " . $e->getMessage() . "\n";
        exit(1);
    }
}
<?php
header('Content-Type: application/json');

include_once __DIR__ . '/../../../priv/db_conf_laniakea.php';

$hshwrSeriesId = (isset($_GET['hshwr_series_id']) && ctype_digit((string)$_GET['hshwr_series_id']))
    ? (int)$_GET['hshwr_series_id'] : 0;
$scheduleId = (isset($_GET['schedule_id']) && ctype_digit((string)$_GET['schedule_id']))
    ? (int)$_GET['schedule_id'] : 0;
$legacySeriesId = (isset($_GET['series_id']) && ctype_digit((string)$_GET['series_id']))
    ? (int)$_GET['series_id'] : 0;

$phaseId = isset($_GET['phaseId']) ? (int)$_GET['phaseId'] : (isset($_GET['phase_id']) ? (int)$_GET['phase_id'] : 1);
if (!in_array($phaseId, [1, 2, 3], true)) {
    $phaseId = 1;
}

if ($hshwrSeriesId <= 0 && $scheduleId <= 0 && $legacySeriesId <= 0) {
    echo json_encode(['success' => false, 'error' => 'Missing or invalid hshwr_series_id, schedule_id, or series_id parameter']);
    exit;
}

if (!isset($pdo)) {
    echo json_encode(['success' => false, 'error' => 'Database connection failed ($pdo not set)']);
    exit;
}

/**
 * Normalizes glyph names across hshwr_series_participants, matches, and GLYPHREG.BATTLE_NAME
 * (handles case differences, underscores vs spaces, and whitespace).
 */
function norm_glyph_key(string $s): string {
    $s = str_replace("\xC2\xA0", ' ', $s);
    $s = str_replace('_', ' ', $s);
    $s = preg_replace('/\s+/', ' ', trim($s));
    return strtoupper($s);
}

try {
    $seriesCode = null;

    // Resolve canonical hshwr_series_id + schedule_id + series_code
    if ($hshwrSeriesId > 0) {
        $resStmt = $pdo->prepare("
            SELECT s.id AS hshwr_series_id, s.schedule_id, hs.series_code
            FROM `hshwr_series` s
            LEFT JOIN `hshwr_schedule` hs ON hs.id = s.schedule_id
            WHERE s.id = ?
            LIMIT 1
        ");
        $resStmt->execute([$hshwrSeriesId]);
        $row = $resStmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $hshwrSeriesId = (int)$row['hshwr_series_id'];
            $scheduleId    = (int)($row['schedule_id'] ?? $scheduleId);
            $seriesCode    = $row['series_code'] ?? null;
        }
    }

    if ($hshwrSeriesId <= 0 && $scheduleId > 0) {
        $resStmt = $pdo->prepare("
            SELECT s.id AS hshwr_series_id, hs.id AS schedule_id, hs.series_code
            FROM `hshwr_schedule` hs
            LEFT JOIN `hshwr_series` s ON s.schedule_id = hs.id
            WHERE hs.id = ?
            ORDER BY s.id DESC
            LIMIT 1
        ");
        $resStmt->execute([$scheduleId]);
        $row = $resStmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $hshwrSeriesId = !empty($row['hshwr_series_id']) ? (int)$row['hshwr_series_id'] : 0;
            $scheduleId    = (int)$row['schedule_id'];
            $seriesCode    = $row['series_code'] ?? null;
        }
    }

    if ($hshwrSeriesId <= 0 && $legacySeriesId > 0) {
        $resStmt = $pdo->prepare("
            SELECT s.id AS hshwr_series_id, hs.id AS schedule_id, hs.series_code
            FROM `hshwr_series` s
            JOIN `hshwr_schedule` hs ON hs.id = s.schedule_id
            WHERE hs.entry_kind = 'SERIES'
              AND CAST(hs.series_code AS UNSIGNED) = ?
            ORDER BY hs.season_year DESC, s.id DESC
            LIMIT 1
        ");
        $resStmt->execute([$legacySeriesId]);
        $row = $resStmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $hshwrSeriesId = (int)$row['hshwr_series_id'];
            $scheduleId    = (int)$row['schedule_id'];
            $seriesCode    = $row['series_code'] ?? null;
        }
    }

    if ($hshwrSeriesId <= 0 && $scheduleId <= 0) {
        echo json_encode(['success' => false, 'error' => 'Unable to resolve series in hshwr_series / hshwr_schedule']);
        exit;
    }

    $scopeCol    = $hshwrSeriesId > 0 ? 'hshwr_series_id' : 'schedule_id';
    $scopeVal    = $hshwrSeriesId > 0 ? $hshwrSeriesId : $scheduleId;
    $displayCode = $seriesCode ?: ($legacySeriesId > 0 ? (string)$legacySeriesId : (string)$scopeVal);

    // 1. Fetch participants for the requested phase (1 = Groups A-D, 2 = Redemption KO A-D, 3 = Finale KO 'F')
    if ($phaseId === 3) {
        $stmtPart = $pdo->prepare("
            SELECT
                id,
                tournament_id,
                glyph_name,
                group_label,
                mode
            FROM `hshwr_series_participants`
            WHERE {$scopeCol} = :scope_id
              AND (phase_id = '3' OR LOWER(TRIM(group_label)) = 'f')
              AND status = 'active'
            ORDER BY id ASC
        ");
        $stmtPart->execute([':scope_id' => $scopeVal]);
    } else {
        $stmtPart = $pdo->prepare("
            SELECT
                id,
                tournament_id,
                glyph_name,
                group_label,
                mode
            FROM `hshwr_series_participants`
            WHERE {$scopeCol} = :scope_id
              AND phase_id = :phase_id
              AND status = 'active'
            ORDER BY group_label ASC, id ASC
        ");
        $stmtPart->execute([
            ':scope_id' => $scopeVal,
            ':phase_id' => (string)$phaseId
        ]);
    }

    $participants = $stmtPart->fetchAll(PDO::FETCH_ASSOC);

    if (empty($participants)) {
        echo json_encode([
            'success' => false,
            'error'   => "No active phase {$phaseId} participants found for {$scopeCol}={$scopeVal}"
        ]);
        exit;
    }

    $groups = [];
    $tournamentIds = [];
    $participantKeys = [];

    foreach ($participants as $row) {
        $gLabel = ($phaseId === 3) ? 'F' : strtoupper(trim((string)$row['group_label']));
        if ($gLabel === '') {
            $gLabel = ($phaseId === 3) ? 'F' : 'A';
        }

        $tId = (int)$row['tournament_id'];
        $gName = trim((string)$row['glyph_name']);

        if (!isset($groups[$gLabel])) {
            $groups[$gLabel] = [
                'group_label'   => $gLabel,
                'tournament_id' => $tId,
                'participants'  => [],
                'matches'       => []
            ];
        }
        if ($tId > 0 && !in_array($tId, $tournamentIds, true)) {
            $tournamentIds[] = $tId;
        }

        $groups[$gLabel]['participants'][] = [
            'glyph_name' => $gName,
            'mode'       => strtoupper(trim((string)($row['mode'] ?? 'BALANCED'))),
            'owner'      => 'SYSTEM',
            'bin'        => '',
            'hash'       => '',
            'series'     => 0,
            'gold'       => 0,
            'silver'     => 0,
            'bronze'     => 0
        ];

        $participantKeys[norm_glyph_key($gName)] = true;
    }

    // 2. Fetch GLYPHREG metadata (BATTLE_NAME, OWNER, BIN, HASH)
    $glyphMetaMap = [];
    $glyphStmt = $pdo->query("SELECT * FROM `GLYPHREG`");
    while ($gRow = $glyphStmt->fetch(PDO::FETCH_ASSOC)) {
        $lowerRow = array_change_key_case($gRow, CASE_LOWER);
        $rawName = $lowerRow['battle_name'] ?? $lowerRow['glyph_name'] ?? $lowerRow['name'] ?? '';
        $k = norm_glyph_key((string)$rawName);
        if ($k !== '' && isset($participantKeys[$k])) {
            $ownerVal = preg_replace('/\s+/', ' ', trim((string)($lowerRow['owner'] ?? '')));
            $glyphMetaMap[$k] = [
                'owner' => $ownerVal !== '' ? $ownerVal : 'SYSTEM',
                'bin'   => trim((string)($lowerRow['bin'] ?? '')),
                'hash'  => trim((string)($lowerRow['hash'] ?? ''))
            ];
        }
    }

    // 3. Fetch participation counts per glyph across series (canonical schema)
    $seriesCounts = [];
    $partCountStmt = $pdo->query("
        SELECT
            glyph_name,
            COUNT(DISTINCT COALESCE(
                NULLIF(CAST(hshwr_series_id AS CHAR), '0'),
                CONCAT('sched:', schedule_id)
            )) AS series_count
        FROM `hshwr_series_participants`
        WHERE phase_id = '1'
        GROUP BY glyph_name
    ");
    while ($cRow = $partCountStmt->fetch(PDO::FETCH_ASSOC)) {
        $k = norm_glyph_key((string)($cRow['glyph_name'] ?? ''));
        if ($k !== '') {
            $seriesCounts[$k] = ($seriesCounts[$k] ?? 0) + (int)$cRow['series_count'];
        }
    }

    // 4. Fetch historical medals (gold / silver / bronze from phase 3 / finale matches)
    $medals = [];
    $initMedal = function ($k) use (&$medals) {
        if (!isset($medals[$k])) {
            $medals[$k] = ['gold' => 0, 'silver' => 0, 'bronze' => 0];
        }
    };

    $finaleStmt = $pdo->query("
        SELECT DISTINCT
            COALESCE(NULLIF(hshwr_series_id, 0), schedule_id) AS series_key,
            tournament_id
        FROM `hshwr_series_participants`
        WHERE (phase_id = '3' OR LOWER(TRIM(group_label)) = 'f')
          AND tournament_id IS NOT NULL
          AND tournament_id > 0
    ");
    $finales = $finaleStmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($finales)) {
        $fMatchStmt = $pdo->prepare("
            SELECT
                m.id AS match_id,
                m.match_designation,
                m.p1_glyph_name AS p1,
                m.p2_glyph_name AS p2,
                COALESCE(SUM(mr.p1_final_score), 0) AS total_p1,
                COALESCE(SUM(mr.p2_final_score), 0) AS total_p2
            FROM `matches` m
            LEFT JOIN `match_rounds` mr ON m.id = mr.match_id
            WHERE m.tournament_id = :tournament_id
            GROUP BY m.id, m.match_designation, m.p1_glyph_name, m.p2_glyph_name
        ");

        foreach ($finales as $fin) {
            $fMatchStmt->execute([':tournament_id' => $fin['tournament_id']]);
            $fMatches = $fMatchStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($fMatches as $fm) {
                $k1 = norm_glyph_key((string)($fm['p1'] ?? ''));
                $k2 = norm_glyph_key((string)($fm['p2'] ?? ''));
                $s1 = (float)$fm['total_p1'];
                $s2 = (float)$fm['total_p2'];

                if ($s1 > $s2) {
                    $winner = $k1; $loser = $k2;
                } elseif ($s2 > $s1) {
                    $winner = $k2; $loser = $k1;
                } else {
                    continue;
                }

                if ($winner !== '') $initMedal($winner);
                if ($loser !== '')  $initMedal($loser);

                $desig = strtoupper((string)$fm['match_designation']);
                if (strpos($desig, '1/1') !== false) {
                    if ($winner !== '') $medals[$winner]['gold']++;
                    if ($loser !== '')  $medals[$loser]['silver']++;
                } elseif (strpos($desig, '1/2') !== false || strpos($desig, '2/2') !== false) {
                    if ($loser !== '')  $medals[$loser]['bronze']++;
                }
            }
        }
    }

    // Enrich each participant with card metadata
    foreach ($groups as &$gData) {
        foreach ($gData['participants'] as &$p) {
            $k = norm_glyph_key($p['glyph_name']);
            $meta = $glyphMetaMap[$k] ?? ['owner' => 'SYSTEM', 'bin' => '', 'hash' => ''];
            $m = $medals[$k] ?? ['gold' => 0, 'silver' => 0, 'bronze' => 0];

            $p['owner']  = $meta['owner'];
            $p['bin']    = $meta['bin'];
            $p['hash']   = $meta['hash'];
            $p['series'] = $seriesCounts[$k] ?? 0;
            $p['gold']   = $m['gold'];
            $p['silver'] = $m['silver'];
            $p['bronze'] = $m['bronze'];
        }
        unset($p);
    }
    unset($gData);

    // 5. Fetch all matches and round-by-round scores from `matches` and `match_rounds`
    $tournamentIds = array_values(array_unique($tournamentIds));
    $tIdToGroup = [];
    foreach ($groups as $gLabel => $gData) {
        if ((int)$gData['tournament_id'] > 0) {
            $tIdToGroup[(int)$gData['tournament_id']] = $gLabel;
        }
    }

    if (!empty($tournamentIds)) {
        $placeholders = implode(',', array_fill(0, count($tournamentIds), '?'));
        $stmtMatches = $pdo->prepare("
            SELECT
                m.id AS match_id,
                m.tournament_id,
                m.match_designation,
                m.p1_glyph_name AS p1,
                m.p2_glyph_name AS p2,
                mr.round_number,
                COALESCE(mr.p1_final_score, 0) AS p1_score,
                COALESCE(mr.p2_final_score, 0) AS p2_score
            FROM `matches` m
            LEFT JOIN `match_rounds` mr ON m.id = mr.match_id
            WHERE m.tournament_id IN ($placeholders)
            ORDER BY m.tournament_id ASC, m.id ASC, mr.round_number ASC
        ");
        $stmtMatches->execute($tournamentIds);
        $matchRows = $stmtMatches->fetchAll(PDO::FETCH_ASSOC);

        $matchesById = [];
        foreach ($matchRows as $r) {
            $mId = (int)$r['match_id'];
            $tId = (int)$r['tournament_id'];
            $gLabel = ($phaseId === 3) ? 'F' : ($tIdToGroup[$tId] ?? null);
            if (!$gLabel) continue;

            if (!isset($matchesById[$mId])) {
                $matchesById[$mId] = [
                    'match_id'    => $mId,
                    'group_label' => $gLabel,
                    'designation' => $r['match_designation'] ?? ('M-' . $mId),
                    'p1'          => trim((string)$r['p1']),
                    'p2'          => trim((string)$r['p2']),
                    'rounds'      => []
                ];
            }

            if ($r['round_number'] !== null) {
                $matchesById[$mId]['rounds'][] = [
                    'round'    => (int)$r['round_number'],
                    'p1_score' => (float)$r['p1_score'],
                    'p2_score' => (float)$r['p2_score']
                ];
            }
        }

        foreach ($matchesById as $match) {
            $gLabel = $match['group_label'];
            if (isset($groups[$gLabel])) {
                $groups[$gLabel]['matches'][] = $match;
            }
        }
    }

    ksort($groups);

    echo json_encode([
        'success'         => true,
        'series_id'       => $legacySeriesId > 0 ? $legacySeriesId : $scopeVal,
        'hshwr_series_id' => $hshwrSeriesId > 0 ? $hshwrSeriesId : null,
        'schedule_id'     => $scheduleId > 0 ? $scheduleId : null,
        'series_code'     => $displayCode,
        'phase'           => $phaseId,
        'groups'          => array_values($groups)
    ]);

} catch (PDOException $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
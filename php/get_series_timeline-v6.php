<?php
header('Content-Type: application/json');

include_once __DIR__ . '/../../../priv/db_conf_laniakea.php';

$seriesId = isset($_GET['series_id']) ? (int)$_GET['series_id'] : 0;
$phaseId = isset($_GET['phaseId']) ? (int)$_GET['phaseId'] : 1;
if (!in_array($phaseId, [1, 2, 3], true)) {
    $phaseId = 1;
}

if ($seriesId <= 0) {
    echo json_encode(['success' => false, 'error' => 'Missing or invalid series_id parameter']);
    exit;
}

if (!isset($pdo)) {
    echo json_encode(['success' => false, 'error' => 'Database connection failed ($pdo not set)']);
    exit;
}

/**
 * Normalizes glyph names across series_participants, matches, and GLYPHREG.BATTLE_NAME
 * (handles case differences, underscores vs spaces, and whitespace).
 */
function norm_glyph_key(string $s): string {
    $s = str_replace("\xC2\xA0", ' ', $s);
    $s = str_replace('_', ' ', $s);
    $s = preg_replace('/\s+/', ' ', trim($s));
    return strtoupper($s);
}

try {
    // 1. Fetch participants for the requested phase (1 = Groups A-D, 2 = Redemption KO A-D, 3 = Finale KO 'F')
    if ($phaseId === 3) {
        $stmtPart = $pdo->prepare("
            SELECT
                id,
                tournament_id,
                glyph_name,
                group_label,
                MODE AS mode
            FROM series_participants
            WHERE series_id = :series_id
              AND (phase_id = 3 OR LOWER(TRIM(group_label)) = 'f')
              AND status = 'active'
            ORDER BY id ASC
        ");
        $stmtPart->execute([':series_id' => $seriesId]);
    } else {
        $stmtPart = $pdo->prepare("
            SELECT
                id,
                tournament_id,
                glyph_name,
                group_label,
                MODE AS mode
            FROM series_participants
            WHERE series_id = :series_id
              AND phase_id = :phase_id
              AND status = 'active'
            ORDER BY group_label ASC, id ASC
        ");
        $stmtPart->execute([
            ':series_id' => $seriesId,
            ':phase_id'  => $phaseId
        ]);
    }

    $participants = $stmtPart->fetchAll(PDO::FETCH_ASSOC);

    if (empty($participants)) {
        echo json_encode([
            'success' => false,
            'error'   => "No active phase {$phaseId} participants found for series_id={$seriesId}"
        ]);
        exit;
    }

    $groups = [];
    $tournamentIds = [];
    $participantKeys = [];

    foreach ($participants as $row) {
        // Phase 3 always has group indicator 'f' (no group distinction during finale)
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
    $glyphStmt = $pdo->query("SELECT * FROM GLYPHREG");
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

    // 3. Fetch participation counts per glyph across series (matching baseline)
    $seriesCounts = [];
    $partCountStmt = $pdo->query("
        SELECT glyph_name, COUNT(DISTINCT series_id) AS series_count
        FROM series_participants
        WHERE phase_id = 1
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
    $initMedal = function($k) use (&$medals) {
        if (!isset($medals[$k])) {
            $medals[$k] = ['gold' => 0, 'silver' => 0, 'bronze' => 0];
        }
    };

    $finaleStmt = $pdo->query("
        SELECT DISTINCT series_id, tournament_id
        FROM series_participants
        WHERE (phase_id = 3 OR LOWER(group_label) = 'f')
          AND tournament_id IS NOT NULL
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
            FROM matches m
            LEFT JOIN match_rounds mr ON m.id = mr.match_id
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
            FROM matches m
            LEFT JOIN match_rounds mr ON m.id = mr.match_id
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
        'success'   => true,
        'series_id' => $seriesId,
        'phase'     => $phaseId,
        'groups'    => array_values($groups)
    ]);

} catch (PDOException $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
<?php
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_samesite', 'Strict');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    ini_set('session.cookie_secure', 1);
}
session_start();

header('Content-Type: application/json; charset=utf-8');
include_once __DIR__ . '/../../../priv/db_conf_laniakea.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
    exit;
}

$allowedOperators = ['hash0'];
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['username'] ?? '', $allowedOperators, true)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized operator']);
    exit;
}

$csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrfHeader)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
    exit;
}

function normalizeGlyphKey(string $name): string
{
    $value = trim($name);
    if ($value === '') {
        return '';
    }
    $value = function_exists('mb_strtoupper') ? mb_strtoupper($value, 'UTF-8') : strtoupper($value);
    $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    if (class_exists('Normalizer')) {
        $decomposed = Normalizer::normalize($value, Normalizer::FORM_D);
        if ($decomposed !== false) {
            $value = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $value;
        }
    }
    $translit = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
    if (is_string($translit) && $translit !== '') {
        $value = $translit;
    }
    return preg_replace('/\s+/', ' ', strtoupper(trim($value))) ?? strtoupper(trim($value));
}

/**
 * Snake-seeds 32 ranked glyphs across groups A, B, C, D (8 each)
 * so top seeds are balanced across all four groups.
 */
function snakeSeedGroups(array $rankedGlyphs): array
{
    $groups = ['A' => [], 'B' => [], 'C' => [], 'D' => []];
    $order  = ['A', 'B', 'C', 'D'];

    foreach (array_slice($rankedGlyphs, 0, 32) as $idx => $glyph) {
        $round = intdiv($idx, 4);
        $pos   = $idx % 4;
        $label = ($round % 2 === 0) ? $order[$pos] : $order[3 - $pos];
        $groups[$label][] = $glyph;
    }

    return $groups;
}

$rawBody    = file_get_contents('php://input');
$data       = json_decode($rawBody ?: '{}', true);
$scheduleId = (isset($data['schedule_id']) && is_numeric($data['schedule_id'])) ? (int)$data['schedule_id'] : 0;
$seedHint   = isset($data['seed']) ? (string)$data['seed'] : '';

if ($scheduleId <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Requires valid schedule_id']);
    exit;
}

try {
    $pdo->beginTransaction();

    $schedStmt = $pdo->prepare("
        SELECT
            hs.id,
            hs.season_year,
            hs.entry_kind,
            hs.series_code,
            hs.season_block,
            hs.weight_class,
            hs.start_date,
            s.id AS hshwr_series_id,
            s.status,
            s.series_type
        FROM `hshwr_schedule` hs
        LEFT JOIN `hshwr_series` s ON s.schedule_id = hs.id
        WHERE hs.id = ?
        FOR UPDATE
    ");
    $schedStmt->execute([$scheduleId]);
    $sched = $schedStmt->fetch(PDO::FETCH_ASSOC);

    if (!$sched) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Schedule slot not found']);
        exit;
    }

    $entryKind = strtoupper(trim((string)($sched['entry_kind'] ?? '')));
    if ($entryKind !== 'PLAYOFF') {
        $pdo->rollBack();
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Schedule entry is not a PLAYOFF']);
        exit;
    }

    if (in_array(strtoupper((string)($sched['status'] ?? '')), ['COMPLETED', 'LOCKED', 'ARCHIVED'], true)) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'Playoff series is locked; seeding rejected']);
        exit;
    }

    $seasonYear  = (int)($sched['season_year'] ?? date('Y'));
    $seasonBlock = trim((string)($sched['season_block'] ?? ''));
    $weightClass = trim((string)($sched['weight_class'] ?? ''));
    $designation = ($weightClass !== '')
        ? "{$seasonYear}-{$weightClass} PLAYOFFS"
        : ($seasonBlock !== '' ? "{$seasonBlock} PLAYOFFS" : "{$seasonYear} PLAYOFFS");

    $hshwrSeriesId = $sched['hshwr_series_id'] !== null ? (int)$sched['hshwr_series_id'] : null;
    if ($hshwrSeriesId === null) {
        $insSeries = $pdo->prepare("
            INSERT INTO `hshwr_series` (schedule_id, series_type, designation, status)
            VALUES (?, 'PLAYOFF', ?, 'ACTIVE')
        ");
        $insSeries->execute([$scheduleId, $designation]);
        $hshwrSeriesId = (int)$pdo->lastInsertId();
    } else {
        $updSeries = $pdo->prepare("
            UPDATE `hshwr_series`
            SET series_type = 'PLAYOFF',
                designation = COALESCE(NULLIF(designation, ''), ?)
            WHERE id = ?
        ");
        $updSeries->execute([$designation, $hshwrSeriesId]);
    }

    $checkStmt = $pdo->prepare("
        SELECT COUNT(*) FROM `hshwr_series_participants`
        WHERE hshwr_series_id = ? AND phase_id = '1'
    ");
    $checkStmt->execute([$hshwrSeriesId]);
    if ((int)$checkStmt->fetchColumn() > 0) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'Phase 1 playoff roster already exists for this series']);
        exit;
    }

    // 1. Rank eligible 16x16 Hashwar glyphs (plus any block medalists) across SERIES slots in season_block
    $rankSql = "
        WITH block_series AS (
            SELECT
                hs.id AS schedule_id,
                s.id AS hshwr_series_id
            FROM `hshwr_schedule` hs
            LEFT JOIN `hshwr_series` s ON s.schedule_id = hs.id
            WHERE hs.season_year = :season_year
              AND hs.season_block = :season_block
              AND UPPER(TRIM(hs.entry_kind)) = 'SERIES'
              AND hs.start_date <= CURDATE()
        ),
        match_totals AS (
            SELECT
                m.id AS match_id,
                m.tournament_id,
                UPPER(TRIM(m.match_designation)) AS match_desig_up,
                UPPER(TRIM(m.p1_glyph_name)) AS p1_key,
                UPPER(TRIM(m.p2_glyph_name)) AS p2_key,
                COALESCE(SUM(mr.p1_final_score), 0) AS p1_pts,
                COALESCE(SUM(mr.p2_final_score), 0) AS p2_pts
            FROM `matches` m
            LEFT JOIN `match_rounds` mr ON mr.match_id = m.id
            GROUP BY m.id, m.tournament_id, m.match_designation, m.p1_glyph_name, m.p2_glyph_name
        ),
        participant_rollup AS (
            SELECT
                UPPER(TRIM(COALESCE(NULLIF(hsp.glyph_key, ''), hsp.glyph_name))) AS glyph_key,
                COUNT(DISTINCT bs.schedule_id) AS series_apps,
                SUM(CASE WHEN (hsp.phase_id = '3' OR LOWER(TRIM(hsp.group_label)) = 'f') THEN 1 ELSE 0 END) AS finale_entries
            FROM `hshwr_series_participants` hsp
            JOIN block_series bs
              ON (hsp.hshwr_series_id = bs.hshwr_series_id AND bs.hshwr_series_id IS NOT NULL)
              OR (hsp.hshwr_series_id IS NULL AND hsp.schedule_id = bs.schedule_id)
            WHERE COALESCE(hsp.status, 'active') <> 'inactive'
            GROUP BY glyph_key
        ),
        block_tournaments AS (
            SELECT DISTINCT
                hsp.tournament_id,
                MAX(CASE WHEN (hsp.phase_id = '3' OR LOWER(TRIM(hsp.group_label)) = 'f') THEN 1 ELSE 0 END) AS is_finale
            FROM `hshwr_series_participants` hsp
            JOIN block_series bs
              ON (hsp.hshwr_series_id = bs.hshwr_series_id AND bs.hshwr_series_id IS NOT NULL)
              OR (hsp.hshwr_series_id IS NULL AND hsp.schedule_id = bs.schedule_id)
            WHERE hsp.tournament_id > 0
            GROUP BY hsp.tournament_id
        ),
        match_rollup AS (
            SELECT
                t.glyph_key,
                SUM(t.pts) AS raw_pts,
                SUM(t.match_win) AS match_wins,
                SUM(t.gold_cnt) AS gold_cnt,
                SUM(t.silver_cnt) AS silver_cnt,
                SUM(t.bronze_cnt) AS bronze_cnt
            FROM (
                SELECT
                    mt.p1_key AS glyph_key,
                    mt.p1_pts AS pts,
                    CASE WHEN mt.p1_pts > mt.p2_pts THEN 1 ELSE 0 END AS match_win,
                    CASE WHEN bt.is_finale = 1 AND mt.match_desig_up LIKE '%1/1%' AND mt.p1_pts > mt.p2_pts THEN 1 ELSE 0 END AS gold_cnt,
                    CASE WHEN bt.is_finale = 1 AND mt.match_desig_up LIKE '%1/1%' AND mt.p1_pts < mt.p2_pts THEN 1 ELSE 0 END AS silver_cnt,
                    CASE WHEN bt.is_finale = 1 AND (mt.match_desig_up LIKE '%1/2%' OR mt.match_desig_up LIKE '%2/2%') AND mt.p1_pts < mt.p2_pts THEN 1 ELSE 0 END AS bronze_cnt
                FROM match_totals mt
                JOIN block_tournaments bt ON bt.tournament_id = mt.tournament_id
                UNION ALL
                SELECT
                    mt.p2_key AS glyph_key,
                    mt.p2_pts AS pts,
                    CASE WHEN mt.p2_pts > mt.p1_pts THEN 1 ELSE 0 END AS match_win,
                    CASE WHEN bt.is_finale = 1 AND mt.match_desig_up LIKE '%1/1%' AND mt.p2_pts > mt.p1_pts THEN 1 ELSE 0 END AS gold_cnt,
                    CASE WHEN bt.is_finale = 1 AND mt.match_desig_up LIKE '%1/1%' AND mt.p2_pts < mt.p1_pts THEN 1 ELSE 0 END AS silver_cnt,
                    CASE WHEN bt.is_finale = 1 AND (mt.match_desig_up LIKE '%1/2%' OR mt.match_desig_up LIKE '%2/2%') AND mt.p2_pts < mt.p1_pts THEN 1 ELSE 0 END AS bronze_cnt
                FROM match_totals mt
                JOIN block_tournaments bt ON bt.tournament_id = mt.tournament_id
            ) t
            GROUP BY t.glyph_key
        )
        SELECT
            g.BATTLE_NAME,
            g.OWNER,
            g.PEAK,
            COALESCE(pr.series_apps, 0) AS series_apps,
            COALESCE(pr.finale_entries, 0) AS finale_entries,
            COALESCE(mr.gold_cnt, 0) AS gold_cnt,
            COALESCE(mr.silver_cnt, 0) AS silver_cnt,
            COALESCE(mr.bronze_cnt, 0) AS bronze_cnt,
            COALESCE(mr.match_wins, 0) AS match_wins,
            COALESCE(mr.raw_pts, 0) AS raw_pts,
            (
                COALESCE(mr.gold_cnt, 0) * 12
              + COALESCE(mr.silver_cnt, 0) * 8
              + COALESCE(mr.bronze_cnt, 0) * 5
              + COALESCE(pr.finale_entries, 0) * 3
              + COALESCE(mr.match_wins, 0) * 2
              + (COALESCE(mr.raw_pts, 0) / 1000.0)
            ) AS playoff_rating
        FROM `GLYPHREG` g
        JOIN participant_rollup pr ON UPPER(TRIM(g.BATTLE_NAME)) = pr.glyph_key
        LEFT JOIN match_rollup mr ON mr.glyph_key = pr.glyph_key
        WHERE g.GRID_SIZE = '16'
          AND (
              g.HASHWAR = '1'
              OR (COALESCE(mr.gold_cnt, 0) + COALESCE(mr.silver_cnt, 0) + COALESCE(mr.bronze_cnt, 0)) > 0
          )
        ORDER BY
            (COALESCE(mr.gold_cnt, 0) + COALESCE(mr.silver_cnt, 0) + COALESCE(mr.bronze_cnt, 0) > 0) DESC,
            playoff_rating DESC,
            gold_cnt DESC,
            silver_cnt DESC,
            bronze_cnt DESC,
            finale_entries DESC,
            match_wins DESC,
            raw_pts DESC,
            g.PEAK DESC,
            g.BATTLE_NAME ASC
        LIMIT 32
    ";

    $rankedGlyphs = [];
    if ($seasonBlock !== '') {
        $rankStmt = $pdo->prepare($rankSql);
        $rankStmt->execute([
            ':season_year'  => $seasonYear,
            ':season_block' => $seasonBlock,
        ]);
        $rankedGlyphs = $rankStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // 2. Deterministic fallback backfill if fewer than 32 distinct glyphs competed in the block
    $seenKeys = [];
    $roster   = [];
    foreach ($rankedGlyphs as $row) {
        $name = trim((string)$row['BATTLE_NAME']);
        $key  = normalizeGlyphKey($name);
        if ($name === '' || $key === '' || isset($seenKeys[$key])) {
            continue;
        }
        $seenKeys[$key] = true;
        $roster[] = [
            'name'           => $name,
            'key'            => $key,
            'owner'          => (string)($row['OWNER'] ?? 'SYSTEM'),
            'playoff_rating' => (float)$row['playoff_rating'],
            'wildcard'       => false,
            'series_count'   => (int)($row['series_apps'] ?? 0),
            'gold_count'     => (int)($row['gold_cnt'] ?? 0),
            'silver_count'   => (int)($row['silver_cnt'] ?? 0),
            'bronze_count'   => (int)($row['bronze_cnt'] ?? 0),
        ];
    }

    if (count($roster) < 32) {
        $poolStmt = $pdo->query("
            SELECT BATTLE_NAME, OWNER, PEAK, HASH
            FROM `GLYPHREG`
            WHERE GRID_SIZE = '16' AND HASHWAR = '1'
            ORDER BY BATTLE_NAME ASC
        ");
        $candidates = $poolStmt->fetchAll(PDO::FETCH_ASSOC);
        $salt = $seedHint !== '' ? $seedHint : ($seasonBlock . ':' . $scheduleId);
        usort($candidates, function (array $a, array $b) use ($salt): int {
            $ha = hash('sha256', $salt . '|' . $a['BATTLE_NAME']);
            $hb = hash('sha256', $salt . '|' . $b['BATTLE_NAME']);
            return $ha <=> $hb;
        });

        foreach ($candidates as $cand) {
            if (count($roster) >= 32) {
                break;
            }
            $name = trim((string)$cand['BATTLE_NAME']);
            $key  = normalizeGlyphKey($name);
            if ($name === '' || $key === '' || isset($seenKeys[$key])) {
                continue;
            }
            $seenKeys[$key] = true;
            $roster[] = [
                'name'           => $name,
                'key'            => $key,
                'owner'          => (string)($cand['OWNER'] ?? 'SYSTEM'),
                'playoff_rating' => 0.0,
                'wildcard'       => true,
                'series_count'   => 0,
                'gold_count'     => 0,
                'silver_count'   => 0,
                'bronze_count'   => 0,
            ];
        }
    }

    if (count($roster) < 32) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'Insufficient eligible glyphs to seed 32 playoff slots']);
        exit;
    }

    // 3. Snake-seed into groups A-D and persist Phase 1 rows
    $grouped = snakeSeedGroups($roster);
    $insPart = $pdo->prepare("
        INSERT INTO `hshwr_series_participants`
            (hshwr_series_id, schedule_id, tournament_id, glyph_name, glyph_key, group_label, phase_id, status)
        VALUES
            (?, ?, 0, ?, ?, ?, '1', 'active')
    ");

    $insertedRows = 0;
    foreach ($grouped as $groupLabel => $members) {
        foreach ($members as $entry) {
            $insPart->execute([$hshwrSeriesId, $scheduleId, $entry['name'], $entry['key'], $groupLabel]);
            $insertedRows++;
        }
    }

    $pdo->commit();
    echo json_encode([
        'status'          => 'success',
        'schedule_id'     => $scheduleId,
        'hshwr_series_id' => $hshwrSeriesId,
        'series_type'     => 'PLAYOFF',
        'designation'     => $designation,
        'season_block'    => $seasonBlock,
        'inserted_rows'   => $insertedRows,
        'groups'          => $grouped,
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database error while seeding playoff draw']);
}
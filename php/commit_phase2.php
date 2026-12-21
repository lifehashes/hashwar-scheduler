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

$data = json_decode(file_get_contents('php://input'), true);
$scheduleId = (isset($data['schedule_id']) && is_numeric($data['schedule_id'])) ? (int)$data['schedule_id'] : 0;

if ($scheduleId <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Missing schedule_id']);
    exit;
}

try {
    $pdo->beginTransaction();

    $sStmt = $pdo->prepare("
        SELECT id, status FROM `hshwr_series` WHERE schedule_id = ? FOR UPDATE
    ");
    $sStmt->execute([$scheduleId]);
    $series = $sStmt->fetch(PDO::FETCH_ASSOC);

    if (!$series) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'No hshwr_series row for schedule']);
        exit;
    }

    $hshwrSeriesId = (int)$series['id'];
    if (in_array(strtoupper((string)($series['status'] ?? '')), ['COMPLETED', 'LOCKED', 'ARCHIVED'], true)) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'Series is locked; Phase 2 commit rejected']);
        exit;
    }

    $dupStmt = $pdo->prepare("
        SELECT COUNT(*) FROM `hshwr_series_participants`
        WHERE hshwr_series_id = ? AND phase_id = '2'
    ");
    $dupStmt->execute([$hshwrSeriesId]);
    if ((int)$dupStmt->fetchColumn() > 0) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'Phase 2 already committed for this series']);
        exit;
    }

    // Derive ranks 4-7 per group from Phase 1 scores server-side
    $standingsStmt = $pdo->prepare("
        SELECT
            hsp.group_label,
            hsp.glyph_name,
            hsp.glyph_key,
            COALESCE(SUM(
                CASE
                    WHEN UPPER(TRIM(m.p1_glyph_name)) = UPPER(TRIM(hsp.glyph_name)) THEN mr.p1_final_score
                    WHEN UPPER(TRIM(m.p2_glyph_name)) = UPPER(TRIM(hsp.glyph_name)) THEN mr.p2_final_score
                    ELSE 0
                END
            ), 0) AS total_score
        FROM `hshwr_series_participants` hsp
        LEFT JOIN `matches` m
            ON hsp.tournament_id = m.tournament_id
           AND (
               UPPER(TRIM(hsp.glyph_name)) = UPPER(TRIM(m.p1_glyph_name))
               OR UPPER(TRIM(hsp.glyph_name)) = UPPER(TRIM(m.p2_glyph_name))
           )
        LEFT JOIN `match_rounds` mr ON m.id = mr.match_id
        WHERE hsp.hshwr_series_id = ? AND hsp.phase_id = '1'
        GROUP BY hsp.group_label, hsp.glyph_name, hsp.glyph_key
        ORDER BY hsp.group_label ASC, total_score DESC, hsp.glyph_name ASC
    ");
    $standingsStmt->execute([$hshwrSeriesId]);

    $byGroup = ['A' => [], 'B' => [], 'C' => [], 'D' => []];
    foreach ($standingsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $grp = strtoupper((string)$row['group_label']);
        if (isset($byGroup[$grp])) {
            $byGroup[$grp][] = $row;
        }
    }

    $redemptionRows = [];
    foreach (['A', 'B', 'C', 'D'] as $grp) {
        if (count($byGroup[$grp]) < 7) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => 'error', 'message' => "Phase 1 Group {$grp} does not have enough standings for Redemption"]);
            exit;
        }
        foreach (array_slice($byGroup[$grp], 3, 4) as $entry) {
            $redemptionRows[] = [$grp, $entry['glyph_name'], $entry['glyph_key']];
        }
    }

    $ins = $pdo->prepare("
        INSERT INTO `hshwr_series_participants`
            (hshwr_series_id, schedule_id, tournament_id, glyph_name, glyph_key, group_label, phase_id, status)
        VALUES
            (?, ?, 0, ?, ?, ?, '2', 'active')
    ");
    foreach ($redemptionRows as [$grp, $name, $key]) {
        $ins->execute([$hshwrSeriesId, $scheduleId, $name, $key, $grp]);
    }

    $pdo->commit();
    echo json_encode([
        'status'          => 'success',
        'schedule_id'     => $scheduleId,
        'hshwr_series_id' => $hshwrSeriesId,
        'inserted_rows'   => count($redemptionRows),
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database error while committing Phase 2']);
}
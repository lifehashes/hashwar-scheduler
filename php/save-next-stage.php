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

// Operator guard matching the rest of the scheduler console
$allowedOperators = ['hash0'];
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['username'] ?? '', $allowedOperators, true)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized operator']);
    exit;
}

// CSRF guard for workbench mutations
$csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrfHeader)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!is_array($data) || !isset($data['participants']) || !is_array($data['participants']) || empty($data['participants'])) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid or empty participants payload']);
    exit;
}

$scheduleId = (isset($data['schedule_id']) && is_numeric($data['schedule_id']))
    ? (int)$data['schedule_id']
    : null;

$legacySeriesId = null;
if (isset($data['series_id']) && is_numeric($data['series_id'])) {
    $legacySeriesId = (int)$data['series_id'];
} elseif (isset($data['series']) && is_numeric($data['series'])) {
    $legacySeriesId = (int)$data['series'];
}

try {
    $pdo->beginTransaction();

    $hshwrSeriesId = null;
    $resolvedSeriesId = $legacySeriesId;

    if ($scheduleId !== null) {
        $schedStmt = $pdo->prepare("
            SELECT
                hs.id AS schedule_id,
                hs.series_code,
                s.id AS hshwr_series_id
            FROM `hshwr_schedule` hs
            LEFT JOIN `hshwr_series` s ON s.schedule_id = hs.id
            WHERE hs.id = ?
            LIMIT 1
        ");
        $schedStmt->execute([$scheduleId]);
        $schedRow = $schedStmt->fetch(PDO::FETCH_ASSOC);

        if (!$schedRow) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Schedule slot not found']);
            exit;
        }

        $hshwrSeriesId = $schedRow['hshwr_series_id'] !== null ? (int)$schedRow['hshwr_series_id'] : null;

        if ($resolvedSeriesId === null && preg_match('/^\d+$/', (string)$schedRow['series_code'])) {
            $resolvedSeriesId = (int)$schedRow['series_code'];
        }
    }

    if ($resolvedSeriesId === null) {
        $pdo->rollBack();
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Missing valid series_id or numeric schedule_id']);
        exit;
    }

    $stmt = $pdo->prepare("
        INSERT INTO `series_participants`
            (series_id, tournament_id, glyph_name, group_label, phase_id, status)
        VALUES
            (:series_id, :tournament_id, :glyph_name, :group_label, :phase_id, :status)
    ");

    $inserted = 0;
    foreach ($data['participants'] as $p) {
        if (!is_array($p)) {
            continue;
        }

        $glyph = trim((string)($p['name'] ?? ''));
        $group = strtoupper(trim((string)($p['group'] ?? '')));
        $phase = trim((string)($p['phase'] ?? '2'));
        $tournamentId = (isset($p['tournament_id']) && is_numeric($p['tournament_id']))
            ? (int)$p['tournament_id']
            : 0; // Dummy tournament entry until the engine binds it

        if ($glyph === '' || !in_array($group, ['A', 'B', 'C', 'D'], true) || $phase === '') {
            continue;
        }

        $stmt->execute([
            ':series_id'     => $resolvedSeriesId,
            ':tournament_id' => $tournamentId,
            ':glyph_name'    => $glyph,
            ':group_label'   => $group,
            ':phase_id'      => $phase,
            ':status'        => 'active',
        ]);
        $inserted++;
    }

    if ($inserted === 0) {
        $pdo->rollBack();
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'No valid participant rows to insert']);
        exit;
    }

    $pdo->commit();

    echo json_encode([
        'status'          => 'success',
        'schedule_id'     => $scheduleId,
        'hshwr_series_id' => $hshwrSeriesId,
        'series_id'       => $resolvedSeriesId,
        'inserted_rows'   => $inserted,
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database error while advancing stage']);
}
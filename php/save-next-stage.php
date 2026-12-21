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

function normalizeFinalKey(string $name): string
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

$data = json_decode(file_get_contents('php://input'), true);
$scheduleId = (isset($data['schedule_id']) && is_numeric($data['schedule_id'])) ? (int)$data['schedule_id'] : 0;
$participants = $data['participants'] ?? null;

if ($scheduleId <= 0 || !is_array($participants) || count($participants) !== 16) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Requires valid schedule_id and exactly 16 finalists']);
    exit;
}

try {
    $pdo->beginTransaction();

    $sStmt = $pdo->prepare("SELECT id, status FROM `hshwr_series` WHERE schedule_id = ? FOR UPDATE");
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
        echo json_encode(['status' => 'error', 'message' => 'Series is locked; final draw rejected']);
        exit;
    }

    $dupStmt = $pdo->prepare("
        SELECT COUNT(*) FROM `hshwr_series_participants`
        WHERE hshwr_series_id = ? AND phase_id = '3'
    ");
    $dupStmt->execute([$hshwrSeriesId]);
    if ((int)$dupStmt->fetchColumn() > 0) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'Phase 3 final draw already exists for this series']);
        exit;
    }

    $seen = [];
    $clean = [];
    foreach ($participants as $p) {
        $name = trim((string)($p['name'] ?? ''));
        $key  = normalizeFinalKey($name);
        if ($name === '' || $key === '' || isset($seen[$key])) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid or duplicate finalist name']);
            exit;
        }
        $seen[$key] = true;
        $clean[] = [$name, $key];
    }

    $ins = $pdo->prepare("
        INSERT INTO `hshwr_series_participants`
            (hshwr_series_id, schedule_id, tournament_id, glyph_name, glyph_key, group_label, phase_id, status)
        VALUES
            (?, ?, 0, ?, ?, 'final', '3', 'active')
    ");
    foreach ($clean as [$name, $key]) {
        $ins->execute([$hshwrSeriesId, $scheduleId, $name, $key]);
    }

    $pdo->commit();
    echo json_encode([
        'status'          => 'success',
        'schedule_id'     => $scheduleId,
        'hshwr_series_id' => $hshwrSeriesId,
        'inserted_rows'   => count($clean),
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database error while saving final draw']);
}
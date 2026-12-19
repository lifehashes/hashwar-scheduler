<?php
// 1. Session Setup & Database Configuration
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_samesite', 'Strict');
if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') {
    ini_set('session.cookie_secure', 1);
}

session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../priv/db_conf_laniakea.php';

$method = $_SERVER['REQUEST_METHOD'];

function normalizeSeriesCode(string $raw, string $entryKind): string
{
    $trimmed = strtoupper(trim($raw));
    if ($entryKind === 'PLAYOFF') {
        return $trimmed === '' ? 'PLAYOFF' : $trimmed;
    }
    if (preg_match('/^\d+$/', $trimmed)) {
        return str_pad((string)(int)$trimmed, 2, '0', STR_PAD_LEFT);
    }
    return $trimmed;
}

// 2. GET Request Handler (Public or Authorized Read)
if ($method === 'GET') {
    try {
        $year = isset($_GET['year']) && preg_match('/^\d{4}$/', $_GET['year'])
            ? (int)$_GET['year']
            : null;

        $sql = "
            SELECT
                hs.id           AS id,
                hs.season_year  AS seasonYear,
                hs.entry_kind   AS entryKind,
                hs.series_code  AS seriesCode,
                hs.season_block AS seasonBlock,
                hs.weight_class AS weightClass,
                hs.start_date   AS startDate,
                hs.end_date     AS endDate,
                hs.glow_color   AS color,
                hs.notes        AS notes,
                s.id            AS seriesId,
                s.status        AS seriesStatus
            FROM `hshwr_schedule` AS hs
            LEFT JOIN `hshwr_series` AS s
                ON s.schedule_id = hs.id
        ";

        $params = [];
        if ($year !== null) {
            $sql .= " WHERE hs.season_year = :year";
            $params[':year'] = $year;
        }
        $sql .= " ORDER BY hs.start_date ASC, hs.id ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Database fetch error: ' . $e->getMessage()]);
    }
    exit;
}

// 3. Security Guard for Write Operations (POST / DELETE)
$allowed_operators = ['hash0'];
$is_authorized = isset($_SESSION['username']) && in_array($_SESSION['username'], $allowed_operators, true);

if (!$is_authorized) {
    http_response_code(403);
    echo json_encode(['error' => 'UNAUTHORIZED_OPERATOR']);
    exit;
}

$providedToken = '';
if (function_exists('getallheaders')) {
    $headers = getallheaders();
    $providedToken = $headers['X-CSRF-Token'] ?? $headers['x-csrf-token'] ?? '';
}
if (empty($providedToken) && isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
    $providedToken = $_SERVER['HTTP_X_CSRF_TOKEN'];
}
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $providedToken)) {
    http_response_code(403);
    echo json_encode(['error' => 'INVALID_CSRF_TOKEN']);
    exit;
}

// 4. POST Request Handler (Create & Update)
if ($method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true) ?? [];

    $id          = !empty($data['id']) ? (int)$data['id'] : null;
    $entryKind   = strtoupper(trim($data['entryKind'] ?? 'SERIES'));
    if (!in_array($entryKind, ['SERIES', 'PLAYOFF'], true)) {
        $entryKind = 'SERIES';
    }

    $rawCode     = (string)($data['seriesCode'] ?? $data['designation'] ?? '');
    $seriesCode  = normalizeSeriesCode($rawCode, $entryKind);
    $weightClass = (int)($data['weightClass'] ?? 0);
    $startDate   = trim($data['startDate'] ?? '');
    $endDate     = trim($data['endDate'] ?? '');
    $color       = trim($data['color'] ?? '#42f485');
    $seasonBlock = isset($data['seasonBlock']) && trim((string)$data['seasonBlock']) !== ''
        ? trim((string)$data['seasonBlock'])
        : null;
    $notes       = isset($data['notes']) && trim((string)$data['notes']) !== ''
        ? trim((string)$data['notes'])
        : null;

    $seasonYear  = !empty($data['seasonYear'])
        ? (int)$data['seasonYear']
        : (preg_match('/^(\d{4})-/', $startDate, $m) ? (int)$m[1] : 0);

    if ($seriesCode === '' || $weightClass <= 0 || $seasonYear <= 0 || $startDate === '' || $endDate === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Missing or invalid required fields']);
        exit;
    }

    try {
        if ($id) {
            $stmt = $pdo->prepare("
                UPDATE `hshwr_schedule`
                SET season_year = ?, entry_kind = ?, series_code = ?, season_block = ?,
                    weight_class = ?, start_date = ?, end_date = ?, glow_color = ?, notes = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $seasonYear, $entryKind, $seriesCode, $seasonBlock,
                $weightClass, $startDate, $endDate, $color, $notes, $id
            ]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO `hshwr_schedule`
                    (season_year, entry_kind, series_code, season_block, weight_class, start_date, end_date, glow_color, notes)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $seasonYear, $entryKind, $seriesCode, $seasonBlock,
                $weightClass, $startDate, $endDate, $color, $notes
            ]);
            $id = (int)$pdo->lastInsertId();
        }

        echo json_encode(['success' => true, 'id' => $id]);
    } catch (PDOException $e) {
        http_response_code($e->getCode() === '23000' ? 409 : 500);
        echo json_encode(['error' => 'Database operation failed: ' . $e->getMessage()]);
    }
    exit;
}

// 5. DELETE Request Handler
if ($method === 'DELETE') {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : null;
    if (!$id) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid ID specified']);
        exit;
    }

    try {
        $check = $pdo->prepare("SELECT id FROM `hshwr_series` WHERE schedule_id = ? LIMIT 1");
        $check->execute([$id]);
        if ($check->fetch()) {
            http_response_code(409);
            echo json_encode(['error' => 'SCHEDULE_SLOT_INSTANTIATED']);
            exit;
        }

        $stmt = $pdo->prepare("DELETE FROM `hshwr_schedule` WHERE id = ?");
        $stmt->execute([$id]);
        echo json_encode(['success' => true]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Delete operation failed: ' . $e->getMessage()]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method Not Allowed']);
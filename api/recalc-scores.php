<?php
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_samesite', 'Strict');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    ini_set('session.cookie_secure', 1);
}
session_start();

// 1. Load database configuration
include_once __DIR__ . '/../../../priv/db_conf_laniakea.php';

// 2. Load the Calculator class and glyph stats rebuilder without standalone output
require_once __DIR__ . '/../php/score_calculator.php';
if (!defined('HSHWR_REBUILD_SKIP_BOOTSTRAP')) {
    define('HSHWR_REBUILD_SKIP_BOOTSTRAP', true);
}
require_once __DIR__ . '/../php/rebuild_glyph_stats.php';

header('Content-Type: application/json; charset=utf-8');

// 3. AUTHENTICATION, AUTHORIZATION & CSRF GUARD
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'UNAUTHENTICATED']);
    exit;
}

$allowed_operators = ['hash0'];
if (!isset($_SESSION['username']) || !in_array($_SESSION['username'], $allowed_operators, true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'ACCESS_DENIED // UNAUTHORIZED_OPERATOR']);
    exit;
}

$csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrfHeader)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'INVALID_CSRF_TOKEN']);
    exit;
}

// 4. Execute Score Recalculation + Career/Log Rebuild
try {
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('No PDO database handle available.');
    }

    $calculator = new ScoreCalculator($pdo);
    $result = $calculator->recalculate();
    $summaryData = is_array($result) && isset($result['summary']) ? $result['summary'] : $result;

    $glyphStats = rebuildGlyphStats($pdo);

    echo json_encode([
        'success'     => true,
        'message'     => 'Scores and glyph career stats recalculated successfully.',
        'data'        => $summaryData,
        'glyph_stats' => $glyphStats,
    ]);
} catch (Throwable $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
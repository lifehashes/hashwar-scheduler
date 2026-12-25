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

$data = json_decode(file_get_contents('php://input'), true);
$scheduleId = (isset($data['schedule_id']) && is_numeric($data['schedule_id'])) ? (int)$data['schedule_id'] : 0;
$participants = $data['participants'] ?? null;

if ($scheduleId <= 0 || !is_array($participants) || count($participants) !== 32) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Requires valid schedule_id and exactly 32 participants']);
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

    $entryKind = strtoupper(trim((string)($sched['entry_kind'] ?? 'SERIES')));
    if ($entryKind === 'PLAYOFF') {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode([
            'status'  => 'error',
            'message' => 'Playoff slots must be seeded via php/seed-playoff.php rather than random weekly draw',
        ]);
        exit;
    }

    if (in_array(strtoupper((string)($sched['status'] ?? '')), ['COMPLETED', 'LOCKED', 'ARCHIVED'], true)) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'Series is locked; draw rejected']);
        exit;
    }

    $seriesType = strtoupper(trim((string)($sched['series_type'] ?? '')));
    if ($seriesType === '') {
        $seriesType = ($entryKind === 'PLAYOFF') ? 'PLAYOFF' : 'WEEKLY';
    }

    $seasonYear  = (int)($sched['season_year'] ?? date('Y'));
    $weightClass = trim((string)($sched['weight_class'] ?? ''));
    $seasonBlock = trim((string)($sched['season_block'] ?? ''));
    $designation = ($seriesType === 'PLAYOFF')
        ? ($weightClass !== '' ? "{$seasonYear}-{$weightClass} PLAYOFFS" : ($seasonBlock !== '' ? "{$seasonBlock} PLAYOFFS" : "{$seasonYear} PLAYOFFS"))
        : 'Weekly Series ' . ($sched['start_date'] ?: date('Y-m-d'));

    $hshwrSeriesId = $sched['hshwr_series_id'] !== null ? (int)$sched['hshwr_series_id'] : null;
    if ($hshwrSeriesId === null) {
        $insSeries = $pdo->prepare("
            INSERT INTO `hshwr_series` (schedule_id, series_type, designation, status)
            VALUES (?, ?, ?, 'ACTIVE')
        ");
        $insSeries->execute([$scheduleId, $seriesType, $designation]);
        $hshwrSeriesId = (int)$pdo->lastInsertId();
    } else {
        $updSeries = $pdo->prepare("
            UPDATE `hshwr_series`
            SET series_type = COALESCE(NULLIF(series_type, ''), ?),
                designation = COALESCE(NULLIF(designation, ''), ?)
            WHERE id = ?
        ");
        $updSeries->execute([$seriesType, $designation, $hshwrSeriesId]);
    }

    $checkStmt = $pdo->prepare("
        SELECT COUNT(*) FROM `hshwr_series_participants`
        WHERE hshwr_series_id = ? AND phase_id = '1'
    ");
    $checkStmt->execute([$hshwrSeriesId]);
    if ((int)$checkStmt->fetchColumn() > 0) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'Phase 1 draw already exists for this series']);
        exit;
    }

    $seenKeys = [];
    $groupCounts = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0];
    $cleanRows = [];

    foreach ($participants as $p) {
        $name  = trim((string)($p['name'] ?? ''));
        $group = strtoupper(trim((string)($p['group'] ?? '')));
        $key   = normalizeGlyphKey($name);

        if ($name === '' || $key === '' || !isset($groupCounts[$group]) || isset($seenKeys[$key])) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid or duplicate glyph in Phase 1 draw']);
            exit;
        }
        $seenKeys[$key] = true;
        $groupCounts[$group]++;
        $cleanRows[] = [$name, $key, $group];
    }

    foreach ($groupCounts as $g => $cnt) {
        if ($cnt !== 8) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => "Group {$g} must have 8 glyphs (got {$cnt})"]);
            exit;
        }
    }

    $insPart = $pdo->prepare("
        INSERT INTO `hshwr_series_participants`
            (hshwr_series_id, schedule_id, tournament_id, glyph_name, glyph_key, group_label, phase_id, status)
        VALUES
            (?, ?, 0, ?, ?, ?, '1', 'active')
    ");
    foreach ($cleanRows as [$name, $key, $group]) {
        $insPart->execute([$hshwrSeriesId, $scheduleId, $name, $key, $group]);
    }

    $pdo->commit();
    echo json_encode([
        'status'          => 'success',
        'schedule_id'     => $scheduleId,
        'hshwr_series_id' => $hshwrSeriesId,
        'series_type'     => $seriesType,
        'designation'     => $designation,
        'inserted_rows'   => count($cleanRows),
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database error while saving draw']);
}
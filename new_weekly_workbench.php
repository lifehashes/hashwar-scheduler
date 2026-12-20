<?php
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_samesite', 'Strict');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    ini_set('session.cookie_secure', 1);
}
session_start();

include_once __DIR__ . '/../../priv/db_conf_laniakea.php';

// 1. Operator authentication & authorization guard
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

$allowedOperators = ['hash0'];
if (!isset($_SESSION['username']) || !in_array($_SESSION['username'], $allowedOperators, true)) {
    http_response_code(403);
    exit('ACCESS_DENIED // UNAUTHORIZED_OPERATOR');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken       = $_SESSION['csrf_token'];
$currentOperator = htmlspecialchars((string)$_SESSION['username'], ENT_QUOTES, 'UTF-8');

/**
 * Canonical glyph key matching rebuild_glyph_stats.php / weekly-overview.php
 * so case and accent variants join cleanly against career and log tables.
 */
function workbenchGlyphKey(string $name): string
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

// 2. Resolve schedule context (primary: schedule_id, fallback: legacy series_id)
$scheduleId        = (isset($_GET['schedule_id']) && ctype_digit((string)$_GET['schedule_id'])) ? (int)$_GET['schedule_id'] : null;
$legacySeriesParam = (isset($_GET['series_id']) && ctype_digit((string)$_GET['series_id'])) ? (int)$_GET['series_id'] : null;
$scheduleMeta      = null;

try {
    if ($scheduleId !== null) {
        $metaStmt = $pdo->prepare("
            SELECT id, season_year, entry_kind, series_code, season_block, weight_class, start_date, end_date
            FROM `hshwr_schedule`
            WHERE id = ?
            LIMIT 1
        ");
        $metaStmt->execute([$scheduleId]);
        $scheduleMeta = $metaStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } elseif ($legacySeriesParam !== null) {
        $bridgeStmt = $pdo->prepare("
            SELECT id, season_year, entry_kind, series_code, season_block, weight_class, start_date, end_date
            FROM `hshwr_schedule`
            WHERE entry_kind = 'SERIES'
              AND CAST(series_code AS UNSIGNED) = ?
            ORDER BY season_year DESC, id DESC
            LIMIT 1
        ");
        $bridgeStmt->execute([$legacySeriesParam]);
        $scheduleMeta = $bridgeStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($scheduleMeta) {
            $scheduleId = (int)$scheduleMeta['id'];
        }
    }
} catch (PDOException $e) {
    $scheduleMeta = null;
}

$seriesId = $legacySeriesParam;
if ($seriesId === null && $scheduleMeta && preg_match('/^\d+$/', (string)$scheduleMeta['series_code'])) {
    $seriesId = (int)$scheduleMeta['series_code'];
}

// 3. Read eligible Conway Glyphs
$glyphs = [];
try {
    $stmt = $pdo->query("
        SELECT BATTLE_NAME, ITERATIONS AS GENERATIONS, PEAK, MAX, OWNER, BIN, HASH
        FROM `GLYPHREG`
        WHERE GRID_SIZE = '16' AND HASHWAR = '1'
        ORDER BY BATTLE_NAME ASC
    ");
    $glyphs = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $glyphs = [];
}

// 4. Read career medals & participation counts from hshwr_glyph_career (fallback: hshwr_glyph_series_log)
$careerStats = [];
try {
    $careerStmt = $pdo->query("
        SELECT
            glyph_name,
            series_count,
            gold_count,
            silver_count,
            bronze_count
        FROM `hshwr_glyph_career`
    ");
    while ($row = $careerStmt->fetch(PDO::FETCH_ASSOC)) {
        $key = workbenchGlyphKey((string)$row['glyph_name']);
        if ($key === '') {
            continue;
        }
        $careerStats[$key] = [            'series_count' => (int)$row['series_count'],
            'gold'         => (int)$row['gold_count'],
            'silver'       => (int)$row['silver_count'],
            'bronze'       => (int)$row['bronze_count'],
        ];
    }
} catch (PDOException $e) {
    $careerStats = [];
}

if (empty($careerStats)) {
    try {
        $logStmt = $pdo->query("
            SELECT glyph_name, series_id, medal
            FROM `hshwr_glyph_series_log`
        ");
        $seenSeries = [];
        while ($row = $logStmt->fetch(PDO::FETCH_ASSOC)) {
            $key = workbenchGlyphKey((string)$row['glyph_name']);
            if ($key === '') {
                continue;
            }
            if (!isset($careerStats[$key])) {
                $careerStats[$key] = ['series_count' => 0, 'gold' => 0, 'silver' => 0, 'bronze' => 0];
            }
            $sid = (int)($row['series_id'] ?? 0);
            if ($sid > 0 && !isset($seenSeries[$key][$sid])) {
                $seenSeries[$key][$sid] = true;
                $careerStats[$key]['series_count']++;
            }
            $medal = strtoupper((string)($row['medal'] ?? 'NONE'));
            if ($medal === 'GOLD')   $careerStats[$key]['gold']++;
            if ($medal === 'SILVER') $careerStats[$key]['silver']++;
            if ($medal === 'BRONZE') $careerStats[$key]['bronze']++;
        }
    } catch (PDOException $e) {
        $careerStats = [];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
    <title>HASHWAR // WEEKLY SERIES WORKBENCH</title>
    <link rel="stylesheet" href="new_styles.css">
    <script src="js/hashing.js"></script>
</head>
<body>

<div class="outer-frame">
    <div class="stat-line">
        <span class="stat-line-title">
            BUREAU OF ENTROPY // OPERATOR: <?php echo $currentOperator; ?>
            <?php if ($scheduleMeta): ?>
                [SCHED #<?php echo (int)$scheduleMeta['id']; ?> // <?php echo htmlspecialchars((string)$scheduleMeta['season_year']); ?> // <?php echo htmlspecialchars((string)$scheduleMeta['series_code']); ?>]
            <?php elseif ($seriesId !== null): ?>
                [LEGACY SERIES #<?php echo (int)$seriesId; ?>]
            <?php endif; ?>
        </span>
        <span id="clock-readout">SYSTEM EPOCH: SYNCHRONIZING...</span>
    </div>

    <div class="master-layout">
        <div class="master-column">
            <div class="workbench-header">
                <h1 class="workbench-title">Weekly Series Workbench</h1>
                <p class="workbench-subtitle">
                    Scaffold mode: UI &amp; read-only career state active; mutation endpoints staged for Phase 2.
                </p>
            </div>

            <div class="timeline-container-horizontal">
                <div class="day-protocol-block-hz">
                    <div class="day-identity-hz">
                        <div class="day-name-hz">SUNDAY</div>
                        <div class="day-code-hz">PHASE_01 // DRAW</div>
                    </div>
                    <div>
                        <div class="protocol-title-hz">Glyph Selection</div>
                        <div class="symbol-wrapper">
                            <svg width="100" height="80" viewBox="0 0 100 80">
                                <rect x="10" y="10" width="22" height="18" fill="none" stroke="#666" stroke-width="1" stroke-dasharray="2,2"/>
                                <rect x="39" y="10" width="22" height="18" fill="none" stroke="#666" stroke-width="1" stroke-dasharray="2,2"/>
                                <rect x="68" y="10" width="22" height="18" fill="none" stroke="#666" stroke-width="1" stroke-dasharray="2,2"/>
                                <rect x="10" y="45" width="22" height="18" fill="none" stroke="var(--accent-green)" stroke-width="1"/>
                                <rect x="39" y="45" width="22" height="18" fill="none" stroke="var(--accent-green)" stroke-width="1"/>
                                <rect x="68" y="45" width="22" height="18" fill="none" stroke="var(--accent-green)" stroke-width="1"/>
                                <path d="M 21 28 L 21 45 M 50 28 L 50 45 M 79 28 L 79 45" stroke="#444" stroke-width="1" fill="none"/>
                            </svg>
                        </div>
                        <p class="protocol-copy">32 Glyphs drawn and mapped dynamically into 4 competitive arrays.</p>
                    </div>
                    <button id="rnd-draw-btn" class="status-badge-hz pending" onclick="stubAction('executeRndDraw')">RND DRAW</button>
                </div>

                <?php
                $rrDays = [                    'MONDAY'    => ['GROUP A', '8RR', 'A'],
                    'TUESDAY'   => ['GROUP B', '8RR', 'B'],
                    'WEDNESDAY' => ['GROUP C', '8RR', 'C'],
                    'THURSDAY'  => ['GROUP D', '8RR', 'D'],
                ];
                foreach ($rrDays as $dayName => $info):
                    $groupLetter = $info[2];
                ?>
                <div class="day-protocol-block-hz">
                    <div class="day-identity-hz">
                        <div class="day-name-hz"><?php echo $dayName; ?></div>
                        <div class="day-code-hz">PHASE_02 // <?php echo $info[0]; ?></div>
                    </div>
                    <div>
                        <div class="protocol-title-hz"><?php echo $info[1]; ?></div>
                        <div class="symbol-wrapper">
                            <svg width="110" height="110" viewBox="0 0 110 110">
                                <polygon points="55,10 87,23 100,55 87,87 55,100 23,87 10,55 23,23" fill="none" stroke="rgba(255,255,255,0.06)" stroke-width="1"/>
                                <path d="M 55 10 L 100 55 M 55 10 L 55 100 M 55 10 L 10 55 M 87 23 L 87 87 M 87 23 L 23 87 M 100 55 L 10 55 M 23 23 L 87 87" stroke="rgba(255,255,255,0.04)" stroke-width="1"/>
                                <circle cx="55" cy="10" r="4.5" fill="#42f485"/> <circle cx="87" cy="23" r="4.5" fill="#42f485"/>
                                <circle cx="100" cy="55" r="4.5" fill="#42f485"/> <circle cx="87" cy="87" r="4.5" fill="#f4d042"/>
                                <circle cx="55" cy="100" r="4.5" fill="#f4d042"/> <circle cx="23" cy="87" r="4.5" fill="#f4d042"/>
                                <circle cx="10" cy="55" r="4.5" fill="#f4d042"/> <circle cx="23" cy="23" r="4.5" fill="#ef4444"/>
                            </svg>
                        </div>
                        <table class="micro-scoreboard">
                            <thead><tr><th>GLYPH</th><th class="score-right">PTS</th></tr></thead>
                            <tbody>
                                <tr class="row-advance"><td>01. ALPHA</td><td class="score-right">--</td></tr>
                                <tr class="row-advance"><td>02. BETA</td><td class="score-right">--</td></tr>
                                <tr class="row-advance"><td>03. GAMMA</td><td class="score-right">--</td></tr>
                                <tr class="row-redemption"><td>04. DELTA</td><td class="score-right">--</td></tr>
                                <tr class="row-redemption"><td>05. EPSILON</td><td class="score-right">--</td></tr>
                                <tr class="row-redemption"><td>06. ZETA</td><td class="score-right">--</td></tr>
                                <tr class="row-redemption"><td>07. ETA</td><td class="score-right">--</td></tr>
                                <tr class="row-pruned"><td>08. OMEGA</td><td class="score-right">--</td></tr>
                            </tbody>
                        </table>
                    </div>
                    <button class="status-badge-hz" onclick="stubAction('openEngine:P1:<?php echo $groupLetter; ?>')">GROUP <?php echo $groupLetter; ?></button>
                </div>
                <?php endforeach; ?>

                <div class="day-protocol-block-hz">
                    <div class="day-identity-hz">
                        <div class="day-name-hz">FRIDAY</div>
                        <div class="day-code-hz">PHASE_03 // REDEMPTION</div>
                    </div>
                    <div>
                        <div class="protocol-title-hz protocol-title-gold">Redemption Day</div>
                        <div class="symbol-wrapper symbol-wrapper-redemption">
                            <svg width="110" height="95" viewBox="0 0 110 95">
                                <text x="100" y="80" font-size="12" fill="#c0c0c0" font-family="monospace" font-weight="bold" text-anchor="end" opacity="0.8">x4</text>
                                <path d="M 10 15 L 30 15 L 30 30 L 55 30 M 10 45 L 30 45 L 30 30" stroke="rgba(255,255,255,0.2)" stroke-width="1" fill="none"/>
                                <path d="M 100 15 L 80 15 L 80 30 L 55 30 M 100 45 L 80 45 L 80 30" stroke="rgba(255,255,255,0.2)" stroke-width="1" fill="none"/>
                                <path d="M 55 30 L 55 65" stroke="var(--accent-green)" stroke-width="1.5" fill="none"/>
                                <circle cx="10" cy="15" r="3.5" fill="#f4d042"/>
                                <circle cx="10" cy="45" r="3.5" fill="#f4d042"/>
                                <circle cx="100" cy="15" r="3.5" fill="#f4d042"/>
                                <circle cx="100" cy="45" r="3.5" fill="#f4d042"/>
                                <polygon points="55,62 62,75 48,75" fill="#42f485"/>
                                <circle cx="55" cy="82" r="5" fill="#42f485" class="winner-pulse-glow"/>
                            </svg>
                        </div>
                        <p class="protocol-copy">
                            Commit Phase 2 qualifiers, run 4 Redemption brackets, then compile the 16-Glyph finale draw.
                        </p>
                    </div>
                    <div class="button-group-container">
                        <div class="button-row-grid">
                            <button class="status-badge-hz btn-compact" onclick="stubAction('openEngine:P2:A')">GRP A</button>
                            <button class="status-badge-hz btn-compact" onclick="stubAction('openEngine:P2:B')">GRP B</button>
                            <button class="status-badge-hz btn-compact" onclick="stubAction('openEngine:P2:C')">GRP C</button>
                            <button class="status-badge-hz btn-compact" onclick="stubAction('openEngine:P2:D')">GRP D</button>
                        </div>
                        <button class="status-badge-hz btn-full" onclick="stubAction('commitPhase2')">COMMIT PHASE 2</button>
                        <button class="status-badge-hz btn-full" onclick="stubAction('compileFinalDraw')">FINAL DRAW</button>
                    </div>
                </div>

                <div class="day-protocol-block-hz day-protocol-finale">
                    <div class="day-identity-hz">
                        <div class="day-name-hz">SATURDAY</div>
                        <div class="day-code-hz">PHASE_04 // CHAMPION</div>
                    </div>
                    <div>
                        <div class="protocol-title-hz protocol-title-white">The Weekly Finale</div>
                        <div class="symbol-wrapper symbol-wrapper-finale">
                            <svg width="110" height="110" viewBox="0 0 110 110">
                                <path d="M 5 10 L 16 10 L 16 15 L 30 15 M 5 20 L 16 20 L 16 15" stroke="rgba(255,255,255,0.15)" stroke-width="0.8" fill="none"/>
                                <path d="M 5 30 L 16 30 L 16 35 L 30 35 M 5 40 L 16 40 L 16 35" stroke="rgba(255,255,255,0.15)" stroke-width="0.8" fill="none"/>
                                <path d="M 30 15 L 42 15 L 42 25 L 50 25 M 30 35 L 42 35 L 42 25" stroke="rgba(255,255,255,0.25)" stroke-width="0.9" fill="none"/>
                                <path d="M 5 55 L 16 55 L 16 60 L 30 60 M 5 65 L 16 65 L 16 60" stroke="rgba(255,255,255,0.15)" stroke-width="0.8" fill="none"/>
                                <path d="M 5 75 L 16 75 L 16 80 L 30 80 M 5 85 L 16 85 L 16 80" stroke="rgba(255,255,255,0.15)" stroke-width="0.8" fill="none"/>
                                <path d="M 30 60 L 42 60 L 42 70 L 50 70 M 30 80 L 42 80 L 42 70" stroke="rgba(255,255,255,0.25)" stroke-width="0.9" fill="none"/>
                                <path d="M 50 25 L 53 25 L 53 45 L 55 45 M 50 70 L 53 70 L 53 45" stroke="rgba(255,255,255,0.25)" stroke-width="1.2" fill="none" opacity="0.8"/>
                                <path d="M 105 10 L 94 10 L 94 15 L 80 15 M 105 20 L 94 20 L 94 15" stroke="rgba(255,255,255,0.15)" stroke-width="0.8" fill="none"/>
                                <path d="M 105 30 L 94 30 L 94 35 L 80 35 M 105 40 L 94 40 L 94 35" stroke="rgba(255,255,255,0.15)" stroke-width="0.8" fill="none"/>
                                <path d="M 80 15 L 68 15 L 68 25 L 60 25 M 80 35 L 68 35 L 68 25" stroke="rgba(255,255,255,0.25)" stroke-width="0.9" fill="none"/>
                                <path d="M 105 55 L 94 55 L 94 60 L 80 60 M 105 65 L 94 65 L 94 60" stroke="rgba(255,255,255,0.15)" stroke-width="0.8" fill="none"/>
                                <path d="M 105 75 L 94 75 L 94 80 L 80 80 M 105 85 L 94 85 L 94 80" stroke="rgba(255,255,255,0.15)" stroke-width="0.8" fill="none"/>
                                <path d="M 80 60 L 68 60 L 68 70 L 60 70 M 80 80 L 68 80 L 68 70" stroke="rgba(255,255,255,0.25)" stroke-width="0.9" fill="none"/>
                                <path d="M 60 25 L 57 25 L 57 45 L 55 45 M 60 70 L 57 70 L 57 45" stroke="rgba(255,255,255,0.25)" stroke-width="1.2" fill="none" opacity="0.8"/>
                                <line x1="55" y1="45" x2="55" y2="92" stroke="var(--accent-green)" stroke-width="1.5"/>
                                <?php for($y = 10; $y <= 40; $y+=10): ?><circle cx="5" cy="<?php echo $y; ?>" r="1.5" fill="var(--accent-green)"/><?php endfor; ?>
                                <?php for($y = 55; $y <= 85; $y+=10): ?><circle cx="5" cy="<?php echo $y; ?>" r="1.5" fill="var(--accent-green)"/><?php endfor; ?>
                                <?php for($y = 10; $y <= 40; $y+=10): ?><circle cx="105" cy="<?php echo $y; ?>" r="1.5" fill="var(--accent-green)"/><?php endfor; ?>
                                <?php for($y = 55; $y <= 85; $y+=10): ?><circle cx="105" cy="<?php echo $y; ?>" r="1.5" fill="var(--accent-green)"/><?php endfor; ?>
                                <polygon points="55,87 61,97 49,97" fill="#42f485"/>
                                <circle cx="55" cy="102" r="4" fill="#42f485" class="winner-pulse-glow"/>
                            </svg>
                        </div>
                        <p class="protocol-copy protocol-copy-light">
                            16-variant converging knockout matrix for the Weekly Series Champion.
                        </p>
                    </div>
                    <button class="status-badge-hz" onclick="stubAction('openEngine:P3:F')">GRAND FINALE</button>
                </div>
            </div>

            <div class="panel-header roster-header">Conway Glyphs (<?php echo count($glyphs); ?>)</div>
            <div class="roster-container">
                <?php foreach ($glyphs as $glyph):
                    $key       = workbenchGlyphKey((string)$glyph['BATTLE_NAME']);
                    $stats     = $careerStats[$key] ?? ['series_count' => 0, 'gold' => 0, 'silver' => 0, 'bronze' => 0];
                    $pCount    = $stats['series_count'];
                    $owner     = (string)($glyph['OWNER'] ?? 'SYSTEM');
                    $safeName  = htmlspecialchars((string)$glyph['BATTLE_NAME'], ENT_QUOTES, 'UTF-8');
                    $safeOwner = htmlspecialchars($owner, ENT_QUOTES, 'UTF-8');
                ?>
                    <div class="glyph-matrix-card"
                        data-gens="<?php echo (int)$glyph['GENERATIONS']; ?>"
                        data-peak="<?php echo (int)$glyph['PEAK']; ?>"
                        data-originBin="<?php echo htmlspecialchars((string)$glyph['BIN'], ENT_QUOTES, 'UTF-8'); ?>"
                        data-originHash="<?php echo htmlspecialchars((string)$glyph['HASH'], ENT_QUOTES, 'UTF-8'); ?>"
                        data-owner="<?php echo $safeOwner; ?>"
                        data-name="<?php echo $safeName; ?>"
                        data-series-count="<?php echo $pCount; ?>">
                        <div class="glyph-card-inner">
                            <div class="glyph-card-main">
                                <div class="glyph-header-row">
                                    <div class="glyph-identity">
                                        <h3 title="<?php echo $safeName; ?>"><?php echo $safeName; ?></h3>
                                    </div>
                                    <div class="pip-bar-container">
                                        <?php if ($stats['gold'] > 0 || $stats['silver'] > 0 || $stats['bronze'] > 0): ?>
                                            <div class="podium-group">
                                                <?php if ($stats['gold'] > 0): ?><span class="medal-badge medal-gold">★ <?php echo $stats['gold']; ?></span><?php endif; ?>
                                                <?php if ($stats['silver'] > 0): ?><span class="medal-badge medal-silver">★ <?php echo $stats['silver']; ?></span><?php endif; ?>
                                                <?php if ($stats['bronze'] > 0): ?><span class="medal-badge medal-bronze">★ <?php echo $stats['bronze']; ?></span><?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php
                                        if ($pCount > 0) {
                                            $golds  = (int)floor($pCount / 5);
                                            $greens = $pCount % 5;
                                            for ($i = 0; $i < $golds; $i++) {
                                                echo '<svg width="7" height="10" viewBox="0 0 7 10"><polyline points="1,1 6,5 1,9" fill="none" stroke="#f4d042" stroke-width="2.2" stroke-linecap="round"/></svg>';
                                            }
                                            for ($i = 0; $i < $greens; $i++) {
                                                echo '<svg width="6" height="10" viewBox="0 0 6 10"><polyline points="1,1 5,5 1,9" fill="none" stroke="var(--accent-green)" stroke-width="1.6" stroke-linecap="round"/></svg>';
                                            }
                                        } else {
                                            echo '<span class="pip-rookie-label">NEW</span>';
                                        }
                                        ?>
                                    </div>
                                </div>
                                <div class="glyph-info-compact">
                                    <div title="Owner: <?php echo $safeOwner; ?>">Owner: <?php echo $safeOwner; ?></div>
                                    <div class="glyph-stats-line">
                                        GENS: <?php echo (int)$glyph['GENERATIONS']; ?> | PEAK: <?php echo (int)$glyph['PEAK']; ?>
                                    </div>
                                </div>
                            </div>
                            <div class="glyph-preview" data-pattern="<?php echo htmlspecialchars((string)$glyph['BIN'], ENT_QUOTES, 'UTF-8'); ?>"></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="timeline-control-panel">
            <h2 class="panel-header panel-header-compact">
                Canonical Timeline
                <span class="status-badge" id="tva-status">STANDBY</span>
            </h2>
            <h3 class="control-label">NIST Pulse <span id="pulseID"></span></h3>
            <div class="seed-display-box" id="raw-pulse-box">AWAITING QUANTUM HARVEST</div>
            <h3 class="control-label">Compressed Engine Seed (FNV-1a 32-bit):</h3>
            <div class="seed-display-box seed-display-value" id="coerced-seed-box">0000000000</div>
            <button class="action-button" id="prune-timeline-btn" onclick="stubAction('harvestNistPulse')">Retrieve NIST Pulse</button>

            <div class="control-section">
                <h3 class="control-section-title">[ LAYER 01 ] GLYPH ELIGIBILITY FILTERS</h3>
                <div class="filter-stack">
                    <label>GENERATION RANGE (MIN - MAX)</label>
                    <div class="filter-inputs">
                        <input type="number" id="gen-min" placeholder="0">
                        <input type="number" id="gen-max" placeholder="9999">
                    </div>
                    <label>PEAK RANGE (MIN - MAX)</label>
                    <div class="filter-inputs">
                        <input type="number" id="peak-min" placeholder="0">
                        <input type="number" id="peak-max" placeholder="9999">
                    </div>
                    <label>HASH REQUIREMENT</label>
                    <input type="text" id="hash-req" placeholder="0x..." class="full-width-input">
                    <button class="action-button" id="apply-filter-btn" onclick="applyFilter()">Apply Filter</button>
                </div>
            </div>

            <div class="control-section">
                <h3 class="control-section-title">[ LAYER 02 ] SCORE (RE-)CALCULATION</h3>
                <button class="action-button" id="trigger-recalc-btn" onclick="stubAction('recalcScores')">TRIGGER SCORE RE-CALC</button>
                <div id="recalc-status" class="recalc-status"></div>
            </div>
        </div>
    </div>
</div>

<div id="draw-modal" class="modal-overlay">
    <h2 class="modal-title-green" id="first-draw-title">DRAW MODAL STUB</h2>
    <div id="draw-columns" class="draw-columns-grid">
        <div id="col-MONDAY" class="group-col"><h3>GROUP A</h3></div>
        <div id="col-TUESDAY" class="group-col"><h3>GROUP B</h3></div>
        <div id="col-WEDNESDAY" class="group-col"><h3>GROUP C</h3></div>
        <div id="col-THURSDAY" class="group-col"><h3>GROUP D</h3></div>
    </div>
</div>

<div id="tournament-modal" class="tournament-modal-overlay">
    <h2 class="tournament-modal-title" id="final-draw-title">INITIATING QUANTUM SHUFFLE...</h2>
    <div class="tournament-bracket-grid">
        <div class="bracket-side-col">
            <div class="bracket-round-label">Round of 16 (Left)</div>
            <div class="bracket-pair-group"><div class="group-col" id="tourney-glyph-1"></div><div class="group-col" id="tourney-glyph-2"></div></div>
            <div class="bracket-pair-group"><div class="group-col" id="tourney-glyph-3"></div><div class="group-col" id="tourney-glyph-4"></div></div>
            <div class="bracket-pair-group"><div class="group-col" id="tourney-glyph-5"></div><div class="group-col" id="tourney-glyph-6"></div></div>
            <div class="bracket-pair-group"><div class="group-col" id="tourney-glyph-7"></div><div class="group-col" id="tourney-glyph-8"></div></div>
        </div>

        <div class="bracket-mid-col">
            <div class="bracket-round-label">Quarter-Finals</div>
            <div class="bracket-slot-box"></div>
            <div class="bracket-slot-box"></div>
        </div>

        <div class="bracket-semi-col">
            <div class="bracket-round-label">Semi-Final 1</div>
            <div class="bracket-slot-box bracket-slot-semi"></div>
        </div>

        <div class="bracket-center-col">
            <div>
                <div class="bracket-gold-title">Grand Championship</div>
                <div class="bracket-gold-box"></div>
            </div>
            <div>
                <div class="bracket-bronze-title">3rd Place Playoff</div>
                <div class="bracket-bronze-box">
                    <div class="bracket-bronze-line">M13 LOSER</div>
                    <div>M14 LOSER</div>
                </div>
            </div>
            <div class="bracket-awaiting-text">AWAITING RESOLUTION</div>
        </div>

        <div class="bracket-semi-col">
            <div class="bracket-round-label bracket-round-label-right">Semi-Final 2</div>
            <div class="bracket-slot-box bracket-slot-semi"></div>
        </div>

        <div class="bracket-mid-col">
            <div class="bracket-round-label bracket-round-label-right">Quarter-Finals</div>
            <div class="bracket-slot-box"></div>
            <div class="bracket-slot-box"></div>
        </div>

        <div class="bracket-side-col">
            <div class="bracket-round-label bracket-round-label-right">Round of 16 (Right)</div>
            <div class="bracket-pair-group"><div class="group-col" id="tourney-glyph-9"></div><div class="group-col" id="tourney-glyph-10"></div></div>
            <div class="bracket-pair-group"><div class="group-col" id="tourney-glyph-11"></div><div class="group-col" id="tourney-glyph-12"></div></div>
            <div class="bracket-pair-group"><div class="group-col" id="tourney-glyph-13"></div><div class="group-col" id="tourney-glyph-14"></div></div>
            <div class="bracket-pair-group"><div class="group-col" id="tourney-glyph-15"></div><div class="group-col" id="tourney-glyph-16"></div></div>
        </div>
    </div>
</div>

<script>
    const CSRF_TOKEN = document.querySelector('meta[name="csrf-token"]')?.content || '';

    document.addEventListener('DOMContentLoaded', () => {
        renderGlyphPreviews();
        updateClock();
        setInterval(updateClock, 1000);
    });

    function updateClock() {
        document.getElementById('clock-readout').innerText =
            'SYSTEM EPOCH: ' + new Date().toISOString().replace('T', ' ').substring(0, 19) + ' UTC';
    }

    function renderGlyphPreviews() {
        document.querySelectorAll('.glyph-preview').forEach(container => {
            const card = container.closest('.glyph-matrix-card');
            const hash = card?.getAttribute('data-originHash') || '';
            const hexColor = hash.length >= 9 ? '#' + hash.substring(3, 9) : 'var(--accent-green)';
            const pattern = container.getAttribute('data-pattern') || '';
            const size = 16;
            let svg = `<svg width="40" height="40" viewBox="0 0 ${size} ${size}">`;
            for (let i = 0; i < pattern.length; i++) {
                if (pattern[i] === '1') {
                    const x = i % size;
                    const y = Math.floor(i / size);
                    svg += `<rect x="${x}" y="${y}" width="0.8" height="0.8" fill="${hexColor}" />`;
                }
            }
            svg += '</svg>';
            container.innerHTML = svg;
        });
    }

    function applyFilter() {
        const minGen = parseInt(document.getElementById('gen-min').value, 10) || 0;
        const maxGen = parseInt(document.getElementById('gen-max').value, 10) || 999999;
        const minPeak = parseInt(document.getElementById('peak-min').value, 10) || 0;
        const maxPeak = parseInt(document.getElementById('peak-max').value, 10) || 999999;
        const hashReq = (document.getElementById('hash-req').value || '').trim().toLowerCase();

        const cards = document.querySelectorAll('.glyph-matrix-card');
        let activeCount = 0;

        cards.forEach(card => {
            const gens = parseInt(card.getAttribute('data-gens'), 10) || 0;
            const peak = parseInt(card.getAttribute('data-peak'), 10) || 0;
            const hash = (card.getAttribute('data-originHash') || '').toLowerCase();
            const matchesHash = !hashReq || hash.startsWith(hashReq.replace(/^0x/i, ''));
            const match = gens >= minGen && gens <= maxGen && peak >= minPeak && peak <= maxPeak && matchesHash;
            card.classList.toggle('offline', !match);
            if (match) activeCount++;
        });

        const header = document.querySelector('.roster-container')?.previousElementSibling;
        if (header) header.innerText = `Conway Glyphs (${activeCount})`;
    }

    function stubAction(name) {
        const status = document.getElementById('recalc-status');
        if (status) {
            status.style.color = '#f4d042';
            status.innerText = `STUBBED: ${name} (mutations disabled in scaffold)`;
        }
        console.info('[workbench-scaffold]', name, { hasCsrf: Boolean(CSRF_TOKEN) });
    }
</script>
</body>
</html>
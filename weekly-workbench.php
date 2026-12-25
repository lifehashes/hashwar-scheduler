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

// 2. Resolve schedule context + canonical hshwr_series.id, series_type & status
$scheduleId        = (isset($_GET['schedule_id']) && ctype_digit((string)$_GET['schedule_id'])) ? (int)$_GET['schedule_id'] : null;
$legacySeriesParam = (isset($_GET['series_id']) && ctype_digit((string)$_GET['series_id'])) ? (int)$_GET['series_id'] : null;
$scheduleMeta      = null;

try {
    if ($scheduleId !== null) {
        $metaStmt = $pdo->prepare("
            SELECT
                hs.id,
                hs.season_year,
                hs.entry_kind,
                hs.series_code,
                hs.season_block,
                hs.weight_class,
                hs.start_date,
                hs.end_date,
                s.id AS hshwr_series_id,
                s.status AS series_status,
                s.series_type AS series_type
            FROM `hshwr_schedule` hs
            LEFT JOIN `hshwr_series` s ON s.schedule_id = hs.id
            WHERE hs.id = ?
            LIMIT 1
        ");
        $metaStmt->execute([$scheduleId]);
        $scheduleMeta = $metaStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } elseif ($legacySeriesParam !== null) {
        $bridgeStmt = $pdo->prepare("
            SELECT
                hs.id,
                hs.season_year,
                hs.entry_kind,
                hs.series_code,
                hs.season_block,
                hs.weight_class,
                hs.start_date,
                hs.end_date,
                s.id AS hshwr_series_id,
                s.status AS series_status,
                s.series_type AS series_type
            FROM `hshwr_schedule` hs
            LEFT JOIN `hshwr_series` s ON s.schedule_id = hs.id
            WHERE hs.entry_kind = 'SERIES'
              AND CAST(hs.series_code AS UNSIGNED) = ?
            ORDER BY hs.season_year DESC, hs.id DESC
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

$hshwrSeriesId = !empty($scheduleMeta['hshwr_series_id']) ? (int)$scheduleMeta['hshwr_series_id'] : null;
$seriesStatus  = strtoupper(trim((string)($scheduleMeta['series_status'] ?? '')));
$entryKind     = strtoupper(trim((string)($scheduleMeta['entry_kind'] ?? 'SERIES')));
$seasonBlock   = trim((string)($scheduleMeta['season_block'] ?? ''));
$weightClass   = trim((string)($scheduleMeta['weight_class'] ?? ''));
$seriesType    = strtoupper(trim((string)($scheduleMeta['series_type'] ?? '')));
if ($seriesType === '') {
    $seriesType = ($entryKind === 'PLAYOFF') ? 'PLAYOFF' : 'WEEKLY';
}
$isPlayoffSlot = ($entryKind === 'PLAYOFF' || $seriesType === 'PLAYOFF');

$seriesId = $legacySeriesParam;
if ($seriesId === null && $scheduleMeta && preg_match('/^\d+$/', (string)$scheduleMeta['series_code'])) {
    $seriesId = (int)$scheduleMeta['series_code'];
}

$isSchedulePast = false;
if ($scheduleMeta && !empty($scheduleMeta['end_date'])) {
    $isSchedulePast = strtotime((string)$scheduleMeta['end_date']) < strtotime(date('Y-m-d'));
}

// 3. Read eligible Conway Glyphs (plus any HASHWAR=0 glyphs already seeded in this playoff)
$glyphs = [];
try {
    if ($hshwrSeriesId !== null && $isPlayoffSlot) {
        $stmt = $pdo->prepare("
            SELECT DISTINCT
                g.BATTLE_NAME, g.ITERATIONS AS GENERATIONS, g.PEAK, g.MAX, g.OWNER, g.BIN, g.HASH
            FROM `GLYPHREG` g
            WHERE g.GRID_SIZE = '16'
              AND (
                  g.HASHWAR = '1'
                  OR EXISTS (
                      SELECT 1
                      FROM `hshwr_series_participants` hsp
                      WHERE hsp.hshwr_series_id = :sid
                        AND UPPER(TRIM(hsp.glyph_name)) = UPPER(TRIM(g.BATTLE_NAME))
                  )
              )
            ORDER BY g.BATTLE_NAME ASC
        ");
        $stmt->execute([':sid' => $hshwrSeriesId]);
        $glyphs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmt = $pdo->query("
            SELECT BATTLE_NAME, ITERATIONS AS GENERATIONS, PEAK, MAX, OWNER, BIN, HASH
            FROM `GLYPHREG`
            WHERE GRID_SIZE = '16' AND HASHWAR = '1'
            ORDER BY BATTLE_NAME ASC
        ");
        $glyphs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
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
        $careerStats[$key] = [
            'series_count' => (int)$row['series_count'],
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

// 5. Live Phase Hydration (read-only against hshwr_series_participants)
$phaseStandings   = ['A' => [], 'B' => [], 'C' => [], 'D' => []];
$phaseOneAdvances = [];
$phaseTwoWinners  = [];
$phaseCounts      = ['1' => 0, '2' => 0, '3' => 0];

if ($hshwrSeriesId !== null) {
    try {
        $cntStmt = $pdo->prepare("
            SELECT phase_id, COUNT(*) AS cnt
            FROM `hshwr_series_participants`
            WHERE hshwr_series_id = ?
            GROUP BY phase_id
        ");
        $cntStmt->execute([$hshwrSeriesId]);
        foreach ($cntStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $phaseCounts[(string)$r['phase_id']] = (int)$r['cnt'];
        }

        $standingsStmt = $pdo->prepare("
            SELECT
                hsp.group_label,
                hsp.glyph_name,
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
            GROUP BY hsp.group_label, hsp.glyph_name
            ORDER BY hsp.group_label ASC, total_score DESC, hsp.glyph_name ASC
        ");
        $standingsStmt->execute([$hshwrSeriesId]);
        foreach ($standingsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grp = strtoupper((string)$row['group_label']);
            if (isset($phaseStandings[$grp])) {
                $phaseStandings[$grp][] = [
                    'glyph_name'  => (string)$row['glyph_name'],
                    'total_score' => (int)$row['total_score'],
                ];
            }
        }

        // Top 3 per group from Phase 1
        foreach ($phaseStandings as $grp => $rows) {
            foreach (array_slice($rows, 0, 3) as $entry) {
                $phaseOneAdvances[] = [
                    'glyph_name'  => $entry['glyph_name'],
                    'group_label' => $grp,
                    'total_score' => $entry['total_score'],
                ];
            }
        }

        // Phase 2 winners (4 Redemption brackets)
        $p2Stmt = $pdo->prepare("
            WITH MatchResults AS (
                SELECT
                    m.tournament_id,
                    m.p1_glyph_name,
                    m.p2_glyph_name,
                    hsp.group_label,
                    CASE WHEN mr.total_p1 > mr.total_p2 THEN 1 ELSE 0 END AS p1_win,
                    CASE WHEN mr.total_p2 > mr.total_p1 THEN 1 ELSE 0 END AS p2_win
                FROM `matches` m
                INNER JOIN (
                    SELECT DISTINCT tournament_id, group_label
                    FROM `hshwr_series_participants`
                    WHERE hshwr_series_id = :sid1 AND phase_id = '2'
                ) hsp ON m.tournament_id = hsp.tournament_id
                LEFT JOIN (
                    SELECT
                        match_id,
                        SUM(p1_final_score) AS total_p1,
                        SUM(p2_final_score) AS total_p2
                    FROM `match_rounds`
                    GROUP BY match_id
                ) mr ON m.id = mr.match_id
            ),
            UnpivotedWins AS (
                SELECT group_label, p1_glyph_name AS glyph_name, p1_win AS win_count FROM MatchResults
                UNION ALL
                SELECT group_label, p2_glyph_name AS glyph_name, p2_win AS win_count FROM MatchResults
            ),
            AggregatedWins AS (
                SELECT
                    glyph_name,
                    group_label,
                    SUM(win_count) AS total_wins,
                    ROW_NUMBER() OVER (
                        PARTITION BY group_label
                        ORDER BY SUM(win_count) DESC, glyph_name ASC
                    ) AS win_rank
                FROM UnpivotedWins
                GROUP BY group_label, glyph_name
            )
            SELECT glyph_name, group_label, total_wins
            FROM AggregatedWins
            WHERE win_rank = 1
            ORDER BY group_label ASC
        ");
        $p2Stmt->execute(['sid1' => $hshwrSeriesId]);
        $phaseTwoWinners = $p2Stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $phaseStandings   = ['A' => [], 'B' => [], 'C' => [], 'D' => []];
        $phaseOneAdvances = [];
        $phaseTwoWinners  = [];
    }
}

$isSeriesLocked = $isSchedulePast
    || in_array($seriesStatus, ['COMPLETED', 'LOCKED', 'ARCHIVED'], true)
    || ($phaseCounts['3'] >= 16);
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
                [SCHED #<?php echo (int)$scheduleMeta['id']; ?><?php if ($hshwrSeriesId): ?> // SERIES #<?php echo $hshwrSeriesId; ?><?php endif; ?> // <?php echo htmlspecialchars((string)$scheduleMeta['season_year']); ?> // <?php echo htmlspecialchars((string)$scheduleMeta['series_code']); ?> // <?php echo htmlspecialchars($seriesType); ?><?php if ($seasonBlock !== ''): ?> // <?php echo htmlspecialchars($seasonBlock); ?><?php endif; ?><?php if ($isSeriesLocked): ?> // LOCKED<?php endif; ?>]
            <?php elseif ($seriesId !== null): ?>
                [LEGACY SERIES #<?php echo (int)$seriesId; ?>]
            <?php endif; ?>
        </span>
        <span id="clock-readout">SYSTEM EPOCH: SYNCHRONIZING...</span>
    </div>

    <div class="master-layout">
        <div class="master-column">
            <div class="workbench-header">
                <h1 class="workbench-title"><?php echo $isPlayoffSlot ? 'Playoff Series Workbench' : 'Weekly Series Workbench'; ?></h1>
                <p class="workbench-subtitle">
                    <?php if ($isPlayoffSlot): ?>
                        Playoff mode active: block-ranked 32-glyph seeding from season_block (<?php echo htmlspecialchars($seasonBlock ?: 'UNSET', ENT_QUOTES, 'UTF-8'); ?>) into hshwr_series (series_type=PLAYOFF).
                    <?php else: ?>
                        Step 3 active: CSRF-hardened transactional draw, Phase 2 commit &amp; finale endpoints wired to hshwr_series.
                    <?php endif; ?>
                </p>
            </div>

            <div class="timeline-container-horizontal">
                <div class="day-protocol-block-hz">
                    <div class="day-identity-hz">
                        <div class="day-name-hz">SUNDAY</div>
                        <div class="day-code-hz"><?php echo $isPlayoffSlot ? 'PHASE_01 // SEED' : 'PHASE_01 // DRAW'; ?></div>
                    </div>
                    <div>
                        <div class="protocol-title-hz"><?php echo $isPlayoffSlot ? 'Playoff Seeding' : 'Glyph Selection'; ?></div>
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
                        <p class="protocol-copy">
                            <?php if ($phaseCounts['1'] >= 32): ?>
                                <?php echo $isPlayoffSlot ? 'Playoff roster seeded' : 'Draw committed'; ?> (<?php echo $phaseCounts['1']; ?> entries in Phase 1).
                            <?php elseif ($phaseCounts['1'] > 0): ?>
                                Partial draw detected (<?php echo $phaseCounts['1']; ?> / 32 entries).
                            <?php elseif ($isPlayoffSlot): ?>
                                Awaiting seed: rank top 32 Glyphs from block <?php echo htmlspecialchars($seasonBlock ?: 'UNSET', ENT_QUOTES, 'UTF-8'); ?> and snake-seed into 4 groups.
                            <?php else: ?>
                                Awaiting draw: harvest a NIST pulse to assign 32 Glyphs into 4 groups.
                            <?php endif; ?>
                        </p>
                    </div>
                    <button id="rnd-draw-btn" class="status-badge-hz <?php echo $phaseCounts['1'] >= 32 ? 'active' : 'pending'; ?>" onclick="executeDrawAction()">
                        <?php echo $phaseCounts['1'] >= 32 ? 'DRAWN' : ($isPlayoffSlot ? 'PLAYOFF SEED' : 'RND DRAW'); ?>
                    </button>
                </div>

                <?php
                $rrDays = [
                    'MONDAY'    => ['GROUP A', '8RR', 'A'],
                    'TUESDAY'   => ['GROUP B', '8RR', 'B'],
                    'WEDNESDAY' => ['GROUP C', '8RR', 'C'],
                    'THURSDAY'  => ['GROUP D', '8RR', 'D'],
                ];
                foreach ($rrDays as $dayName => $info):
                    $groupLetter = $info[2];
                    $rows        = $phaseStandings[$groupLetter] ?? [];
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
                                <?php for ($i = 0; $i < 8; $i++):
                                    $rankClass = $i < 3 ? 'row-advance' : ($i < 7 ? 'row-redemption' : 'row-pruned');
                                    $entry     = $rows[$i] ?? null;
                                    $label     = $entry ? sprintf('%02d. %s', $i + 1, $entry['glyph_name']) : sprintf('%02d. --', $i + 1);
                                    $pts       = $entry ? (string)$entry['total_score'] : '--';
                                ?>
                                <tr class="<?php echo $rankClass; ?>">
                                    <td title="<?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td class="score-right"><?php echo htmlspecialchars($pts, ENT_QUOTES, 'UTF-8'); ?></td>
                                </tr>
                                <?php endfor; ?>
                            </tbody>
                        </table>
                    </div>
                    <button class="status-badge-hz engine-launch-btn" data-phase="1" onclick="openEngine(1, '<?php echo $groupLetter; ?>')">GROUP <?php echo $groupLetter; ?></button>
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
                            Phase 2 entries: <?php echo $phaseCounts['2']; ?> · Phase 3 finalists: <?php echo $phaseCounts['3']; ?>.
                        </p>
                    </div>
                    <div class="button-group-container">
                        <div class="button-row-grid">
                            <button class="status-badge-hz btn-compact engine-launch-btn" data-phase="2" onclick="openEngine(2, 'A')">GRP A</button>
                            <button class="status-badge-hz btn-compact engine-launch-btn" data-phase="2" onclick="openEngine(2, 'B')">GRP B</button>
                            <button class="status-badge-hz btn-compact engine-launch-btn" data-phase="2" onclick="openEngine(2, 'C')">GRP C</button>
                            <button class="status-badge-hz btn-compact engine-launch-btn" data-phase="2" onclick="openEngine(2, 'D')">GRP D</button>
                        </div>
                        <button id="commit-phase2-btn" class="status-badge-hz btn-full" onclick="commitPhase2()">COMMIT PHASE 2</button>
                        <button id="final-draw-btn" class="status-badge-hz btn-full" onclick="compileFinalDraw()">FINAL DRAW</button>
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
                    <button class="status-badge-hz engine-launch-btn" data-phase="3" onclick="openEngine(3, 'F')">GRAND FINALE</button>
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
                        data-series-count="<?php echo $pCount; ?>"
                        data-gold="<?php echo (int)$stats['gold']; ?>"
                        data-silver="<?php echo (int)$stats['silver']; ?>"
                        data-bronze="<?php echo (int)$stats['bronze']; ?>">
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
            <button class="action-button" id="prune-timeline-btn">Retrieve NIST Pulse</button>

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
                <button class="action-button" id="trigger-recalc-btn" onclick="triggerScoreRecalc()">TRIGGER SCORE RE-CALC</button>
                <div id="recalc-status" class="recalc-status"></div>
            </div>

            <div class="control-section">
                <h3 class="control-section-title">[ LAYER 03 ] SAFETY LOCK</h3>
                <label class="unlock-override-row" for="unlock-override-toggle">
                    <input type="checkbox" id="unlock-override-toggle" onchange="checkButtonReadiness()">
                    <span>UNLOCK_OVERRIDE (allow engine launch on locked/past series)</span>
                </label>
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
    const WORKBENCH_CTX = <?php echo json_encode([
        'schedule_id'       => $scheduleId,
        'hshwr_series_id'   => $hshwrSeriesId,
        'legacy_series_id'  => $seriesId,
        'entry_kind'        => $entryKind,
        'series_type'       => $seriesType,
        'is_playoff'        => $isPlayoffSlot,
        'season_block'      => $seasonBlock,
        'weight_class'      => $weightClass,
        'series_status'     => $seriesStatus,
        'is_schedule_past'  => $isSchedulePast,
        'is_series_locked'  => $isSeriesLocked,
        'phase_counts'      => $phaseCounts,
        'phase1_advances'   => $phaseOneAdvances,
        'phase2_winners'    => $phaseTwoWinners,
    ], JSON_UNESCAPED_SLASHES); ?>;

    document.addEventListener('DOMContentLoaded', () => {
        renderGlyphPreviews();
        updateClock();
        setInterval(updateClock, 1000);

        const harvestBtn = document.getElementById('prune-timeline-btn');
        if (harvestBtn) {
            harvestBtn.addEventListener('click', harvestNistPulse);
        }

        checkButtonReadiness();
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

        checkButtonReadiness();
    }

    function isUnlockOverrideActive() {
        return Boolean(document.getElementById('unlock-override-toggle')?.checked);
    }

    function checkButtonReadiness() {
        const status = document.getElementById('tva-status')?.innerText.trim();
        const eligibleCount = document.querySelectorAll('.glyph-matrix-card:not(.offline)').length;
        const p1Count = Number(WORKBENCH_CTX.phase_counts?.['1'] || 0);
        const p2Count = Number(WORKBENCH_CTX.phase_counts?.['2'] || 0);
        const p3Count = Number(WORKBENCH_CTX.phase_counts?.['3'] || 0);
        const isLocked = Boolean(WORKBENCH_CTX.is_series_locked);
        const override = isUnlockOverrideActive();
        const isPlayoff = Boolean(WORKBENCH_CTX.is_playoff);

        const drawBtn = document.getElementById('rnd-draw-btn');
        if (drawBtn) {
            const drawReady = isPlayoff
                ? (!isLocked && p1Count < 32)
                : (!isLocked && p1Count < 32 && status === 'LOCKED' && eligibleCount >= 32);
            drawBtn.disabled = !drawReady;
        }

        const commitP2Btn = document.getElementById('commit-phase2-btn');
        if (commitP2Btn) {
            const p2Ready = !isLocked && p1Count >= 32 && p2Count < 16;
            commitP2Btn.disabled = !p2Ready;
        }

        const finalDrawBtn = document.getElementById('final-draw-btn');
        if (finalDrawBtn) {
            const finalReady = !isLocked && p1Count >= 32 && p2Count >= 16 && p3Count < 16 && status === 'LOCKED';
            finalDrawBtn.disabled = !finalReady;
        }

        document.querySelectorAll('.engine-launch-btn').forEach(btn => {
            const blocked = isLocked && !override;
            btn.classList.toggle('is-locked-engine', blocked);
            btn.title = blocked
                ? 'Locked: enable UNLOCK_OVERRIDE to launch engine for a past or completed series'
                : 'Open Adversarial Conway Conflict Engine';
        });
    }

    function clampSignedInt32(unsignedVal) {
        const n = Number(unsignedVal) >>> 0;
        return n > 2147483647 ? n - 4294967296 : n;
    }

    function harvestNistPulse() {
        const btn = document.getElementById('prune-timeline-btn');
        const pulseBox = document.getElementById('raw-pulse-box');
        const seedBox = document.getElementById('coerced-seed-box');
        const statusBadge = document.getElementById('tva-status');
        const pulseIdEl = document.getElementById('pulseID');

        btn.disabled = true;
        btn.innerText = 'Harvesting Pulse...';
        statusBadge.innerText = 'HARVESTING';
        statusBadge.style.background = 'rgba(244, 208, 66, 0.2)';
        statusBadge.style.color = '#f4d042';

        const nowMs = Date.now();
        fetch(`https://beacon.nist.gov/beacon/2.0/pulse/time/previous/${nowMs}`)
            .then(res => {
                if (!res.ok) throw new Error('NIST beacon HTTP ' + res.status);
                return res.json();
            })
            .then(data => {
                const rawHex = String(data?.pulse?.outputValue || '');
                const pulseIndex = data?.pulse?.pulseIndex ?? '';
                if (!rawHex) throw new Error('Missing pulse outputValue');

                const engineSeed = clampSignedInt32(fnv1a32(rawHex));
                updatePulseUI(rawHex, pulseBox);
                updateSeedUI(engineSeed, btn, seedBox);

                if (pulseIdEl) pulseIdEl.innerText = `(ID ${pulseIndex}):`;
                statusBadge.innerText = 'LOCKED';
                statusBadge.style.background = 'rgba(66, 244, 133, 0.2)';
                statusBadge.style.color = 'var(--accent-green)';
            })
            .catch(err => {
                console.warn('[nist-fallback]', err);
                const fallbackHex = 'A576F821B000CD91BFA3C672B10906BC';
                const engineSeed = clampSignedInt32(fnv1a32(fallbackHex));

                pulseBox.innerText = fallbackHex + ' [LOCAL TIMELINE FALLBACK]';
                seedBox.innerText = String(engineSeed);
                statusBadge.innerText = 'PRUNED FALLBACK';
                statusBadge.style.background = 'rgba(244, 66, 66, 0.2)';
                statusBadge.style.color = '#f44242';
            })
            .finally(() => {
                btn.disabled = false;
                btn.innerText = 'Retrieve NIST Pulse';
                checkButtonReadiness();
            });
    }

    function updatePulseUI(rawHex, pulseBox) {
        const duration = 1200;
        const frameMs = 30;
        const totalFrames = Math.max(1, Math.floor(duration / frameMs));
        let frame = 0;

        if (pulseBox._animTimer) clearInterval(pulseBox._animTimer);
        pulseBox._animTimer = setInterval(() => {
            const revealCount = Math.floor((frame / totalFrames) * rawHex.length);
            let out = rawHex.slice(0, revealCount);
            for (let i = revealCount; i < rawHex.length; i++) {
                out += '0123456789ABCDEF'[Math.floor(Math.random() * 16)];
            }
            pulseBox.innerText = out;
            frame++;
            if (frame > totalFrames) {
                clearInterval(pulseBox._animTimer);
                pulseBox.innerText = rawHex;
            }
        }, frameMs);
    }

    function updateSeedUI(engineSeed, btn, seedBox) {
        const target = String(engineSeed);
        const duration = 900;
        const frameMs = 40;
        const totalFrames = Math.max(1, Math.floor(duration / frameMs));
        let frame = 0;

        if (btn._seedTimer) clearInterval(btn._seedTimer);
        btn._seedTimer = setInterval(() => {
            const revealCount = Math.floor((frame / totalFrames) * target.length);
            let out = '';
            for (let i = 0; i < target.length; i++) {
                if (target[i] === '-' || i < revealCount) {
                    out += target[i];
                } else {
                    out += String(Math.floor(Math.random() * 10));
                }
            }
            seedBox.innerText = out;
            frame++;
            if (frame > totalFrames) {
                clearInterval(btn._seedTimer);
                seedBox.innerText = target;
            }
        }, frameMs);
    }

    function openEngine(phase, group) {
        const override = isUnlockOverrideActive();
        if (WORKBENCH_CTX.is_series_locked && !override) {
            const status = document.getElementById('recalc-status');
            if (status) {
                status.style.color = '#f4d042';
                status.innerText = 'BLOCKED: Series is locked/past. Enable UNLOCK_OVERRIDE to inspect.';
            }
            return;
        }

        const url = new URL('http://lifehashes.net/adversarial-conway-dev/index.php');
        if (WORKBENCH_CTX.schedule_id) {
            url.searchParams.set('schedule_id', WORKBENCH_CTX.schedule_id);
        }
        if (WORKBENCH_CTX.hshwr_series_id) {
            url.searchParams.set('hshwr_series_id', WORKBENCH_CTX.hshwr_series_id);
        }
        if (WORKBENCH_CTX.legacy_series_id) {
            url.searchParams.set('series_id', WORKBENCH_CTX.legacy_series_id);
        }
        if (phase !== undefined && phase !== null) {
            url.searchParams.set('phase', phase);
        }
        if (group !== undefined && group !== null) {
            url.searchParams.set('group', group);
        }
        if (override && WORKBENCH_CTX.is_series_locked) {
            url.searchParams.set('force', '1');
        }
        window.open(url.toString(), '_blank');
    }

    function seededRandom(seed) {
        let s = Math.abs(parseInt(seed, 10) || 1) % 2147483647;
        if (s <= 0) s = 1;
        return function () {
            s = (s * 16807) % 2147483647;
            return (s - 1) / 2147483646;
        };
    }

    async function postWorkbenchJson(endpoint, payload) {
        const res = await fetch(endpoint, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': CSRF_TOKEN,
            },
            body: JSON.stringify(payload),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.status !== 'success') {
            throw new Error(data.message || `HTTP ${res.status}`);
        }
        return data;
    }

    function executeDrawAction() {
        if (WORKBENCH_CTX.is_playoff) {
            return seedPlayoffDraw();
        }
        return executeRndDraw();
    }

    function buildChevronSvg(stroke, strokeWidth, width) {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('width', String(width));
        svg.setAttribute('height', '10');
        svg.setAttribute('viewBox', `0 0 ${width} 10`);
        const poly = document.createElementNS('http://www.w3.org/2000/svg', 'polyline');
        const tipX = width - 1;
        poly.setAttribute('points', `1,1 ${tipX},5 1,9`);
        poly.setAttribute('fill', 'none');
        poly.setAttribute('stroke', stroke);
        poly.setAttribute('stroke-width', String(strokeWidth));
        poly.setAttribute('stroke-linecap', 'round');
        svg.appendChild(poly);
        return svg;
    }

    function buildFallbackGlyphCard(entry) {
        const card = document.createElement('div');
        card.className = 'glyph-matrix-card';
        const name = String(entry?.name || 'UNKNOWN');
        const owner = String(entry?.owner || 'SYSTEM');
        const gold = Number(entry?.gold ?? entry?.gold_count ?? 0) || 0;
        const silver = Number(entry?.silver ?? entry?.silver_count ?? 0) || 0;
        const bronze = Number(entry?.bronze ?? entry?.bronze_count ?? 0) || 0;
        const seriesCount = Number(entry?.series_count ?? entry?.series_apps ?? 0) || 0;

        card.dataset.name = name;
        card.dataset.owner = owner;
        card.dataset.seriesCount = String(seriesCount);
        card.dataset.gold = String(gold);
        card.dataset.silver = String(silver);
        card.dataset.bronze = String(bronze);

        const inner = document.createElement('div');
        inner.className = 'glyph-card-inner';
        const main = document.createElement('div');
        main.className = 'glyph-card-main';
        const headerRow = document.createElement('div');
        headerRow.className = 'glyph-header-row';

        const identity = document.createElement('div');
        identity.className = 'glyph-identity';
        const h3 = document.createElement('h3');
        h3.title = name;
        h3.textContent = name;
        identity.appendChild(h3);
        headerRow.appendChild(identity);

        const pipBar = document.createElement('div');
        pipBar.className = 'pip-bar-container';

        if (gold > 0 || silver > 0 || bronze > 0) {
            const podium = document.createElement('div');
            podium.className = 'podium-group';
            const addMedal = (cls, count) => {
                if (count <= 0) return;
                const badge = document.createElement('span');
                badge.className = `medal-badge ${cls}`;
                badge.textContent = `★ ${count}`;
                podium.appendChild(badge);
            };
            addMedal('medal-gold', gold);
            addMedal('medal-silver', silver);
            addMedal('medal-bronze', bronze);
            pipBar.appendChild(podium);
        }

        if (seriesCount > 0) {
            const golds = Math.floor(seriesCount / 5);
            const greens = seriesCount % 5;
            for (let i = 0; i < golds; i++) {
                pipBar.appendChild(buildChevronSvg('#f4d042', 2.2, 7));
            }
            for (let i = 0; i < greens; i++) {
                pipBar.appendChild(buildChevronSvg('var(--accent-green)', 1.6, 6));
            }
        } else {
            const rookie = document.createElement('span');
            rookie.className = 'pip-rookie-label';
            rookie.textContent = 'NEW';
            pipBar.appendChild(rookie);
        }

        headerRow.appendChild(pipBar);
        main.appendChild(headerRow);

        const info = document.createElement('div');
        info.className = 'glyph-info-compact';
        const ownerDiv = document.createElement('div');
        ownerDiv.title = `Owner: ${owner}`;
        ownerDiv.textContent = `Owner: ${owner}`;
        const noteDiv = document.createElement('div');
        noteDiv.className = 'glyph-stats-line';
        noteDiv.textContent = 'HASHWAR: 0 // MEDALIST';
        info.appendChild(ownerDiv);
        info.appendChild(noteDiv);
        main.appendChild(info);

        inner.appendChild(main);
        card.appendChild(inner);
        return card;
    }

    async function seedPlayoffDraw() {
        const statusEl = document.getElementById('recalc-status');
        const btn = document.getElementById('rnd-draw-btn');
        const seedVal = (document.getElementById('coerced-seed-box')?.innerText || '').trim();

        if (!WORKBENCH_CTX.schedule_id || WORKBENCH_CTX.is_series_locked) {
            return;
        }
        if (btn) btn.disabled = true;

        try {
            const result = await postWorkbenchJson('php/seed-playoff.php', {
                schedule_id: WORKBENCH_CTX.schedule_id,
                seed: seedVal,
            });
            WORKBENCH_CTX.hshwr_series_id = result.hshwr_series_id;
            WORKBENCH_CTX.series_type = result.series_type || 'PLAYOFF';
            WORKBENCH_CTX.phase_counts['1'] = result.inserted_rows || 32;
            if (btn) btn.innerText = 'DRAWN';
            checkButtonReadiness();

            const cardByName = new Map();
            document.querySelectorAll('.glyph-matrix-card').forEach(card => {
                cardByName.set(String(card.dataset.name || '').toUpperCase(), card);
            });

            const dayMap = {
                A: 'MONDAY',
                B: 'TUESDAY',
                C: 'WEDNESDAY',
                D: 'THURSDAY',
            };
            document.getElementById('draw-modal').style.display = 'block';
            Object.entries(dayMap).forEach(([grp, day]) => {
                const col = document.getElementById(`col-${day}`);
                if (!col) return;
                col.querySelectorAll('.glyph-matrix-card').forEach(n => n.remove());
                const members = result.groups?.[grp] || [];
                members.forEach(entry => {
                    const src = cardByName.get(String(entry.name || '').toUpperCase());
                    if (src) {
                        col.appendChild(src.cloneNode(true));
                    } else {
                        col.appendChild(buildFallbackGlyphCard(entry));
                    }
                });
            });

            document.getElementById('first-draw-title').innerText =
                `PLAYOFF SEEDED (${result.designation || 'PLAYOFF'} // SERIES #${result.hshwr_series_id})`;
            if (statusEl) {
                statusEl.style.color = 'var(--accent-green)';
                statusEl.innerText = `PLAYOFF SEEDED (${result.inserted_rows} ROWS)`;
            }
        } catch (err) {
            if (statusEl) { statusEl.style.color = '#ef4444'; statusEl.innerText = 'SEED ERR: ' + err.message; }
            checkButtonReadiness();
        }
    }

    async function executeRndDraw() {
        const status = document.getElementById('tva-status')?.innerText.trim();
        const engineSeed = Math.abs(parseInt(document.getElementById('coerced-seed-box')?.innerText || '0', 10) || 0);
        const eligible = Array.from(document.querySelectorAll('.glyph-matrix-card:not(.offline)'));
        const statusEl = document.getElementById('recalc-status');

        if (!WORKBENCH_CTX.schedule_id || WORKBENCH_CTX.is_series_locked || status !== 'LOCKED' || eligible.length < 32) {
            return;
        }

        const rng = seededRandom(engineSeed);
        const byOwner = {};
        eligible.forEach(card => {
            const owner = card.getAttribute('data-owner') || 'SYSTEM';
            (byOwner[owner] ||= []).push(card);
        });

        const selected = [];
        const counts = {};
        const rest = [];

        Object.keys(byOwner).forEach(owner => {
            const pool = byOwner[owner];
            const idx = Math.floor(rng() * pool.length);
            selected.push(pool[idx]);
            counts[owner] = 1;
            pool.forEach((g, i) => { if (i !== idx) rest.push(g); });
        });

        for (let i = rest.length - 1; i > 0; i--) {
            const j = Math.floor(rng() * (i + 1));
            [rest[i], rest[j]] = [rest[j], rest[i]];
        }
        for (const g of rest) {
            if (selected.length === 32) break;
            const owner = g.getAttribute('data-owner') || 'SYSTEM';
            counts[owner] = counts[owner] || 0;
            if (counts[owner] < 4) {
                selected.push(g);
                counts[owner]++;
            }
        }
        if (selected.length < 32) {
            alert(`Could only draw ${selected.length}/32 Glyphs under fairness/cap rules.`);
            return;
        }

        for (let i = selected.length - 1; i > 0; i--) {
            const j = Math.floor(rng() * (i + 1));
            [selected[i], selected[j]] = [selected[j], selected[i]];
        }

        const labels = ['A', 'B', 'C', 'D'];
        const participants = [];
        labels.forEach((label, idx) => {
            selected.slice(idx * 8, (idx + 1) * 8).forEach(card => {
                participants.push({ name: card.dataset.name, group: label, phase: 1 });
            });
        });

        const btn = document.getElementById('rnd-draw-btn');
        if (btn) btn.disabled = true;

        try {
            const result = await postWorkbenchJson('php/save-draw.php', {
                schedule_id: WORKBENCH_CTX.schedule_id,
                participants,
            });
            WORKBENCH_CTX.hshwr_series_id = result.hshwr_series_id;
            WORKBENCH_CTX.phase_counts['1'] = 32;
            checkButtonReadiness();

            const dayKeys = ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY'];
            document.getElementById('draw-modal').style.display = 'block';
            dayKeys.forEach((day, idx) => {
                const col = document.getElementById(`col-${day}`);
                col.querySelectorAll('.glyph-matrix-card').forEach(n => n.remove());
                selected.slice(idx * 8, (idx + 1) * 8).forEach(card => col.appendChild(card.cloneNode(true)));
            });
            document.getElementById('first-draw-title').innerText = `DRAW COMMITTED (SERIES #${result.hshwr_series_id})`;
            if (statusEl) {
                statusEl.style.color = 'var(--accent-green)';
                statusEl.innerText = `DRAW COMMITTED (${result.inserted_rows} ROWS)`;
            }
        } catch (err) {
            if (statusEl) { statusEl.style.color = '#ef4444'; statusEl.innerText = 'DRAW ERR: ' + err.message; }
            checkButtonReadiness();
        }
    }

    async function commitPhase2() {
        const statusEl = document.getElementById('recalc-status');
        const btn = document.getElementById('commit-phase2-btn');
        if (btn) btn.disabled = true;

        try {
            const result = await postWorkbenchJson('php/commit_phase2.php', {
                schedule_id: WORKBENCH_CTX.schedule_id,
            });
            WORKBENCH_CTX.phase_counts['2'] = 16;
            checkButtonReadiness();
            if (statusEl) {
                statusEl.style.color = 'var(--accent-green)';
                statusEl.innerText = `PHASE 2 COMMITTED (${result.inserted_rows} ROWS)`;
            }
        } catch (err) {
            if (statusEl) { statusEl.style.color = '#ef4444'; statusEl.innerText = 'P2 ERR: ' + err.message; }
            checkButtonReadiness();
        }
    }

    async function compileFinalDraw() {
        const statusEl = document.getElementById('recalc-status');
        const engineSeed = Math.abs(parseInt(document.getElementById('coerced-seed-box')?.innerText || '0', 10) || 0);
        const allowed = new Set([
            ...(WORKBENCH_CTX.phase1_advances || []).map(x => String(x.glyph_name).toUpperCase()),
            ...(WORKBENCH_CTX.phase2_winners || []).map(x => String(x.glyph_name).toUpperCase()),
        ]);

        const finalists = Array.from(document.querySelectorAll('.glyph-matrix-card'))
            .filter(card => allowed.has(String(card.dataset.name || '').toUpperCase()));

        if (finalists.length !== 16) {
            if (statusEl) { statusEl.style.color = '#ef4444'; statusEl.innerText = `FINAL ERR: expected 16 qualifiers, got ${finalists.length}`; }
            return;
        }

        const rng = seededRandom(engineSeed);
        for (let i = finalists.length - 1; i > 0; i--) {
            const j = Math.floor(rng() * (i + 1));
            [finalists[i], finalists[j]] = [finalists[j], finalists[i]];
        }

        const participants = finalists.map(card => ({ name: card.dataset.name.toUpperCase(), group: 'final', phase: 3 }));
        const btn = document.getElementById('final-draw-btn');
        if (btn) btn.disabled = true;

        try {
            const result = await postWorkbenchJson('php/save-next-stage.php', {
                schedule_id: WORKBENCH_CTX.schedule_id,
                participants,
            });
            WORKBENCH_CTX.phase_counts['3'] = 16;
            checkButtonReadiness();

            const modal = document.getElementById('tournament-modal');
            modal.style.display = 'block';
            for (let i = 1; i <= 16; i++) {
                const col = document.getElementById(`tourney-glyph-${i}`);
                col.innerHTML = '';
                col.appendChild(finalists[i - 1].cloneNode(true));
            }
            document.getElementById('final-draw-title').innerText = `FINAL DRAW COMMITTED (SERIES #${result.hshwr_series_id})`;
            if (statusEl) {
                statusEl.style.color = 'var(--accent-green)';
                statusEl.innerText = `FINAL DRAW COMMITTED (${result.inserted_rows} ROWS)`;
            }
        } catch (err) {
            if (statusEl) { statusEl.style.color = '#ef4444'; statusEl.innerText = 'FINAL ERR: ' + err.message; }
            checkButtonReadiness();
        }
    }

    async function triggerScoreRecalc() {
        const btn = document.getElementById('trigger-recalc-btn');
        const statusEl = document.getElementById('recalc-status');
        if (!btn || !statusEl) return;

        btn.disabled = true;
        btn.innerText = 'RE-CALCULATING...';
        statusEl.style.color = '#f4d042';
        statusEl.innerText = 'COMPUTING MATRIX SCORES...';

        try {
            const res = await fetch('api/recalc-scores.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': CSRF_TOKEN,
                },
                body: JSON.stringify({
                    schedule_id: WORKBENCH_CTX.schedule_id,
                    hshwr_series_id: WORKBENCH_CTX.hshwr_series_id,
                }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                throw new Error(data.error || data.message || `HTTP ${res.status}`);
            }
            statusEl.style.color = 'var(--accent-green)';
            statusEl.innerText = 'RE-CALCULATION COMPLETE';
        } catch (err) {
            statusEl.style.color = '#ef4444';
            statusEl.innerText = 'ERR: ' + err.message;
        } finally {
            btn.disabled = false;
            btn.innerText = 'TRIGGER SCORE RE-CALC';
        }
    }
</script>
</body>
</html>
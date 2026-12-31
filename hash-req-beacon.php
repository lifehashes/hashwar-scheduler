<?php
declare(strict_types=1);

ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_samesite', 'Strict');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    ini_set('session.cookie_secure', 1);
}
session_start();

include_once __DIR__ . '/../../priv/db_conf_laniakea.php';

// 1. Operator authentication & authorization guard (matches weekly-workbench.php)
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

// Optional live count of matching 64-char hashes in GLYPHREG (AJAX helper)
if (isset($_GET['action']) && $_GET['action'] === 'count_prefix') {
    header('Content-Type: application/json; charset=utf-8');
    $prefix = preg_replace('/[^0-9a-fA-F]/', '', (string)($_GET['prefix'] ?? ''));
    $prefix = substr(strtolower($prefix), 0, 64);
    $matches = 0;
    $sample = [];

    try {
        if ($prefix !== '') {
            $stmt = $pdo->prepare("
                SELECT BATTLE_NAME, HASH
                FROM `GLYPHREG`
                WHERE LOWER(TRIM(HASH)) LIKE ?
                ORDER BY BATTLE_NAME ASC
                LIMIT 8
            ");
            $stmt->execute([$prefix . '%']);
            $sample = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $cntStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM `GLYPHREG`
                WHERE LOWER(TRIM(HASH)) LIKE ?
            ");
            $cntStmt->execute([$prefix . '%']);
            $matches = (int)$cntStmt->fetchColumn();
        }
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Query failed']);
        exit;
    }

    echo json_encode([
        'ok'      => true,
        'prefix'  => $prefix,
        'count'   => $matches,
        'samples' => $sample,
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
    <title>HASHWAR // HASH REQUIREMENT BEACON</title>
    <link rel="stylesheet" href="new_styles.css">
    <script src="js/hashing.js"></script>
    <style>
        html, body {
            height: 100%;
            overflow: hidden;
        }
        .outer-frame {
            height: 100dvh;
            max-height: 100dvh;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            padding: 14px 18px;
            box-sizing: border-box;
        }
        .stat-line {
            margin-bottom: 12px;
            flex-shrink: 0;
            font-size: 0.82rem;
        }
        .beacon-shell {
            flex: 1;
            min-height: 0;
            width: 100%;
            max-width: none;
            margin: 0;
            display: grid;
            grid-template-columns: minmax(0, 1.48fr) minmax(300px, 0.52fr);
            gap: 16px;
            align-items: stretch;
        }
        .beacon-card {
            min-height: 0;
            height: 100%;
            border: 1px solid rgba(66, 244, 133, 0.28);
            background: rgba(6, 12, 9, 0.88);
            padding: 14px 16px;
            gap: 10px;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .beacon-card .panel-header {
            padding-bottom: 6px;
            margin-bottom: 0;
            font-size: 0.88rem;
            letter-spacing: 1.2px;
        }

        /* Stargate-inspired centered stage headers & snapping chevrons */
        .stage-block {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 5px;
            width: 100%;
        }
        .stage-heading-row {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
            width: 100%;
        }
        .stage-title-centered {
            font-size: 0.82rem;
            letter-spacing: 1.8px;
            text-transform: uppercase;
            text-align: center;
            color: #d6e8d6;
            font-weight: 700;
        }
        .chevron-rack {
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .chevron-glyph {
            width: 16px;
            height: 12px;
            color: rgba(120, 150, 130, 0.35);
            transform: translateY(-7px) scale(0.86);
            transition: transform 0.22s cubic-bezier(0.18, 1.45, 0.35, 1),
                        color 0.18s ease,
                        filter 0.22s ease;
        }
        .chevron-rack[data-state="active"] .chevron-glyph {
            color: #f4d042;
            transform: translateY(-2px) scale(1.04);
            filter: drop-shadow(0 0 5px rgba(244, 208, 66, 0.55));
        }
        .chevron-rack[data-state="locked"] .chevron-glyph {
            color: var(--accent-green, #42f485);
            transform: translateY(0) scale(1);
            filter: drop-shadow(0 0 7px rgba(66, 244, 133, 0.75));
        }
        .chevron-rack.snap-pulse .chevron-glyph {
            animation: chevronSnap 340ms cubic-bezier(0.16, 1.55, 0.32, 1) both;
        }
        .chevron-rack.snap-pulse .chevron-glyph:nth-child(2) { animation-delay: 45ms; }

        @keyframes chevronSnap {
            0%   { transform: translateY(-14px) scale(1.32); color: #ffffff; filter: drop-shadow(0 0 12px #42f485); }
            65%  { transform: translateY(2px) scale(0.95); }
            100% { transform: translateY(0) scale(1); color: var(--accent-green, #42f485); filter: drop-shadow(0 0 7px rgba(66, 244, 133, 0.75)); }
        }

        .stage-box-wrap {
            position: relative;
            width: 100%;
            min-height: 78px;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 1px solid rgba(255, 255, 255, 0.16);
            background: #020503;
            padding: 8px 14px;
            transition: border-color 0.2s ease, box-shadow 0.25s ease;
        }
        .stage-box-wrap.is-active {
            border-color: rgba(244, 208, 66, 0.75);
            box-shadow: 0 0 14px rgba(244, 208, 66, 0.2);
        }
        .stage-box-wrap.is-locked {
            border-color: rgba(66, 244, 133, 0.78);
            box-shadow: 0 0 18px rgba(66, 244, 133, 0.24);
        }
        .stage-box-wrap.lock-flash {
            animation: stageLockFlash 420ms ease-out;
        }
        @keyframes stageLockFlash {
            0%   { box-shadow: 0 0 28px rgba(66, 244, 133, 0.8); }
            100% { box-shadow: 0 0 18px rgba(66, 244, 133, 0.24); }
        }

        /* Harmonized typography across all three stage output boxes */
        .stage-output {
            width: 100%;
            border: none;
            background: transparent;
            text-align: center;
            font-family: 'Courier New', Courier, monospace;
            font-size: 1.02rem;
            font-weight: 700;
            line-height: 1.42;
            letter-spacing: 0.08em;
            color: var(--accent-green, #42f485);
            word-break: break-word;
            font-variant-numeric: tabular-nums;
        }
        .stage-output.pulse-hex {
            font-size: 0.96rem;
            letter-spacing: 0.05em;
            word-break: break-all;
        }
        .stage-output.seed-val {
            font-size: 1.28rem;
            letter-spacing: 0.16em;
        }

        .seg-bar {
            display: flex;
            width: 100%;
            height: 24px;
            border: 1px solid rgba(255,255,255,0.16);
            overflow: hidden;
            font-family: monospace;
            font-size: 0.76rem;
            font-weight: bold;
            flex-shrink: 0;
        }
        .seg-x { background: rgba(66, 244, 133, 0.24); color: #42f485; display: flex; align-items: center; justify-content: center; }
        .seg-y { background: rgba(244, 208, 66, 0.24); color: #f4d042; display: flex; align-items: center; justify-content: center; }
        .seg-z { background: rgba(120, 144, 156, 0.20); color: #b0bec5; display: flex; align-items: center; justify-content: center; }
        .tri-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 10px;
        }
        .tri-box {
            border: 1px solid rgba(255,255,255,0.14);
            padding: 9px 10px;
            background: rgba(0,0,0,0.45);
            display: flex;
            flex-direction: column;
            gap: 5px;
        }
        .tri-box label { font-size: 0.72rem; letter-spacing: 0.8px; color: #b4c8b4; }
        .tri-box input[type="number"],
        .tri-box input[type="text"],
        .tri-box select {
            width: 100%;
            background: #020503;
            color: var(--accent-green, #42f485);
            border: 1px solid rgba(66,244,133,0.35);
            padding: 6px 8px;
            font-family: monospace;
            font-size: 0.86rem;
        }
        .hl-x { color: #42f485; font-weight: 700; }
        .hl-y { color: #f4d042; font-weight: 700; }
        .hl-y-lock { color: #fff3a1; text-shadow: 0 0 6px rgba(244, 208, 66, 0.55); }
        .hl-z { color: #90a4ae; }
        .meter-ok { color: #42f485; font-size: 0.84rem; }
        .meter-err { color: #ef4444; font-size: 0.84rem; }
        .btn-row {
            display: flex;
            flex-wrap: nowrap;
            gap: 10px;
        }
        .btn-row > .action-button {
            flex: 1 1 0;
            min-width: 0;
            padding: 9px 12px;
            font-size: 0.82rem;
            letter-spacing: 0.8px;
            white-space: nowrap;
        }
        .sample-list {
            font-family: monospace;
            font-size: 0.84rem;
            line-height: 1.55;
            color: #c2d1c2;
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        #match-samples {
            flex: 1;
            min-height: 0;
            overflow-y: auto;
            padding-right: 4px;
            border-top: 1px dashed rgba(66, 244, 133, 0.22);
            padding-top: 8px;
        }
        .recalc-status {
            font-size: 0.8rem;
            min-height: 1.1em;
        }
        @media (max-width: 920px) {
            html, body, .outer-frame {
                height: auto;
                max-height: none;
                overflow: auto;
            }
            .beacon-shell {
                grid-template-columns: 1fr;
                height: auto;
            }
            .beacon-card {
                height: auto;
                overflow: visible;
            }
            .btn-row {
                flex-wrap: wrap;
            }
        }
    </style>
</head>
<body>
<div class="outer-frame">
    <div class="stat-line">
        <span class="stat-line-title">
            BUREAU OF ENTROPY // OPERATOR: <?php echo $currentOperator; ?> // HASH_REQUIREMENT_BEACON
        </span>
        <span id="clock-readout">SYSTEM EPOCH: SYNCHRONIZING...</span>
    </div>

    <div class="beacon-shell">
        <section class="beacon-card">
            <div class="panel-header panel-header-compact">
                Canonical Timeline &amp; Chevron Sequence
                <span class="status-badge" id="tva-status">STANDBY</span>
            </div>

            <!-- STAGE 01: NIST PULSE -->
            <div class="stage-block">
                <div class="stage-heading-row">
                    <span class="chevron-rack" id="chev-pulse" data-state="idle" aria-hidden="true">
                        <svg class="chevron-glyph" viewBox="0 0 16 10"><polyline points="2,2 8,8 14,2" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <svg class="chevron-glyph" viewBox="0 0 16 10"><polyline points="2,2 8,8 14,2" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                    <span class="stage-title-centered">01 // NIST Pulse <span id="pulseID"></span></span>
                    <span class="chevron-rack" data-mirror="chev-pulse" data-state="idle" aria-hidden="true">
                        <svg class="chevron-glyph" viewBox="0 0 16 10"><polyline points="2,2 8,8 14,2" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <svg class="chevron-glyph" viewBox="0 0 16 10"><polyline points="2,2 8,8 14,2" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                </div>
                <div class="stage-box-wrap" id="wrap-pulse">
                    <div class="stage-output pulse-hex" id="raw-pulse-box">AWAITING QUANTUM HARVEST</div>
                </div>
            </div>

            <!-- STAGE 02: COMPRESSION -->
            <div class="stage-block">
                <div class="stage-heading-row">
                    <span class="chevron-rack" id="chev-seed" data-state="idle" aria-hidden="true">
                        <svg class="chevron-glyph" viewBox="0 0 16 10"><polyline points="2,2 8,8 14,2" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <svg class="chevron-glyph" viewBox="0 0 16 10"><polyline points="2,2 8,8 14,2" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                    <span class="stage-title-centered">02 // Compression (FNV-1a 32-bit Engine Seed)</span>
                    <span class="chevron-rack" data-mirror="chev-seed" data-state="idle" aria-hidden="true">
                        <svg class="chevron-glyph" viewBox="0 0 16 10"><polyline points="2,2 8,8 14,2" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <svg class="chevron-glyph" viewBox="0 0 16 10"><polyline points="2,2 8,8 14,2" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                </div>
                <div class="stage-box-wrap" id="wrap-seed">
                    <div class="stage-output seed-val" id="coerced-seed-box">0000000000</div>
                </div>
            </div>

            <div class="btn-row">
                <button class="action-button" id="prune-timeline-btn">Retrieve NIST Pulse</button>
                <button class="action-button" id="reroll-y-btn" onclick="rebuildTripartiteHash(true)">Lock y From Seed</button>
                <button class="action-button" id="reset-chevrons-btn" onclick="resetChevronSequence()">Reset Locks</button>
            </div>

            <div class="panel-header panel-header-compact" style="margin-top:2px;">
                64-Char Tripartite Hash Builder (i + j + k = 64)
                <span id="length-meter" class="meter-ok">64 / 64</span>
            </div>

            <div class="seg-bar" aria-label="Segment proportions">
                <div class="seg-x" id="bar-x" style="width:10%">x</div>
                <div class="seg-y" id="bar-y" style="width:20%">y</div>
                <div class="seg-z" id="bar-z" style="width:70%">z</div>
            </div>

            <div class="tri-grid">
                <div class="tri-box">
                    <label for="fixed-x">FIXED x (HEX)</label>
                    <input type="text" id="fixed-x" value="5" placeholder="e.g. 5">
                    <label for="len-i">LENGTH i (0-64)</label>
                    <input type="number" id="len-i" min="0" max="64" value="1">
                </div>
                <div class="tri-box">
                    <label for="len-j">RANDOMIZED y LENGTH j</label>
                    <input type="number" id="len-j" min="0" max="64" value="7">
                    <label for="y-salt">OPTIONAL SALT</label>
                    <input type="text" id="y-salt" value="" placeholder="block/tag">
                </div>
                <div class="tri-box">
                    <label for="len-k">REMAINDER k (AUTO)</label>
                    <input type="number" id="len-k" min="0" max="64" value="56" readonly>
                    <label for="z-mode">REMAINDER z MODE</label>
                    <select id="z-mode">
                        <option value="wildcard" selected>Wildcard (*)</option>
                        <option value="zero">Zero-pad (0)</option>
                        <option value="blank">Omit (prefix only)</option>
                    </select>
                </div>
            </div>

            <!-- STAGE 03: OUTPUT STRING -->
            <div class="stage-block">
                <div class="stage-heading-row">
                    <span class="chevron-rack" id="chev-output" data-state="idle" aria-hidden="true">
                        <svg class="chevron-glyph" viewBox="0 0 16 10"><polyline points="2,2 8,8 14,2" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <svg class="chevron-glyph" viewBox="0 0 16 10"><polyline points="2,2 8,8 14,2" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                    <span class="stage-title-centered">03 // Output String (x - y - z)</span>
                    <span class="chevron-rack" data-mirror="chev-output" data-state="idle" aria-hidden="true">
                        <svg class="chevron-glyph" viewBox="0 0 16 10"><polyline points="2,2 8,8 14,2" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <svg class="chevron-glyph" viewBox="0 0 16 10"><polyline points="2,2 8,8 14,2" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                </div>
                <div class="stage-box-wrap" id="wrap-output">
                    <div class="stage-output" id="composed-hash-box"></div>
                </div>
            </div>

            <div class="btn-row">
                <button class="action-button" onclick="copyHashRequirement(false)">Copy Prefix (x+y)</button>
                <button class="action-button" onclick="copyHashRequirement(true)">Copy 0x+Prefix</button>
                <button class="action-button" onclick="checkRegistryMatches()">Check GLYPHREG</button>
            </div>
            <div id="copy-status" class="recalc-status"></div>
        </section>

        <aside class="beacon-card">
            <div class="panel-header panel-header-compact">
                Slice Telemetry &amp; Registry Probe
            </div>
            <div class="sample-list" id="slice-telemetry">
                <div>x (fixed): <strong id="tel-x">-</strong></div>
                <div>y (NIST):  <strong id="tel-y">-</strong></div>
                <div>z (rem):   <strong id="tel-z">-</strong></div>
                <div>GLYPHREG prefix matches: <strong id="tel-matches">-</strong></div>
            </div>
            <div class="sample-list" id="match-samples"></div>
        </aside>
    </div>
</div>

<script>
    let currentPulseMeta = { pulseIndex: '', rawHex: '', seed: 0 };
    let yLockTimer = null;

    document.addEventListener('DOMContentLoaded', () => {
        updateClock();
        setInterval(updateClock, 1000);

        document.getElementById('prune-timeline-btn')?.addEventListener('click', harvestNistPulse);
        ['fixed-x', 'len-i', 'len-j', 'y-salt', 'z-mode'].forEach(id => {
            document.getElementById(id)?.addEventListener('input', () => syncLengthsAndRebuild('input', id));
            document.getElementById(id)?.addEventListener('change', () => syncLengthsAndRebuild('change', id));
        });

        const fallbackHex = 'A576F821B000CD91BFA3C672B10906BC';
        currentPulseMeta = {
            pulseIndex: 'LOCAL',
            rawHex: fallbackHex,
            seed: clampSignedInt32(fnv1a32(fallbackHex)),
        };
        document.getElementById('coerced-seed-box').innerText = String(currentPulseMeta.seed);
        rebuildTripartiteHash(false);
    });

    function setStageChevronState(stageKey, state, snap = false) {
        const racks = document.querySelectorAll(`#chev-${stageKey}, [data-mirror="chev-${stageKey}"]`);
        const wrap = document.getElementById(`wrap-${stageKey}`);

        racks.forEach(rack => {
            rack.dataset.state = state;
            if (snap) {
                rack.classList.remove('snap-pulse');
                void rack.offsetWidth;
                rack.classList.add('snap-pulse');
            }
        });

        if (wrap) {
            wrap.classList.toggle('is-active', state === 'active');
            wrap.classList.toggle('is-locked', state === 'locked');
            if (snap && state === 'locked') {
                wrap.classList.remove('lock-flash');
                void wrap.offsetWidth;
                wrap.classList.add('lock-flash');
            }
        }
    }

    function resetChevronSequence() {
        ['pulse', 'seed', 'output'].forEach(k => setStageChevronState(k, 'idle', false));
        const statusBadge = document.getElementById('tva-status');
        if (statusBadge) {
            statusBadge.innerText = 'STANDBY';
            statusBadge.style.background = '';
            statusBadge.style.color = '';
        }
    }

    function updateClock() {
        document.getElementById('clock-readout').innerText =
            'SYSTEM EPOCH: ' + new Date().toISOString().replace('T', ' ').substring(0, 19) + ' UTC';
    }

    function clampSignedInt32(unsignedVal) {
        const n = Number(unsignedVal) >>> 0;
        return n > 2147483647 ? n - 4294967296 : n;
    }

    function mulberry32(seedStr) {
        let h = 2166136261 >>> 0;
        for (let i = 0; i < seedStr.length; i++) {
            h ^= seedStr.charCodeAt(i);
            h = Math.imul(h, 16777619) >>> 0;
        }
        let a = h || 0x9e3779b9;
        return function () {
            a |= 0;
            a = (a + 0x6d2b79f5) | 0;
            let t = Math.imul(a ^ (a >>> 15), 1 | a);
            t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
            return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
        };
    }

    function updatePulseUI(rawHex, pulseBox, onComplete) {
        const duration = 1200;
        const frameMs = 30;
        const totalFrames = Math.max(1, Math.floor(duration / frameMs));
        let frame = 0;

        setStageChevronState('pulse', 'active', false);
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
                pulseBox._animTimer = null;
                pulseBox.innerText = rawHex;
                setStageChevronState('pulse', 'locked', true);
                if (typeof onComplete === 'function') onComplete();
            }
        }, frameMs);
    }

    function updateSeedUI(engineSeed, btn, seedBox, onComplete) {
        const target = String(engineSeed);
        const duration = 900;
        const frameMs = 40;
        const totalFrames = Math.max(1, Math.floor(duration / frameMs));
        let frame = 0;

        setStageChevronState('seed', 'active', false);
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
                btn._seedTimer = null;
                seedBox.innerText = target;
                setStageChevronState('seed', 'locked', true);
                if (typeof onComplete === 'function') onComplete();
            }
        }, frameMs);
    }

    function harvestNistPulse() {
        const btn = document.getElementById('prune-timeline-btn');
        const pulseBox = document.getElementById('raw-pulse-box');
        const seedBox = document.getElementById('coerced-seed-box');
        const statusBadge = document.getElementById('tva-status');
        const pulseIdEl = document.getElementById('pulseID');

        resetChevronSequence();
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
                const pulseIndex = String(data?.pulse?.pulseIndex ?? '');
                if (!rawHex) throw new Error('Missing pulse outputValue');

                const engineSeed = clampSignedInt32(fnv1a32(rawHex));
                currentPulseMeta = { pulseIndex, rawHex, seed: engineSeed };
                if (pulseIdEl) pulseIdEl.innerText = `(ID ${pulseIndex})`;

                updatePulseUI(rawHex, pulseBox, () => {
                    updateSeedUI(engineSeed, btn, seedBox, () => {
                        statusBadge.innerText = 'LOCKED';
                        statusBadge.style.background = 'rgba(66, 244, 133, 0.2)';
                        statusBadge.style.color = 'var(--accent-green)';
                        rebuildTripartiteHash(true);
                    });
                });
            })
            .catch(err => {
                console.warn('[nist-fallback]', err);
                const fallbackHex = 'A576F821B000CD91BFA3C672B10906BC';
                const engineSeed = clampSignedInt32(fnv1a32(fallbackHex));
                currentPulseMeta = { pulseIndex: 'FALLBACK', rawHex: fallbackHex, seed: engineSeed };

                updatePulseUI(fallbackHex, pulseBox, () => {
                    pulseBox.innerText = fallbackHex + ' [LOCAL TIMELINE FALLBACK]';
                    updateSeedUI(engineSeed, btn, seedBox, () => {
                        statusBadge.innerText = 'PRUNED FALLBACK';
                        statusBadge.style.background = 'rgba(244, 66, 66, 0.2)';
                        statusBadge.style.color = '#f44242';
                        rebuildTripartiteHash(true);
                    });
                });
            })
            .finally(() => {
                btn.disabled = false;
                btn.innerText = 'Retrieve NIST Pulse';
            });
    }

    function syncLengthsAndRebuild(eventType, sourceId) {
        const lenIEl = document.getElementById('len-i');
        const lenJEl = document.getElementById('len-j');
        const fixedXEl = document.getElementById('fixed-x');

        let cleanX = (fixedXEl.value || '').replace(/[^0-9a-fA-F]/g, '').toLowerCase();
        let i = parseInt(lenIEl.value, 10);
        if (Number.isNaN(i)) i = cleanX.length;
        i = Math.max(0, Math.min(64, i));

        if (sourceId === 'fixed-x' && eventType === 'input') {
            i = Math.min(64, cleanX.length);
            lenIEl.value = String(i);
        }

        let j = parseInt(lenJEl.value, 10);
        if (Number.isNaN(j)) j = 0;
        j = Math.max(0, Math.min(64 - i, j));
        lenJEl.max = String(Math.max(0, 64 - i));
        lenJEl.value = String(j);

        const k = Math.max(0, 64 - i - j);
        document.getElementById('len-k').value = String(k);

        rebuildTripartiteHash(false);
    }

    function rebuildTripartiteHash(animateLock = false) {
        const fixedRaw = (document.getElementById('fixed-x').value || '').replace(/[^0-9a-fA-F]/g, '').toLowerCase();
        const i = Math.max(0, Math.min(64, parseInt(document.getElementById('len-i').value, 10) || 0));
        const j = Math.max(0, Math.min(64 - i, parseInt(document.getElementById('len-j').value, 10) || 0));
        const k = Math.max(0, 64 - i - j);
        const salt = (document.getElementById('y-salt').value || '').trim();
        const zMode = document.getElementById('z-mode').value;

        const x = fixedRaw.length >= i
            ? fixedRaw.slice(0, i)
            : fixedRaw.padEnd(i, '0');

        const rng = mulberry32(`${currentPulseMeta.seed}|${currentPulseMeta.pulseIndex}|${i}|${j}|${salt}`);
        const hexChars = '0123456789abcdef';
        let y = '';
        for (let idx = 0; idx < j; idx++) {
            y += hexChars[Math.floor(rng() * 16)];
        }

        let z = '';
        if (zMode === 'wildcard') z = '*'.repeat(k);
        else if (zMode === 'zero') z = '0'.repeat(k);
        else z = '';

        const total = i + j + k;
        const meter = document.getElementById('length-meter');
        meter.textContent = `${total} / 64 (i=${i}, j=${j}, k=${k})`;
        meter.className = total === 64 ? 'meter-ok' : 'meter-err';

        document.getElementById('bar-x').style.width = `${(i / 64) * 100}%`;
        document.getElementById('bar-y').style.width = `${(j / 64) * 100}%`;
        document.getElementById('bar-z').style.width = `${(k / 64) * 100}%`;

        document.getElementById('tel-x').textContent = x || '(empty)';
        document.getElementById('tel-y').textContent = y || '(empty)';
        document.getElementById('tel-z').textContent = zMode === 'blank' ? '(omitted)' : `${k} chars (${zMode})`;
        window.__HASHWAR_PREFIX__ = x + y;

        const box = document.getElementById('composed-hash-box');
        if (yLockTimer) {
            clearInterval(yLockTimer);
            yLockTimer = null;
        }

        const renderSegments = (yDisplay, lockedCount) => {
            const lockedPart = yDisplay.slice(0, lockedCount);
            const shimmerPart = yDisplay.slice(lockedCount);
            box.innerHTML =
                `<span class="hl-x">${escapeHtml(x)}</span>` +
                `<span class="hl-y hl-y-lock">${escapeHtml(lockedPart)}</span>` +
                `<span class="hl-y">${escapeHtml(shimmerPart)}</span>` +
                `<span class="hl-z">${escapeHtml(z)}</span>`;
        };

        if (!animateLock || j === 0) {
            renderSegments(y, j);
            if (animateLock) setStageChevronState('output', 'locked', true);
            return;
        }

        setStageChevronState('output', 'active', false);
        const totalFrames = Math.max(8, j * 3);
        let frame = 0;
        yLockTimer = setInterval(() => {
            const lockedCount = Math.min(j, Math.floor((frame / totalFrames) * j));
            let displayY = y.slice(0, lockedCount);
            for (let idx = lockedCount; idx < j; idx++) {
                displayY += '0123456789ABCDEF'[Math.floor(Math.random() * 16)];
            }
            renderSegments(displayY, lockedCount);
            frame++;
            if (frame > totalFrames) {
                clearInterval(yLockTimer);
                yLockTimer = null;
                renderSegments(y, j);
                setStageChevronState('output', 'locked', true);
            }
        }, 35);
    }

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    }

    async function copyHashRequirement(with0x) {
        const prefix = window.__HASHWAR_PREFIX__ || '';
        const text = with0x ? `0x${prefix}` : prefix;
        const statusEl = document.getElementById('copy-status');
        try {
            await navigator.clipboard.writeText(text);
            statusEl.style.color = 'var(--accent-green, #42f485)';
            statusEl.textContent = `COPIED: ${text}`;
        } catch (e) {
            statusEl.style.color = '#f4d042';
            statusEl.textContent = `SELECT MANUALLY: ${text}`;
        }
    }

    async function checkRegistryMatches() {
        const prefix = window.__HASHWAR_PREFIX__ || '';
        const countEl = document.getElementById('tel-matches');
        const samplesEl = document.getElementById('match-samples');
        countEl.textContent = 'QUERYING...';

        try {
            const res = await fetch(`?action=count_prefix&prefix=${encodeURIComponent(prefix)}`);
            const data = await res.json();
            if (!data.ok) throw new Error(data.error || 'Failed');
            countEl.textContent = String(data.count);
            samplesEl.innerHTML = (data.samples || [])
                .map(r => `<div>• ${escapeHtml(r.BATTLE_NAME)} — <code>${escapeHtml(String(r.HASH || '').slice(0, 16))}…</code></div>`)
                .join('') || '<div>No matching hashes in GLYPHREG.</div>';
        } catch (e) {
            countEl.textContent = 'ERR';
            samplesEl.innerHTML = `<div>${escapeHtml(e.message)}</div>`;
        }
    }
</script>
</body>
</html>
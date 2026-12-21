<?php
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_samesite', 'Strict');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    ini_set('session.cookie_secure', 1);
}
session_start();

include_once __DIR__ . '/../../priv/db_conf_laniakea.php';

function trackerGlyphKey(string $name): string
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

// Roster metadata for selectors
$roster = [];
try {
    $regStmt = $pdo->query("
        SELECT
            g.BATTLE_NAME,
            g.OWNER,
            g.ITERATIONS,
            g.PEAK,
            g.BIN,
            g.HASH,
            COALESCE(c.series_count, 0) AS series_count,
            COALESCE(c.gold_count, 0)   AS gold_count,
            COALESCE(c.silver_count, 0) AS silver_count,
            COALESCE(c.bronze_count, 0) AS bronze_count
        FROM `GLYPHREG` g
        LEFT JOIN `hshwr_glyph_career` c
            ON c.glyph_name = g.BATTLE_NAME
        WHERE g.GRID_SIZE = '16' AND g.HASHWAR = '1'
        ORDER BY g.BATTLE_NAME ASC
    ");
    $roster = $regStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $roster = [];
}

// Chronological series log rows joined to hshwr_schedule for true season ordering
$seriesHistory = [];
try {
    $logStmt = $pdo->query("
        SELECT
            l.glyph_name,
            l.schedule_id,
            l.series_id,
            l.entry_kind,
            l.group_label,
            l.group_rank,
            l.total_score,
            l.wins,
            l.losses,
            l.outcome,
            l.medal,
            hs.season_year,
            hs.series_code,
            hs.weight_class,
            hs.start_date,
            hs.end_date
        FROM `hshwr_glyph_series_log` l
        LEFT JOIN `hshwr_schedule` hs
            ON hs.id = l.schedule_id
        ORDER BY
            COALESCE(hs.end_date, '1970-01-01') ASC,
            COALESCE(l.schedule_id, l.series_id, 0) ASC,
            l.id ASC
    ");

    while ($row = $logStmt->fetch(PDO::FETCH_ASSOC)) {
        $key = trackerGlyphKey((string)$row['glyph_name']);
        if ($key === '') {
            continue;
        }
        $seriesHistory[$key][] = [
            'glyph_name'   => (string)$row['glyph_name'],
            'schedule_id'  => $row['schedule_id'] !== null ? (int)$row['schedule_id'] : null,
            'series_id'    => $row['series_id'] !== null ? (int)$row['series_id'] : null,
            'entry_kind'   => (string)($row['entry_kind'] ?? 'SERIES'),
            'season_year'  => $row['season_year'] !== null ? (int)$row['season_year'] : null,
            'series_code'  => (string)($row['series_code'] ?? ($row['series_id'] ?? '')),
            'weight_class' => (string)($row['weight_class'] ?? ''),
            'end_date'     => (string)($row['end_date'] ?? ''),
            'group_label'  => (string)($row['group_label'] ?? ''),
            'group_rank'   => $row['group_rank'] !== null ? (int)$row['group_rank'] : null,
            'total_score'  => $row['total_score'] !== null ? (int)$row['total_score'] : 0,
            'wins'         => $row['wins'] !== null ? (int)$row['wins'] : 0,
            'losses'       => $row['losses'] !== null ? (int)$row['losses'] : 0,
            'outcome'      => (string)($row['outcome'] ?? ''),
            'medal'        => strtoupper((string)($row['medal'] ?? 'NONE')),
        ];
    }
} catch (PDOException $e) {
    $seriesHistory = [];
}

$glyphIndex = [];
foreach ($roster as $g) {
    $key = trackerGlyphKey((string)$g['BATTLE_NAME']);
    if ($key === '') continue;
    $glyphIndex[$key] = [
        'key'          => $key,
        'name'         => (string)$g['BATTLE_NAME'],
        'owner'        => (string)($g['OWNER'] ?? 'SYSTEM'),
        'iterations'   => (int)($g['ITERATIONS'] ?? 0),
        'peak'         => (int)($g['PEAK'] ?? 0),
        'bin'          => (string)($g['BIN'] ?? ''),
        'hash'         => (string)($g['HASH'] ?? ''),
        'series_count' => (int)($g['series_count'] ?? 0),
        'gold'         => (int)($g['gold_count'] ?? 0),
        'silver'       => (int)($g['silver_count'] ?? 0),
        'bronze'       => (int)($g['bronze_count'] ?? 0),
        'history'      => $seriesHistory[$key] ?? [],
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HASHWAR // GLYPH CAREER TRACKER</title>
    <style>
        :root {
            --bg: #0b1313;
            --panel: #132020;
            --panel-alt: #182929;
            --border: rgba(66, 244, 133, 0.25);
            --green: #42f485;
            --gold: #f4d042;
            --silver: #c9d1d9;
            --bronze: #d9822b;
            --red: #ef4444;
            --cyan: #38bdf8;
            --text: #e6edf3;
            --muted: #8b949e;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 20px;
            background: var(--bg);
            color: var(--text);
            font-family: 'Courier New', monospace;
        }
        .shell {
            max-width: 1520px;
            margin: 0 auto;
            border: 1px solid var(--border);
            background: rgba(12, 22, 22, 0.92);
            padding: 18px;
        }
        header {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            border-bottom: 1px solid var(--border);
            padding-bottom: 12px;
            margin-bottom: 16px;
        }
        .title { font-size: 1.2rem; color: var(--green); letter-spacing: 2px; font-weight: bold; }
        .controls { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
        select, button {
            background: var(--panel);
            color: var(--text);
            border: 1px solid var(--border);
            padding: 7px 11px;
            font-family: inherit;
            font-size: 0.8rem;
            cursor: pointer;
        }
        button.active { background: var(--green); color: #061010; font-weight: bold; }
        .compare-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin-bottom: 16px; }
        .compare-grid.single-mode { grid-template-columns: minmax(0, 1fr); }
        .glyph-card {
            background: var(--panel);
            border: 1px solid rgba(255,255,255,0.1);
            padding: 14px;
            display: grid;
            grid-template-columns: 56px 1fr;
            gap: 12px;
            align-items: center;
        }
        .glyph-card.slot-b { border-color: rgba(56, 189, 248, 0.45); }
        .kpis { display: flex; flex-wrap: wrap; gap: 14px; margin-top: 8px; font-size: 0.78rem; color: var(--muted); }
        .kpis strong { color: var(--text); }
        .viz-panel {
            background: var(--panel);
            border: 1px solid var(--border);
            padding: 14px;
            margin-bottom: 16px;
        }
        canvas { width: 100%; height: 320px; display: block; background: #070d0d; border: 1px solid rgba(255,255,255,0.06); }
        table { width: 100%; border-collapse: collapse; font-size: 0.78rem; }
        th, td { padding: 8px 10px; border-bottom: 1px solid rgba(255,255,255,0.08); text-align: left; }
        th { color: var(--green); text-transform: uppercase; font-size: 0.7rem; }
        .medal-gold { color: var(--gold); }
        .medal-silver { color: var(--silver); }
        .medal-bronze { color: var(--bronze); }
    </style>
</head>
<body>
<div class="shell">
    <header>
        <div class="title">HASHWAR // GLYPH CAREER TELEMETRY</div>
        <div class="controls">
            <button id="mode-single" class="active" onclick="setMode('single')">SINGLE GLYPH</button>
            <button id="mode-compare" onclick="setMode('compare')">SIDE-BY-SIDE (A VS B)</button>
            <select id="select-a" onchange="renderTracker()"></select>
            <select id="select-b" onchange="renderTracker()" style="display:none;"></select>
            <a href="weekly-overview.php" style="color:var(--green); text-decoration:none; font-size:0.8rem;">[ OVERVIEW ]</a>
        </div>
    </header>

    <div id="cards-wrap" class="compare-grid single-mode"></div>

    <div class="viz-panel">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
            <span style="color:var(--green); font-size:0.85rem;">PROGRESSION TRAJECTORY (SCORE &amp; W-L CADENCE)</span>
            <span id="h2h-summary" style="color:var(--cyan); font-size:0.8rem;"></span>
        </div>
        <canvas id="trajectory-canvas" width="1440" height="320"></canvas>
    </div>

    <div class="viz-panel">
        <div style="color:var(--green); font-size:0.85rem; margin-bottom:8px;">CHRONOLOGICAL SERIES LOG</div>
        <table>
            <thead>
                <tr>
                    <th>SEASON / CODE</th>
                    <th>GLYPH</th>
                    <th>GROUP / RANK</th>
                    <th>W - L</th>
                    <th>SCORE</th>
                    <th>MEDAL</th>
                    <th>OUTCOME</th>
                </tr>
            </thead>
            <tbody id="ledger-body"></tbody>
        </table>
    </div>
</div>

<script>
const GLYPHS = <?php echo json_encode(array_values($glyphIndex), JSON_UNESCAPED_UNICODE); ?>;
let mode = 'single';

function initSelectors() {
    const selA = document.getElementById('select-a');
    const selB = document.getElementById('select-b');
    const options = GLYPHS.map(g => `<option value="${g.key}">${escapeHtml(g.name)} (${g.series_count}S)</option>`).join('');
    selA.innerHTML = options;
    selB.innerHTML = options;
    if (GLYPHS.length > 1) selB.selectedIndex = 1;
    renderTracker();
}

function setMode(nextMode) {
    mode = nextMode;
    document.getElementById('mode-single').classList.toggle('active', mode === 'single');
    document.getElementById('mode-compare').classList.toggle('active', mode === 'compare');
    document.getElementById('select-b').style.display = mode === 'compare' ? 'inline-block' : 'none';
    document.getElementById('cards-wrap').classList.toggle('single-mode', mode === 'single');
    renderTracker();
}

function summarize(glyph) {
    const hist = glyph.history || [];
    let wins = 0, losses = 0, totalScore = 0, bestRank = null;
    for (const r of hist) {
        wins += r.wins || 0;
        losses += r.losses || 0;
        totalScore += r.total_score || 0;
        if (r.group_rank && (bestRank === null || r.group_rank < bestRank)) bestRank = r.group_rank;
    }
    return { wins, losses, totalScore, bestRank, count: hist.length };
}

function renderGlyphSvg(bin, hash) {
    const color = (hash && hash.length >= 9) ? '#' + hash.slice(3, 9) : '#42f485';
    let rects = '';
    for (let i = 0; i < (bin || '').length; i++) {
        if (bin[i] === '1') {
            rects += `<rect x="${i % 16}" y="${Math.floor(i / 16)}" width="0.9" height="0.9" fill="${color}"/>`;
        }
    }
    return `<svg width="56" height="56" viewBox="0 0 16 16" style="background:#070d0d;border:1px solid rgba(255,255,255,0.12);">${rects}</svg>`;
}

function renderTracker() {
    const byKey = Object.fromEntries(GLYPHS.map(g => [g.key, g]));
    const gA = byKey[document.getElementById('select-a').value] || GLYPHS[0];
    const gB = mode === 'compare' ? (byKey[document.getElementById('select-b').value] || GLYPHS[0]) : null;
    if (!gA) return;

    const targets = mode === 'compare' ? [gA, gB] : [gA];
    document.getElementById('cards-wrap').innerHTML = targets.map((g, idx) => {
        const s = summarize(g);
        return `
            <div class="glyph-card ${idx === 1 ? 'slot-b' : ''}">
                ${renderGlyphSvg(g.bin, g.hash)}
                <div>
                    <div style="font-size:1rem;font-weight:bold;color:${idx === 1 ? 'var(--cyan)' : 'var(--green)'};">${escapeHtml(g.name)}</div>
                    <div style="font-size:0.75rem;color:var(--muted);">Owner: ${escapeHtml(g.owner)} | GEN ${g.iterations} | PEAK ${g.peak}</div>
                    <div class="kpis">
                        <span>Series: <strong>${s.count}</strong></span>
                        <span>Record: <strong>${s.wins}W - ${s.losses}L</strong></span>
                        <span>Best Rank: <strong>${s.bestRank ? '#' + s.bestRank : '--'}</strong></span>
                        <span class="medal-gold">★ G:${g.gold}</span>
                        <span class="medal-silver">★ S:${g.silver}</span>
                        <span class="medal-bronze">★ B:${g.bronze}</span>
                    </div>
                </div>
            </div>
        `;
    }).join('');

    const h2hEl = document.getElementById('h2h-summary');
    if (mode === 'compare' && gB) {
        const sA = summarize(gA), sB = summarize(gB);
        const delta = sA.totalScore - sB.totalScore;
        h2hEl.textContent = `SCORE DELTA (A - B): ${delta >= 0 ? '+' : ''}${delta} PTS`;
    } else {
        h2hEl.textContent = '';
    }

    drawTrajectory(gA, gB);
    renderLedger(targets);
}

function drawTrajectory(gA, gB) {
    const canvas = document.getElementById('trajectory-canvas');
    const ctx = canvas.getContext('2d');
    const w = canvas.width, h = canvas.height;
    ctx.clearRect(0, 0, w, h);

    const seriesList = mode === 'compare' && gB
        ? [{ data: gA.history || [], color: '#42f485' }, { data: gB.history || [], color: '#38bdf8' }]
        : [{ data: gA.history || [], color: '#42f485' }];

    const maxLen = Math.max(1, ...seriesList.map(s => s.data.length));
    const maxScore = Math.max(100, ...seriesList.flatMap(s => s.data.map(r => r.total_score || 0)));
    const padL = 60, padR = 30, padT = 28, padB = 42;
    const plotW = w - padL - padR, plotH = h - padT - padB;

    ctx.strokeStyle = 'rgba(255,255,255,0.08)';
    ctx.lineWidth = 1;
    for (let i = 0; i <= 4; i++) {
        const y = padT + (plotH * i) / 4;
        ctx.beginPath(); ctx.moveTo(padL, y); ctx.lineTo(w - padR, y); ctx.stroke();
        ctx.fillStyle = '#8b949e'; ctx.font = '12px Courier New';
        ctx.fillText(Math.round(maxScore * (1 - i / 4)), 8, y + 4);
    }

    for (const s of seriesList) {
        if (!s.data.length) continue;
        ctx.strokeStyle = s.color;
        ctx.lineWidth = 2.5;
        ctx.beginPath();
        s.data.forEach((row, idx) => {
            const x = padL + (maxLen === 1 ? plotW / 2 : (plotW * idx) / (maxLen - 1));
            const y = padT + plotH - ((row.total_score || 0) / maxScore) * plotH;
            if (idx === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y);
        });
        ctx.stroke();

        s.data.forEach((row, idx) => {
            const x = padL + (maxLen === 1 ? plotW / 2 : (plotW * idx) / (maxLen - 1));
            const y = padT + plotH - ((row.total_score || 0) / maxScore) * plotH;
            ctx.fillStyle = row.medal === 'GOLD' ? '#f4d042' : s.color;
            ctx.beginPath(); ctx.arc(x, y, 5, 0, Math.PI * 2); ctx.fill();
            if (s.color === '#42f485') {
                ctx.fillStyle = '#8b949e';
                ctx.fillText(`${row.season_year || ''}#${row.series_code}`, x - 18, h - 14);
            }
        });
    }
}

function renderLedger(targets) {
    const rows = [];
    targets.forEach((g, idx) => {
        for (const r of (g.history || [])) {
            rows.push({ ...r, _slot: idx, _glyphName: g.name });
        }
    });
    rows.sort((a, b) => (a.end_date || '').localeCompare(b.end_date || '') || ((a.schedule_id || 0) - (b.schedule_id || 0)));

    document.getElementById('ledger-body').innerHTML = rows.map(r => `
        <tr>
            <td>${escapeHtml((r.season_year ? r.season_year + ' // ' : '') + r.series_code)}</td>
            <td style="color:${r._slot === 1 ? 'var(--cyan)' : 'var(--green)'};">${escapeHtml(r._glyphName)}</td>
            <td>${escapeHtml(r.group_label || '-')} ${r.group_rank ? '(#' + r.group_rank + ')' : ''}</td>
            <td>${r.wins}W - ${r.losses}L</td>
            <td>${r.total_score}</td>
            <td class="medal-${(r.medal || 'none').toLowerCase()}">${escapeHtml(r.medal || 'NONE')}</td>
            <td>${escapeHtml(r.outcome || '-')}</td>
        </tr>
    `).join('') || '<tr><td colspan="7" style="color:var(--muted);">No series log entries found for this selection.</td></tr>';
}

function escapeHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, m => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[m]));
}

document.addEventListener('DOMContentLoaded', initSelectors);
</script>
</body>
</html>
<?php
declare(strict_types=1);

session_start();
include_once __DIR__ . '/../../priv/db_conf_laniakea.php';

function matrixGlyphKey(string $name): string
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

function buildBlockMatrixPayload(PDO $pdo, string $seasonBlock, ?int $seasonYear = null): array
{
    // 1. Available season blocks for the selector
    $blocksStmt = $pdo->query("
        SELECT DISTINCT season_block, season_year, weight_class
        FROM `hshwr_schedule`
        WHERE season_block IS NOT NULL AND TRIM(season_block) <> ''
        ORDER BY season_year DESC, season_block DESC
    ");
    $availableBlocks = $blocksStmt->fetchAll(PDO::FETCH_ASSOC);

    if ($seasonBlock === '' && !empty($availableBlocks)) {
        $seasonBlock = (string)$availableBlocks[0]['season_block'];
        $seasonYear  = (int)$availableBlocks[0]['season_year'];
    }

    // 2. Schedule slots in this season_block
    $sql = "
        SELECT
            hs.id AS schedule_id,
            hs.season_year,
            hs.entry_kind,
            hs.series_code,
            hs.season_block,
            hs.weight_class,
            hs.start_date,
            hs.end_date,
            s.id AS hshwr_series_id,
            s.status AS series_status
        FROM `hshwr_schedule` hs
        LEFT JOIN `hshwr_series` s ON s.schedule_id = hs.id
        WHERE hs.season_block = :block
    ";
    $params = [':block' => $seasonBlock];
    if ($seasonYear !== null && $seasonYear > 0) {
        $sql .= " AND hs.season_year = :year";
        $params[':year'] = $seasonYear;
    }
    $sql .= " ORDER BY hs.start_date ASC, hs.id ASC";

    $slotStmt = $pdo->prepare($sql);
    $slotStmt->execute($params);
    $slots = $slotStmt->fetchAll(PDO::FETCH_ASSOC);

    $slotIds = [];
    $seriesIds = [];
    $columns = [];
    $playoffCounter = 0;

    foreach ($slots as $slot) {
        $sid = (int)$slot['schedule_id'];
        $hid = !empty($slot['hshwr_series_id']) ? (int)$slot['hshwr_series_id'] : 0;
        $kind = strtoupper(trim((string)($slot['entry_kind'] ?? 'SERIES')));
        $code = trim((string)($slot['series_code'] ?? ''));

        $slotIds[] = $sid;
        if ($hid > 0) {
            $seriesIds[] = $hid;
        }

        if ($kind === 'PLAYOFF') {
            $playoffCounter++;
            $label = count(array_filter($slots, fn($r) => strtoupper((string)$r['entry_kind']) === 'PLAYOFF')) > 1
                ? sprintf('PLAYOFFS %02d', $playoffCounter)
                : 'PLAYOFFS';
        } else {
            $label = preg_match('/^\d+$/', $code) ? sprintf('%02d', (int)$code) : ($code !== '' ? $code : "#{$sid}");
        }

        $columns[] = [
            'schedule_id'     => $sid,
            'hshwr_series_id' => $hid,
            'entry_kind'      => $kind,
            'series_code'     => $code,
            'label'           => $label,
            'weight_class'    => (string)($slot['weight_class'] ?? ''),
            'start_date'      => (string)($slot['start_date'] ?? ''),
            'status'          => (string)($slot['series_status'] ?? ''),
        ];
    }

    if (empty($slotIds)) {
        return [
            'season_block'     => $seasonBlock,
            'available_blocks' => $availableBlocks,
            'columns'          => [],
            'rows'             => [],
        ];
    }

    // 3. Load participants for all slots in the block
    $inSlots = implode(',', array_fill(0, count($slotIds), '?'));
    $partSql = "
        SELECT
            hsp.schedule_id,
            hsp.hshwr_series_id,
            hsp.tournament_id,
            hsp.glyph_name,
            hsp.glyph_key,
            hsp.group_label,
            hsp.phase_id,
            hsp.status
        FROM `hshwr_series_participants` hsp
        WHERE COALESCE(hsp.status, 'active') <> 'inactive'
          AND hsp.schedule_id IN ({$inSlots})
    ";
    $partStmt = $pdo->prepare($partSql);
    $partStmt->execute($slotIds);
    $partRows = $partStmt->fetchAll(PDO::FETCH_ASSOC);

    // Map hshwr_series_id -> schedule_id as fallback
    $seriesToSlot = [];
    foreach ($columns as $col) {
        if ($col['hshwr_series_id'] > 0) {
            $seriesToSlot[$col['hshwr_series_id']] = $col['schedule_id'];
        }
    }

    // 4. Load match totals per tournament
    $tournamentIds = [];
    foreach ($partRows as $p) {
        $tid = (int)($p['tournament_id'] ?? 0);
        if ($tid > 0) {
            $tournamentIds[$tid] = true;
        }
    }

    $matchesByTournament = [];
    if (!empty($tournamentIds)) {
        $tIds = array_keys($tournamentIds);
        $inTids = implode(',', array_fill(0, count($tIds), '?'));
        $mStmt = $pdo->prepare("
            SELECT
                m.id AS match_id,
                m.tournament_id,
                m.match_designation,
                m.p1_glyph_name,
                m.p2_glyph_name,
                COALESCE(SUM(mr.p1_final_score), 0) AS p1_pts,
                COALESCE(SUM(mr.p2_final_score), 0) AS p2_pts
            FROM `matches` m
            LEFT JOIN `match_rounds` mr ON mr.match_id = m.id
            WHERE m.tournament_id IN ({$inTids})
            GROUP BY m.id, m.tournament_id, m.match_designation, m.p1_glyph_name, m.p2_glyph_name
            ORDER BY m.id ASC
        ");
        $mStmt->execute($tIds);
        foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $matchesByTournament[(int)$m['tournament_id']][] = $m;
        }
    }

    // 5. Load GLYPHREG metadata & career stats
    $glyphReg = [];
    $regStmt = $pdo->query("
        SELECT BATTLE_NAME, OWNER, ITERATIONS AS GENERATIONS, PEAK, BIN, HASH
        FROM `GLYPHREG`
    ");
    foreach ($regStmt->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $k = matrixGlyphKey((string)$g['BATTLE_NAME']);
        if ($k !== '' && !isset($glyphReg[$k])) {
            $glyphReg[$k] = $g;
        }
    }

    $careerMap = [];
    try {
        $cStmt = $pdo->query("
            SELECT glyph_name, series_count, gold_count, silver_count, bronze_count
            FROM `hshwr_glyph_career`
        ");
        foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $k = matrixGlyphKey((string)$c['glyph_name']);
            if ($k !== '') {
                $careerMap[$k] = $c;
            }
        }
    } catch (PDOException $e) {
        $careerMap = [];
    }

    // 6. Group participants by [schedule_id][phase_id]
    $bySlotPhase = [];
    $glyphMeta = [];

    foreach ($partRows as $p) {
        $sid = (int)($p['schedule_id'] ?? 0);
        if ($sid <= 0 && !empty($p['hshwr_series_id'])) {
            $sid = $seriesToSlot[(int)$p['hshwr_series_id']] ?? 0;
        }
        if ($sid <= 0) {
            continue;
        }

        $rawName = trim((string)($p['glyph_name'] ?? ''));
        $key = matrixGlyphKey($rawName !== '' ? $rawName : (string)($p['glyph_key'] ?? ''));
        if ($key === '') {
            continue;
        }

        $phase = (string)($p['phase_id'] ?? '1');
        $group = strtoupper(trim((string)($p['group_label'] ?? '')));
        $tid   = (int)($p['tournament_id'] ?? 0);

        $bySlotPhase[$sid][$phase][$key][] = [
            'group'         => $group,
            'tournament_id' => $tid,
            'glyph_name'    => $rawName !== '' ? $rawName : $key,
        ];

        if (!isset($glyphMeta[$key])) {
            $reg = $glyphReg[$key] ?? null;
            $car = $careerMap[$key] ?? null;
            $glyphMeta[$key] = [
                'key'          => $key,
                'name'         => $reg['BATTLE_NAME'] ?? ($rawName !== '' ? $rawName : $key),
                'owner'        => $reg['OWNER'] ?? 'SYSTEM',
                'generations'  => (int)($reg['GENERATIONS'] ?? 0),
                'peak'         => (int)($reg['PEAK'] ?? 0),
                'bin'          => (string)($reg['BIN'] ?? ''),
                'hash'         => (string)($reg['HASH'] ?? ''),
                'series_count' => (int)($car['series_count'] ?? 0),
                'gold'         => (int)($car['gold_count'] ?? 0),
                'silver'       => (int)($car['silver_count'] ?? 0),
                'bronze'       => (int)($car['bronze_count'] ?? 0),
                'block_apps'   => 0,
                'block_golds'  => 0,
            ];
        }
    }

    // 7. Compute [G:x|R:y|F:z] per (glyph, schedule_id)
    $cells = []; // [glyph_key][schedule_id] => array

    foreach ($columns as $col) {
        $sid = $col['schedule_id'];

        // Phase 1: Group standings per group_label
        $p1Entries = $bySlotPhase[$sid]['1'] ?? [];
        $groupPts = [];
        $groupWins = [];
        $glyphGroup = [];

        foreach ($p1Entries as $gKey => $entries) {
            $grp = $entries[0]['group'] ?: 'A';
            $glyphGroup[$gKey] = $grp;
            $groupPts[$grp][$gKey] = 0.0;
            $groupWins[$grp][$gKey] = 0;
        }

        foreach ($p1Entries as $gKey => $entries) {
            $grp = $glyphGroup[$gKey];
            foreach ($entries as $ent) {
                $tid = $ent['tournament_id'];
                if ($tid <= 0 || empty($matchesByTournament[$tid])) {
                    continue;
                }
                foreach ($matchesByTournament[$tid] as $m) {
                    $p1k = matrixGlyphKey((string)$m['p1_glyph_name']);
                    $p2k = matrixGlyphKey((string)$m['p2_glyph_name']);
                    $s1  = (float)$m['p1_pts'];
                    $s2  = (float)$m['p2_pts'];
                    if ($p1k === $gKey) {
                        $groupPts[$grp][$gKey] += $s1;
                        if ($s1 > $s2) $groupWins[$grp][$gKey]++;
                    } elseif ($p2k === $gKey) {
                        $groupPts[$grp][$gKey] += $s2;
                        if ($s2 > $s1) $groupWins[$grp][$gKey]++;
                    }
                }
            }
        }

        $p1Rank = [];
        foreach ($groupPts as $grp => $scores) {
            $keys = array_keys($scores);
            usort($keys, function ($a, $b) use ($scores, $groupWins, $grp) {
                if ($scores[$b] !== $scores[$a]) return $scores[$b] <=> $scores[$a];
                if ($groupWins[$grp][$b] !== $groupWins[$grp][$a]) return $groupWins[$grp][$b] <=> $groupWins[$grp][$a];
                return $a <=> $b;
            });
            foreach ($keys as $idx => $gKey) {
                $p1Rank[$gKey] = $idx + 1;
            }
        }

        // Phase 2: Redemption KO placements per group
        $p2Entries = $bySlotPhase[$sid]['2'] ?? [];
        $p2Rank = [];
        $p2Groups = [];
        foreach ($p2Entries as $gKey => $entries) {
            $grp = $entries[0]['group'] ?: 'A';
            $p2Groups[$grp][$gKey] = $entries;
        }
        foreach ($p2Groups as $grp => $members) {
            $wins = [];
            $pts  = [];
            foreach (array_keys($members) as $gKey) {
                $wins[$gKey] = 0;
                $pts[$gKey]  = 0.0;
            }
            $tids = [];
            foreach ($members as $ent) {
                if ($ent['tournament_id'] > 0) $tids[$ent['tournament_id']] = true;
            }
            foreach (array_keys($tids) as $tid) {
                foreach ($matchesByTournament[$tid] ?? [] as $m) {
                    $p1k = matrixGlyphKey((string)$m['p1_glyph_name']);
                    $p2k = matrixGlyphKey((string)$m['p2_glyph_name']);
                    $s1  = (float)$m['p1_pts'];
                    $s2  = (float)$m['p2_pts'];
                    if (isset($pts[$p1k])) { $pts[$p1k] += $s1; if ($s1 > $s2) $wins[$p1k]++; }
                    if (isset($pts[$p2k])) { $pts[$p2k] += $s2; if ($s2 > $s1) $wins[$p2k]++; }
                }
            }
            $keys = array_keys($members);
            usort($keys, function ($a, $b) use ($wins, $pts) {
                if ($wins[$b] !== $wins[$a]) return $wins[$b] <=> $wins[$a];
                if ($pts[$b] !== $pts[$a]) return $pts[$b] <=> $pts[$a];
                return $a <=> $b;
            });
            foreach ($keys as $idx => $gKey) {
                $p2Rank[$gKey] = $idx + 1;
            }
        }

        // Phase 3: Finale medals/ranks
        $p3Entries = $bySlotPhase[$sid]['3'] ?? [];
        $p3Rank = [];
        $p3Tids = [];
        foreach ($p3Entries as $gKey => $entries) {
            $p3Rank[$gKey] = 'Q';
            foreach ($entries as $ent) {
                if ($ent['tournament_id'] > 0) $p3Tids[$ent['tournament_id']] = true;
            }
        }
        foreach (array_keys($p3Tids) as $tid) {
            foreach ($matchesByTournament[$tid] ?? [] as $m) {
                $desig = strtoupper((string)$m['match_designation']);
                $p1k = matrixGlyphKey((string)$m['p1_glyph_name']);
                $p2k = matrixGlyphKey((string)$m['p2_glyph_name']);
                $s1  = (float)$m['p1_pts'];
                $s2  = (float)$m['p2_pts'];
                if ($s1 === $s2) continue;
                $win = $s1 > $s2 ? $p1k : $p2k;
                $los = $s1 > $s2 ? $p2k : $p1k;

                if (str_contains($desig, '1/1')) {
                    $p3Rank[$win] = '1';
                    $p3Rank[$los] = '2';
                    if (isset($glyphMeta[$win])) $glyphMeta[$win]['block_golds']++;
                } elseif (str_contains($desig, '1/2') || str_contains($desig, '2/2')) {
                    $p3Rank[$los] = '3';
                }
            }
        }

        // Assemble cells for all glyphs that appeared in any phase of this slot
        $allSlotGlyphs = array_unique(array_merge(
            array_keys($p1Entries),
            array_keys($p2Entries),
            array_keys($p3Entries)
        ));

        foreach ($allSlotGlyphs as $gKey) {
            $inP1 = isset($p1Entries[$gKey]);
            $inP2 = isset($p2Entries[$gKey]);
            $inP3 = isset($p3Entries[$gKey]);

            $gVal = $inP1 ? (string)($p1Rank[$gKey] ?? '-') : '-';
            if ($inP3 && !$inP2) {
                $rVal = '-';
            } elseif ($inP2) {
                $rVal = (string)($p2Rank[$gKey] ?? '-');
            } else {
                $rVal = '-';
            }
            $fVal = $inP3 ? (string)($p3Rank[$gKey] ?? '-') : '-';

            $cells[$gKey][$sid] = [
                'participated' => true,
                'group_label'  => $glyphGroup[$gKey] ?? ($inP3 ? 'F' : ''),
                'g'            => $gVal,
                'r'            => $rVal,
                'f'            => $fVal,
                'text'         => "[G:{$gVal}|R:{$rVal}|F:{$fVal}]",
            ];
            $glyphMeta[$gKey]['block_apps']++;
        }
    }

    $rows = array_values($glyphMeta);
    usort($rows, function ($a, $b) {
        if ($b['block_golds'] !== $a['block_golds']) return $b['block_golds'] <=> $a['block_golds'];
        if ($b['block_apps'] !== $a['block_apps'])   return $b['block_apps'] <=> $a['block_apps'];
        return strcmp((string)$a['name'], (string)$b['name']);
    });

    foreach ($rows as &$row) {
        $k = $row['key'];
        $row['cells'] = [];
        foreach ($columns as $col) {
            $sid = $col['schedule_id'];
            $row['cells'][(string)$sid] = $cells[$k][$sid] ?? null;
        }
    }
    unset($row);

    return [
        'season_block'     => $seasonBlock,
        'available_blocks' => $availableBlocks,
        'columns'          => $columns,
        'rows'             => $rows,
    ];
}

if (isset($_GET['format']) && $_GET['format'] === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    $block = trim((string)($_GET['season_block'] ?? ''));
    $year  = isset($_GET['season_year']) && ctype_digit((string)$_GET['season_year']) ? (int)$_GET['season_year'] : null;
    echo json_encode(buildBlockMatrixPayload($pdo, $block, $year), JSON_UNESCAPED_UNICODE);
    exit;
}

$initialBlock = trim((string)($_GET['season_block'] ?? '2026-600'));
$initialYear  = isset($_GET['season_year']) && ctype_digit((string)$_GET['season_year']) ? (int)$_GET['season_year'] : null;
$initialData  = buildBlockMatrixPayload($pdo, $initialBlock, $initialYear);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Hashwar // Season Block Matrix</title>
    <link rel="stylesheet" href="styles.css">
    <style>
        .matrix-controls {
            display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between;
            padding: 10px 14px; margin-bottom: 14px;
            border: 1px solid rgba(255,255,255,0.14); background: rgba(0,0,0,0.35);
            font-family: monospace; font-size: 0.72rem;
        }
        .matrix-controls select, .matrix-controls input {
            background: rgba(0,0,0,0.7); color: var(--accent-green, #39ff14);
            border: 1px solid rgba(57,255,20,0.35); padding: 5px 8px; font-family: inherit;
        }
        .matrix-scroll {
            overflow: auto; max-height: 76vh;
            border: 1px solid rgba(255,255,255,0.14); background: rgba(3,5,4,0.92);
        }
        table.block-matrix { border-collapse: separate; border-spacing: 0; width: max-content; min-width: 100%; font-family: monospace; }
        table.block-matrix th, table.block-matrix td {
            border-right: 1px solid rgba(255,255,255,0.08); border-bottom: 1px solid rgba(255,255,255,0.08);
            padding: 6px 9px; font-size: 0.68rem; white-space: nowrap;
        }
        table.block-matrix thead th {
            position: sticky; top: 0; z-index: 3; background: #090e0b; color: var(--accent-green, #39ff14); text-align: center;
        }
        table.block-matrix th.sticky-col, table.block-matrix td.sticky-col {
            position: sticky; left: 0; z-index: 2; background: #070b09; min-width: 280px; text-align: left;
        }
        table.block-matrix thead th.sticky-col { z-index: 4; }
        .glyph-cell-inner { display: flex; align-items: center; gap: 8px; }
        .glyph-meta { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
        .glyph-name { font-weight: bold; color: #fff; font-size: 0.72rem; }
        .glyph-sub { color: #8a998a; font-size: 0.58rem; display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
        .medal-pill { padding: 1px 4px; border-radius: 2px; font-size: 0.56rem; font-weight: bold; }
        .m-gold { color: #ffd700; border: 1px solid rgba(255,215,0,0.45); background: rgba(255,215,0,0.12); }
        .m-silver { color: #c0c0c0; border: 1px solid rgba(192,192,192,0.45); background: rgba(192,192,192,0.12); }
        .m-bronze { color: #cd7f32; border: 1px solid rgba(205,127,50,0.45); background: rgba(205,127,50,0.12); }
        td.outcome-cell { text-align: center; font-variant-numeric: tabular-nums; color: #cfd8cf; }
        td.outcome-gold { background: rgba(255,215,0,0.12); color: #ffd700; font-weight: bold; }
        td.outcome-silver { background: rgba(192,192,192,0.10); color: #e2e8f0; }
        td.outcome-bronze { background: rgba(205,127,50,0.10); color: #f4a261; }
        td.outcome-finale { background: rgba(57,255,20,0.08); color: #39ff14; }

        /* Terminal Scrollbars (page + matrix container) */
        html,
        .matrix-scroll {
            scrollbar-width: thin;
            scrollbar-color: rgba(57, 255, 20, 0.38) #050806;
        }

        .matrix-scroll:hover {
            scrollbar-color: #39ff14 #050806;
        }

        html::-webkit-scrollbar,
        .matrix-scroll::-webkit-scrollbar {
            width: 10px;
            height: 10px;
        }

        html::-webkit-scrollbar-track,
        .matrix-scroll::-webkit-scrollbar-track {
            background: #050806;
            border-left: 1px solid rgba(255, 255, 255, 0.08);
            border-top: 1px solid rgba(255, 255, 255, 0.08);
        }

        html::-webkit-scrollbar-thumb,
        .matrix-scroll::-webkit-scrollbar-thumb {
            background: #17261a;
            border: 1px solid rgba(57, 255, 20, 0.35);
        }

        html::-webkit-scrollbar-thumb:hover,
        .matrix-scroll::-webkit-scrollbar-thumb:hover {
            background: rgba(57, 255, 20, 0.28);
            border-color: #39ff14;
            box-shadow: 0 0 8px rgba(57, 255, 20, 0.35);
        }

        html::-webkit-scrollbar-corner,
        .matrix-scroll::-webkit-scrollbar-corner {
            background: #050806;
            border-top: 1px solid rgba(255, 255, 255, 0.08);
            border-left: 1px solid rgba(255, 255, 255, 0.08);
        }

    </style>
</head>
<body>
<div class="outer-frame">
    <div class="terminal-header" id="matrix-banner">[ SEASON BLOCK MATRIX ]</div>
    <div class="matrix-controls">
        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
            <label for="block-select">BLOCK:</label>
            <select id="block-select"></select>
            <label for="owner-filter">OWNER:</label>
            <input type="text" id="owner-filter" placeholder="filter owner...">
            <label for="glyph-filter">GLYPH:</label>
            <input type="text" id="glyph-filter" placeholder="filter glyph...">
        </div>
        <div id="matrix-summary">LOADING...</div>
    </div>
    <div class="matrix-scroll">
        <table class="block-matrix" id="matrix-table">
            <thead></thead>
            <tbody></tbody>
        </table>
    </div>
</div>
<script>
const INITIAL_MATRIX = <?php echo json_encode($initialData, JSON_UNESCAPED_UNICODE); ?>;

function glyphColor(hash) {
    if (!hash) return '#39ff14';
    const c = String(hash).replace(/^#/, '');
    if (c.length >= 9) return '#' + c.slice(3, 9);
    if (c.length >= 6) return '#' + c.slice(0, 6);
    return '#39ff14';
}

function previewSvg(bin, hash) {
    const color = glyphColor(hash);
    const clean = String(bin || '').trim();
    if (!/^[01]+$/.test(clean) || clean.length < 64) {
        return `<svg width="28" height="28" viewBox="0 0 16 16"><rect x="2" y="2" width="12" height="12" fill="none" stroke="${color}" stroke-width="1"/></svg>`;
    }
    const size = Math.round(Math.sqrt(clean.length));
    let rects = '';
    for (let i = 0; i < clean.length; i++) {
        if (clean[i] === '1') {
            rects += `<rect x="${i % size}" y="${Math.floor(i / size)}" width="0.85" height="0.85" fill="${color}"/>`;
        }
    }
    return `<svg width="28" height="28" viewBox="0 0 ${size} ${size}">${rects}</svg>`;
}

function chevronsSvg(count) {
    const n = Number(count) || 0;
    if (n <= 0) return '';
    const golds = Math.floor(n / 5);
    const greens = n % 5;
    let out = '';
    for (let i = 0; i < golds; i++) out += `<svg width="6" height="9" viewBox="0 0 7 10"><polyline points="1,1 6,5 1,9" fill="none" stroke="#f4d042" stroke-width="2.2"/></svg>`;
    for (let i = 0; i < greens; i++) out += `<svg width="5" height="9" viewBox="0 0 6 10"><polyline points="1,1 5,5 1,9" fill="none" stroke="#39ff14" stroke-width="1.7"/></svg>`;
    return out;
}

function renderMatrix(data) {
    const blockSelect = document.getElementById('block-select');
    const currentVal = data.season_block || '';
    blockSelect.innerHTML = (data.available_blocks || []).map(b => {
        const val = String(b.season_block);
        const sel = val === currentVal ? 'selected' : '';
        return `<option value="${val}" ${sel}>${val} (WC ${b.weight_class || '—'})</option>`;
    }).join('');

    const ownerQ = document.getElementById('owner-filter').value.trim().toLowerCase();
    const glyphQ = document.getElementById('glyph-filter').value.trim().toLowerCase();

    const cols = data.columns || [];
    const rows = (data.rows || []).filter(r => {
        if (ownerQ && !String(r.owner || '').toLowerCase().includes(ownerQ)) return false;
        if (glyphQ && !String(r.name || '').toLowerCase().includes(glyphQ)) return false;
        return true;
    });

    document.getElementById('matrix-banner').textContent =
        `[ SEASON BLOCK MATRIX // ${currentVal || 'NONE'} // ${cols.length} SLOTS // ${rows.length} GLYPHS ]`;
    document.getElementById('matrix-summary').textContent =
        `SHOWING ${rows.length} OF ${(data.rows || []).length} GLYPHS`;

    const thead = document.querySelector('#matrix-table thead');
    thead.innerHTML = `<tr><th class="sticky-col">GLYPH / OWNER / STATS</th>${
        cols.map(c => `<th title="${c.start_date} · sched #${c.schedule_id}">${c.label}</th>`).join('')
    }</tr>`;

    const tbody = document.querySelector('#matrix-table tbody');
    tbody.innerHTML = rows.map(r => {
        const medals = [
            r.gold > 0 ? `<span class="medal-pill m-gold">★${r.gold}</span>` : '',
            r.silver > 0 ? `<span class="medal-pill m-silver">★${r.silver}</span>` : '',
            r.bronze > 0 ? `<span class="medal-pill m-bronze">★${r.bronze}</span>` : '',
        ].join('');

        const leftTd = `<td class="sticky-col"><div class="glyph-cell-inner">${previewSvg(r.bin, r.hash)}<div class="glyph-meta">
            <div class="glyph-name">${r.name}</div>
            <div class="glyph-sub"><span>${r.owner}</span><span>G:${r.generations} P:${r.peak}</span>${medals}${chevronsSvg(r.series_count)}</div>
        </div></div></td>`;

        const cellsHtml = cols.map(c => {
            const cell = r.cells?.[String(c.schedule_id)];
            if (!cell) return `<td class="outcome-cell"></td>`;
            let cls = 'outcome-cell';
            if (cell.f === '1') cls += ' outcome-gold';
            else if (cell.f === '2') cls += ' outcome-silver';
            else if (cell.f === '3') cls += ' outcome-bronze';
            else if (cell.f !== '-') cls += ' outcome-finale';
            const title = cell.group_label ? `Group ${cell.group_label}` : '';
            return `<td class="${cls}" title="${title}">${cell.text}</td>`;
        }).join('');

        return `<tr>${leftTd}${cellsHtml}</tr>`;
    }).join('');
}

async function loadBlock(block) {
    const url = new URL(window.location.href);
    url.searchParams.set('season_block', block);
    history.replaceState({}, '', url);
    const res = await fetch(`?format=json&season_block=${encodeURIComponent(block)}`);
    const data = await res.json();
    renderMatrix(data);
}

document.getElementById('block-select').addEventListener('change', e => loadBlock(e.target.value));
document.getElementById('owner-filter').addEventListener('input', () => renderMatrix(INITIAL_MATRIX));
document.getElementById('glyph-filter').addEventListener('input', () => renderMatrix(INITIAL_MATRIX));

renderMatrix(INITIAL_MATRIX);
</script>
</body>
</html>
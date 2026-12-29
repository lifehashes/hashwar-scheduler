<?php
session_start();
include_once __DIR__ . '/../../priv/db_conf_laniakea.php';

$current_operator = htmlspecialchars($_SESSION['username'] ?? 'UNKNOWN');

function wsNormKey(string $name): string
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

function renderConwayCupBadge(int $cupCount): string
{
    if ($cupCount <= 0) {
        return '';
    }
    $title = htmlspecialchars($cupCount . ' Conway Cup' . ($cupCount === 1 ? '' : 's'), ENT_QUOTES, 'UTF-8');
    $svg = '<svg width="11" height="11" viewBox="0 0 16 16" aria-hidden="true">'
        . '<path d="M4 2h8v4a4 4 0 0 1-8 0V2zm-2 1h2v2H2V3zm10 0h2v2h-2V3zM7 10h2v2.5H7V10zm-2 2.5h6V14H5v-1.5z" fill="currentColor"/>'
        . '</svg>';
    return '<span class="cup-badge" title="' . $title . '">' . $svg . ' ' . $cupCount . '</span>';
}

// ---------------------------------------------------------
// Handle Weight Class Filtering (GET param)
// ---------------------------------------------------------
$allowedWeightClasses = ['ALL', '500', '600', '700', '800'];
$selectedWeightClass = $_GET['weight_class'] ?? 'ALL';

if (!in_array($selectedWeightClass, $allowedWeightClasses, true)) {
    $selectedWeightClass = 'ALL';
}

// Holding structures
$seriesCounts    = [];
$medals          = []; // Global SERIES medals tally for Hall of Fame
$playoffCups     = []; // Conway Cup wins per glyph from hshwr_glyph_series_log.is_playoff_winner
$seriesPodiums   = []; // Per-series medals: [ schedule_id => ['gold' => X, 'silver' => Y, 'bronze' => [Z1, Z2]] ]
$seriesList      = [];
$decoratedGlyphs = [];

try {
    // ---------------------------------------------------------
    // Fetch Schedule Slots + Instantiated Series Metadata
    // ---------------------------------------------------------
    $seriesStmt = $pdo->query("
        SELECT
            hs.id           AS schedule_id,
            hs.season_year,
            hs.entry_kind,
            hs.series_code,
            hs.season_block,
            hs.weight_class,
            hs.start_date,
            hs.end_date,
            hs.glow_color,
            s.id            AS hshwr_series_id,
            s.status        AS series_status,
            s.designation   AS series_designation
        FROM `hshwr_schedule` AS hs
        LEFT JOIN `hshwr_series` AS s
            ON s.schedule_id = hs.id
        ORDER BY hs.start_date DESC, hs.id DESC
    ");
    $rawSeriesList = $seriesStmt->fetchAll(PDO::FETCH_ASSOC);

    $scheduleWeightClasses = [];
    $scheduleEntryKinds    = [];
    foreach ($rawSeriesList as $row) {
        $sid = (int)$row['schedule_id'];
        $scheduleWeightClasses[$sid] = (int)($row['weight_class'] ?? 500);
        $scheduleEntryKinds[$sid]    = strtoupper(trim((string)($row['entry_kind'] ?? 'SERIES')));
    }

    // ---------------------------------------------------------
    // Limit Future Series: Retain all past/current slots + at most 1 upcoming slot
    // ---------------------------------------------------------
    $today = date('Y-m-d H:i:s');
    $pastOrCurrent = [];
    $futureSeries  = [];

    foreach ($rawSeriesList as $s) {
        $startBoundary = (strlen((string)$s['start_date']) === 10)
            ? $s['start_date'] . ' 23:59:59'
            : $s['start_date'];

        if ($startBoundary > $today) {
            $futureSeries[] = $s;
        } else {
            $pastOrCurrent[] = $s;
        }
    }

    usort($futureSeries, function ($a, $b) {
        return strtotime($a['start_date']) <=> strtotime($b['start_date']);
    });

    $nextFutureSeries = array_slice($futureSeries, 0, 1);
    $seriesList = array_merge($nextFutureSeries, $pastOrCurrent);

    // ---------------------------------------------------------
    // 1. Fetch Participation Counts per Glyph (SERIES slots only)
    // ---------------------------------------------------------
    $participationsSql = "
        SELECT
            UPPER(TRIM(COALESCE(NULLIF(hsp.glyph_key, ''), hsp.glyph_name))) AS glyph_key_norm,
            COUNT(DISTINCT COALESCE(
                NULLIF(CAST(hsp.hshwr_series_id AS CHAR), '0'),
                CONCAT('sched:', hsp.schedule_id)
            )) AS series_count
        FROM `hshwr_series_participants` hsp
        LEFT JOIN `hshwr_schedule` hs
            ON hs.id = hsp.schedule_id
        WHERE hsp.phase_id = '1'
          AND UPPER(TRIM(COALESCE(hs.entry_kind, 'SERIES'))) <> 'PLAYOFF'
    ";
    $participationsParams = [];

    if ($selectedWeightClass !== 'ALL') {
        $participationsSql .= " AND CAST(COALESCE(hs.weight_class, 500) AS CHAR) = :weight_class";
        $participationsParams[':weight_class'] = $selectedWeightClass;
    }

    $participationsSql .= " GROUP BY glyph_key_norm";
    $participationsStmt = $pdo->prepare($participationsSql);
    $participationsStmt->execute($participationsParams);

    foreach ($participationsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['glyph_key_norm'] !== '') {
            $k = wsNormKey((string)$row['glyph_key_norm']);
            $seriesCounts[$k] = ($seriesCounts[$k] ?? 0) + (int)$row['series_count'];
        }
    }

    $initGlyphMedal = function ($name) use (&$medals) {
        $key = wsNormKey((string)$name);
        if ($key !== '' && !isset($medals[$key])) {
            $medals[$key] = ['gold' => 0, 'silver' => 0, 'bronze' => 0];
        }
    };

    // ---------------------------------------------------------
    // 1b. Fetch Conway Cup / Playoff Wins from hshwr_glyph_series_log
    // ---------------------------------------------------------
    $cupSql = "
        SELECT
            l.glyph_name,
            COUNT(*) AS cup_wins
        FROM `hshwr_glyph_series_log` l
        LEFT JOIN `hshwr_schedule` hs
            ON hs.id = l.schedule_id
        WHERE COALESCE(l.is_playoff_winner, 0) = 1
    ";
    $cupParams = [];
    if ($selectedWeightClass !== 'ALL') {
        $cupSql .= " AND CAST(COALESCE(hs.weight_class, 500) AS CHAR) = :weight_class";
        $cupParams[':weight_class'] = $selectedWeightClass;
    }
    $cupSql .= " GROUP BY l.glyph_name";
    $cupStmt = $pdo->prepare($cupSql);
    $cupStmt->execute($cupParams);
    foreach ($cupStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $k = wsNormKey((string)$row['glyph_name']);
        if ($k !== '') {
            $playoffCups[$k] = ($playoffCups[$k] ?? 0) + (int)$row['cup_wins'];
        }
    }

    // ---------------------------------------------------------
    // 2. Process Podium Winners for Each Schedule Slot
    // ---------------------------------------------------------
    $finaleBySeriesStmt = $pdo->prepare("
        SELECT tournament_id
        FROM `hshwr_series_participants`
        WHERE hshwr_series_id = :hshwr_series_id
          AND tournament_id > 0
          AND (phase_id = '3' OR LOWER(TRIM(group_label)) = 'f')
        ORDER BY id DESC
        LIMIT 1
    ");

    $finaleByScheduleStmt = $pdo->prepare("
        SELECT tournament_id
        FROM `hshwr_series_participants`
        WHERE schedule_id = :schedule_id
          AND tournament_id > 0
          AND (phase_id = '3' OR LOWER(TRIM(group_label)) = 'f')
        ORDER BY id DESC
        LIMIT 1
    ");

    $matchesStmt = $pdo->prepare("
        SELECT
            m.id AS match_id,
            m.match_designation,
            UPPER(TRIM(m.p1_glyph_name)) AS p1,
            UPPER(TRIM(m.p2_glyph_name)) AS p2,
            COALESCE(SUM(mr.p1_final_score), 0) AS total_p1,
            COALESCE(SUM(mr.p2_final_score), 0) AS total_p2
        FROM `matches` m
        LEFT JOIN `match_rounds` mr ON m.id = mr.match_id
        WHERE m.tournament_id = :tournament_id
        GROUP BY m.id, m.match_designation, m.p1_glyph_name, m.p2_glyph_name
    ");

    foreach ($seriesList as $s) {
        $schedId        = (int)$s['schedule_id'];
        $hshwrSeriesId  = !empty($s['hshwr_series_id']) ? (int)$s['hshwr_series_id'] : null;
        $seriesWeight   = $scheduleWeightClasses[$schedId] ?? 500;
        $isPlayoffSlot  = (($scheduleEntryKinds[$schedId] ?? strtoupper((string)($s['entry_kind'] ?? 'SERIES'))) === 'PLAYOFF');
        $seriesPodiums[$schedId] = ['gold' => null, 'silver' => null, 'bronze' => []];

        $tournamentId = null;
        if ($hshwrSeriesId !== null) {
            $finaleBySeriesStmt->execute([':hshwr_series_id' => $hshwrSeriesId]);
            $foundTid = $finaleBySeriesStmt->fetchColumn();
            if ($foundTid) {
                $tournamentId = (int)$foundTid;
            }
        }

        if (!$tournamentId) {
            $finaleByScheduleStmt->execute([':schedule_id' => $schedId]);
            $foundTid = $finaleByScheduleStmt->fetchColumn();
            if ($foundTid) {
                $tournamentId = (int)$foundTid;
            }
        }

        if (!$tournamentId) {
            continue;
        }

        $matchesStmt->execute([':tournament_id' => $tournamentId]);
        $fMatches = $matchesStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($fMatches as $m) {
            $p1      = $m['p1'];
            $p2      = $m['p2'];
            $p1Score = (int)$m['total_p1'];
            $p2Score = (int)$m['total_p2'];

            if ($p1Score > $p2Score) {
                $winner = $p1; $loser = $p2;
            } elseif ($p2Score > $p1Score) {
                $winner = $p2; $loser = $p1;
            } else {
                continue;
            }

            $matchDesig = strtoupper((string)$m['match_designation']);
            if (strpos($matchDesig, '1/1') !== false) {
                $seriesPodiums[$schedId]['gold']   = $winner;
                $seriesPodiums[$schedId]['silver'] = $loser;
            } elseif (strpos($matchDesig, '1/2') !== false || strpos($matchDesig, '2/2') !== false) {
                $seriesPodiums[$schedId]['bronze'][] = $loser;
            }

            // Playoffs award Conway Cups (tracked via hshwr_glyph_series_log.is_playoff_winner),
            // NOT regular-series gold/silver/bronze medals.
            if ($isPlayoffSlot) {
                continue;
            }

            if ($selectedWeightClass === 'ALL' || (string)$seriesWeight === (string)$selectedWeightClass) {
                $initGlyphMedal($winner);
                $initGlyphMedal($loser);
                $wk = wsNormKey($winner);
                $lk = wsNormKey($loser);

                if (strpos($matchDesig, '1/1') !== false) {
                    $medals[$wk]['gold']++;
                    $medals[$lk]['silver']++;
                } elseif (strpos($matchDesig, '1/2') !== false || strpos($matchDesig, '2/2') !== false) {
                    $medals[$lk]['bronze']++;
                }
            }
        }
    }

    // ---------------------------------------------------------
    // 3. Hall of Fame & Owner Rankings
    // ---------------------------------------------------------
    $glyphStmt = $pdo->query("
        SELECT
            g.BATTLE_NAME,
            g.ITERATIONS AS GENERATIONS,
            g.PEAK,
            g.MAX,
            g.OWNER,
            g.BIN,
            g.HASH
        FROM `GLYPHREG` g
    ");
    $allGlyphs = $glyphStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($allGlyphs as $glyph) {
        $normName = wsNormKey((string)$glyph['BATTLE_NAME']);

        $gold   = $medals[$normName]['gold']   ?? 0;
        $silver = $medals[$normName]['silver'] ?? 0;
        $bronze = $medals[$normName]['bronze'] ?? 0;
        $cups   = $playoffCups[$normName]      ?? 0;
        $series = $seriesCounts[$normName]     ?? 0;

        if ($gold > 0 || $silver > 0 || $bronze > 0 || $cups > 0) {
            $totalMedals = $gold + $silver + $bronze;
            $efficiency  = $series > 0 ? ($totalMedals / $series) : 0;

            $glyph['gold']       = $gold;
            $glyph['silver']     = $silver;
            $glyph['bronze']     = $bronze;
            $glyph['cups']       = $cups;
            $glyph['series']     = $series;
            $glyph['efficiency'] = $efficiency;

            $decoratedGlyphs[] = $glyph;
        }
    }

    usort($decoratedGlyphs, function ($a, $b) {
        if ($a['cups'] !== $b['cups'])             return $b['cups'] <=> $a['cups'];
        if ($a['gold'] !== $b['gold'])             return $b['gold'] <=> $a['gold'];
        if ($a['silver'] !== $b['silver'])         return $b['silver'] <=> $a['silver'];
        if ($a['bronze'] !== $b['bronze'])         return $b['bronze'] <=> $a['bronze'];
        if ($a['efficiency'] !== $b['efficiency']) return $b['efficiency'] <=> $a['efficiency'];
        if ($a['series'] !== $b['series'])         return $b['series'] <=> $a['series'];
        return $b['PEAK'] <=> $a['PEAK'];
    });

    $usersStmt = $pdo->query("SELECT username, score FROM `users`");
    $userScores = [];
    while ($row = $usersStmt->fetch(PDO::FETCH_ASSOC)) {
        $userScores[$row['username']] = (int)$row['score'];
    }

    $ownerStats = [];
    foreach ($allGlyphs as $glyph) {
        $owner    = $glyph['OWNER'] ?: 'SYSTEM';
        $normName = wsNormKey((string)$glyph['BATTLE_NAME']);

        $gold   = $medals[$normName]['gold']   ?? 0;
        $silver = $medals[$normName]['silver'] ?? 0;
        $bronze = $medals[$normName]['bronze'] ?? 0;
        $cups   = $playoffCups[$normName]      ?? 0;
        $series = $seriesCounts[$normName]     ?? 0;

        if ($selectedWeightClass !== 'ALL' && ($gold + $silver + $bronze + $cups + $series === 0)) {
            continue;
        }

        if (!isset($ownerStats[$owner])) {
            $ownerStats[$owner] = [
                'username' => $owner,
                'score'    => $userScores[$owner] ?? 0,
                'gold'     => 0,
                'silver'   => 0,
                'bronze'   => 0,
                'cups'     => 0,
                'series'   => 0,
                'glyphs'   => 0
            ];
        }

        $ownerStats[$owner]['gold']   += $gold;
        $ownerStats[$owner]['silver'] += $silver;
        $ownerStats[$owner]['bronze'] += $bronze;
        $ownerStats[$owner]['cups']   += $cups;
        $ownerStats[$owner]['series'] += $series;
        $ownerStats[$owner]['glyphs'] += 1;
    }

    usort($ownerStats, function ($a, $b) {
        if ($a['cups'] !== $b['cups'])     return $b['cups'] <=> $a['cups'];
        if ($a['gold'] !== $b['gold'])     return $b['gold'] <=> $a['gold'];
        if ($a['silver'] !== $b['silver']) return $b['silver'] <=> $a['silver'];
        if ($a['bronze'] !== $b['bronze']) return $b['bronze'] <=> $a['bronze'];
        if ($a['score'] !== $b['score'])   return $b['score'] <=> $a['score'];
        return $b['series'] <=> $a['series'];
    });
} catch (PDOException $e) {
    echo "<div style='color: #ff5555; background: #111; padding: 20px; font-family: monospace; border: 1px solid #ff5555;'>";
    echo "<h3>DATABASE ERROR ENCOUNTERED:</h3>";
    echo "<pre>" . htmlspecialchars($e->getMessage()) . "</pre>";
    echo "</div>";
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>WEEKLY SERIES // LANDING HUB</title>
    <link rel="stylesheet" href="styles.css">
    <style>
        html { scrollbar-gutter: stable; }
        .hub-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; align-items: start; }
        @media (max-width: 900px) { .hub-grid { grid-template-columns: 1fr; } }

        .series-control-surface {
            display: flex; align-items: center; justify-content: space-between;
            background: rgba(10, 15, 12, 0.7); border: 1px solid rgba(0, 255, 65, 0.25);
            border-left: 4px solid var(--accent-green); padding: 12px 16px; margin-bottom: 10px;
            border-radius: 4px; cursor: pointer; transition: all 0.2s ease-in-out; text-decoration: none; color: inherit;
        }
        .series-control-surface:hover {
            background: rgba(0, 255, 65, 0.08); border-color: var(--accent-green);
            transform: translateX(3px); box-shadow: 0 0 10px rgba(0, 255, 65, 0.2);
        }
        .series-id-badge { font-family: monospace; font-size: 1.25rem; font-weight: bold; color: var(--accent-green); letter-spacing: 1px; line-height: 1; white-space: nowrap; }
        .series-meta { display: flex; flex-direction: column; gap: 4px; }
        .weight-class-tag { font-family: monospace; font-size: 0.65rem; color: var(--frame-grey); text-transform: uppercase; letter-spacing: 1px; }
        .podium-mini-list { font-family: monospace; font-size: 0.7rem; display: flex; gap: 10px; flex-wrap: wrap; }
        .podium-item { display: inline-flex; align-items: center; gap: 3px; }
        .podium-item.gold { color: #ffd700; }
        .podium-item.silver { color: #c0c0c0; }
        .podium-item.bronze { color: #cd7f32; }

        .schedule-link-banner {
            display: flex; align-items: center; justify-content: space-between;
            background: rgba(0, 255, 65, 0.05); border: 1px solid rgba(0, 255, 65, 0.3);
            padding: 8px 12px; margin-bottom: 15px; border-radius: 4px;
            font-family: monospace; font-size: 0.75rem; color: var(--accent-green);
            text-decoration: none; transition: all 0.2s ease;
        }
        .schedule-link-banner:hover {
            background: rgba(0, 255, 65, 0.15); border-color: var(--accent-green);
            box-shadow: 0 0 10px rgba(0, 255, 65, 0.25); transform: translateX(2px);
        }

        .rank-badge { font-family: monospace; font-size: 0.85rem; font-weight: bold; color: var(--accent-green); background: rgba(0, 255, 65, 0.1); border: 1px solid rgba(0, 255, 65, 0.3); padding: 2px 6px; border-radius: 3px; margin-right: 6px; }
        .top-1 { color: #ffd700; border-color: #ffd700; background: rgba(255, 215, 0, 0.15); }
        .top-2 { color: #c0c0c0; border-color: #c0c0c0; background: rgba(192, 192, 192, 0.15); }
        .top-3 { color: #cd7f32; border-color: #cd7f32; background: rgba(205, 127, 50, 0.15); }
        .medal-badge { display: inline-flex; align-items: center; justify-content: center; font-size: 0.65rem; font-weight: bold; padding: 1px 5px; border-radius: 3px; margin-right: 4px; font-family: monospace; line-height: 1; }
        .medal-gold { color: #ffd700; background: rgba(255, 215, 0, 0.15); border: 1px solid rgba(255, 215, 0, 0.5); box-shadow: 0 0 5px rgba(255, 215, 0, 0.3); }
        .medal-silver { color: #c0c0c0; background: rgba(192, 192, 192, 0.15); border: 1px solid rgba(192, 192, 192, 0.5); box-shadow: 0 0 5px rgba(192, 192, 192, 0.2); }
        .medal-bronze { color: #cd7f32; background: rgba(205, 127, 50, 0.15); border: 1px solid rgba(205, 127, 50, 0.5); box-shadow: 0 0 5px rgba(205, 127, 50, 0.2); }
        .cup-badge { display: inline-flex; align-items: center; gap: 3px; font-size: 0.65rem; font-weight: bold; padding: 1px 6px; border-radius: 3px; margin-right: 4px; font-family: monospace; line-height: 1; color: #ffe66d; background: linear-gradient(135deg, rgba(255, 215, 0, 0.24), rgba(255, 138, 0, 0.16)); border: 1px solid rgba(255, 215, 0, 0.75); box-shadow: 0 0 8px rgba(255, 215, 0, 0.35); }
        .pip-rookie-label { font-size: 0.6rem; font-family: monospace; color: #888; border: 1px dashed #555; padding: 0 3px; border-radius: 2px; }
        .chevrons-wrapper { display: inline-flex; align-items: center; vertical-align: middle; margin-left: 4px; gap: 1px; }

        .series-control-surface.active-series {
            background: rgba(0, 255, 65, 0.08);
            border-color: var(--accent-green);
            border-left: 6px solid var(--accent-green);
            box-shadow: 0 0 12px rgba(0, 255, 65, 0.25);
            animation: activeGlowPulse 2.5s infinite ease-in-out;
        }

        @keyframes activeGlowPulse {
            0% { box-shadow: 0 0 8px rgba(0, 255, 65, 0.2); border-color: rgba(0, 255, 65, 0.6); }
            50% { box-shadow: 0 0 18px rgba(0, 255, 65, 0.45); border-color: rgba(0, 255, 65, 1); }
            100% { box-shadow: 0 0 8px rgba(0, 255, 65, 0.2); border-color: rgba(0, 255, 65, 0.6); }
        }

        .status-badge-live { font-size: 0.55rem; font-family: monospace; color: #000; background: var(--accent-green); padding: 1px 4px; border-radius: 2px; font-weight: bold; letter-spacing: 1px; box-shadow: 0 0 6px var(--accent-green); }
        .status-badge-future { font-size: 0.55rem; font-family: monospace; color: #ffaa00; border: 1px solid rgba(255, 170, 0, 0.4); background: rgba(255, 170, 0, 0.1); padding: 0px 4px; border-radius: 2px; }
        .status-badge-closed { font-size: 0.55rem; font-family: monospace; color: var(--frame-grey); border: 1px solid rgba(255, 255, 255, 0.15); padding: 0px 4px; border-radius: 2px; }
        .status-badge-playoff { font-size: 0.55rem; font-family: monospace; color: #ffd700; border: 1px solid rgba(255, 215, 0, 0.45); background: rgba(255, 215, 0, 0.12); padding: 0px 4px; border-radius: 2px; }

        .series-control-surface:not(.active-series) { opacity: 0.85; }
        .series-control-surface:not(.active-series):hover { opacity: 1; }
        .series-open-arrow { color: var(--accent-green); font-family: monospace; font-size: 0.8rem; font-weight: bold; }

        .tab-button { background: none; border: 1px solid rgba(255, 255, 255, 0.1); color: var(--frame-grey, #888); padding: 8px 16px; font-family: monospace; font-size: 0.75rem; cursor: pointer; transition: all 0.2s ease; }
        .tab-button.exit-button { color: #ff4d4d; border-color: rgba(255, 77, 77, 0.4); background: rgba(255, 0, 0, 0.05); }
        .tab-button.exit-button:hover { color: #ff1a1a; border-color: #ff4d4d; background: rgba(255, 0, 0, 0.15); box-shadow: 0 0 12px rgba(255, 77, 77, 0.3); }

        .hub-right-column { display: flex; flex-direction: column; gap: 20px; }
        .weight-class-selector-box { display: flex; align-items: center; justify-content: space-between; background: rgba(10, 15, 12, 0.7); border: 1px solid rgba(0, 255, 65, 0.25); padding: 8px 12px; border-radius: 4px; margin-bottom: 5px; }
        .weight-class-select { background: #000; color: var(--accent-green); border: 1px solid rgba(0, 255, 65, 0.4); font-family: monospace; font-size: 0.8rem; padding: 4px 8px; border-radius: 3px; cursor: pointer; outline: none; }
        .weight-class-select:focus { border-color: var(--accent-green); box-shadow: 0 0 6px rgba(0, 255, 65, 0.4); }

        .right-split-box { display: flex; flex-direction: column; background: rgba(0, 0, 0, 0.2); border: 1px solid rgba(255, 255, 255, 0.08); padding: 12px; border-radius: 4px; }
        .split-scroll-area { max-height: 380px; overflow-y: auto; padding-right: 4px; display: flex; flex-direction: column; gap: 8px; }

        .owner-matrix-card { background: var(--panel-bg); border: 1px solid rgba(255, 255, 255, 0.05); padding: 8px 10px; display: flex; justify-content: space-between; align-items: center; transition: all 0.2s ease; }
        .owner-matrix-card:hover { border-color: var(--accent-green); background: rgba(66, 244, 133, 0.05); }
        .owner-score-badge { text-align: right; font-family: monospace; line-height: 1.1; }
        .owner-score-val { font-size: 0.95rem; font-weight: bold; color: var(--accent-green); }

        ::-webkit-scrollbar { width: 8px; height: 8px; }
        ::-webkit-scrollbar-track { background: #000; border-left: 1px solid rgba(255, 255, 255, 0.1); }
        ::-webkit-scrollbar-thumb { background: #222; border: 1px solid rgba(66, 244, 133, 0.2); }
        ::-webkit-scrollbar-thumb:hover { background: var(--accent-green); }
    </style>
</head>
<body>

    <div class="outer-frame">
        <div style="font-size: 0.65rem; color: var(--accent-green); margin-bottom: 15px; letter-spacing: 1px; display: flex; justify-content: space-between; align-items: center;">
            <div style="display: flex; gap: 20px; align-items: center;">
                <span>SYS_STATUS: AUTHORIZED // ACCESS_LEVEL: OPERATOR</span>
                <span style="color: var(--frame-grey);">|</span>
                <span>OPERATOR: <?php echo $current_operator; ?></span>
            </div>
            <button class="tab-button exit-button" onclick="window.location.href='https://lifehashes.net/';">[ BACK TO MAIN_HUB ]</button>
        </div>

        <div class="hub-grid">
            <!-- LEFT HALF: DYNAMIC SERIES CONTROL SURFACES -->
            <div class="hub-left-column">
                <div class="panel-title" style="margin-bottom:8px;">WEEKLY SERIES // SELECT TOURNAMENT</div>

                <a href="https://lifehashes.net/hashwar-scheduler/yearly-overview.php" class="schedule-link-banner">
                    <span>VIEW YEARLY SERIES SCHEDULE</span>
                    <span>OPEN &gt;</span>
                </a>

                <div class="large-content-box" style="min-height: 300px;">
                    <?php if (empty($seriesList)): ?>
                        <p style="color: #eee; font-family: monospace;">No active or past weekly series found.</p>
                    <?php else: ?>
                        <?php foreach ($seriesList as $index => $s):
                            $schedId     = (int)$s['schedule_id'];
                            $seriesCode  = (string)$s['series_code'];
                            $entryKind   = strtoupper((string)($s['entry_kind'] ?? 'SERIES'));
                            $seasonBlock = $s['season_block'] ?? null;
                            $podium      = $seriesPodiums[$schedId] ?? ['gold' => null, 'silver' => null, 'bronze' => []];
                            $weightClass = $s['weight_class'] ?? 500;
                            $bronzeDisplay = !empty($podium['bronze']) ? implode(', ', $podium['bronze']) : 'TBD';

                            $startBoundary = (strlen((string)$s['start_date']) === 10) ? $s['start_date'] . ' 23:59:59' : $s['start_date'];
                            $isFuture  = $startBoundary > date('Y-m-d H:i:s');
                            $isCurrent = (!$isFuture && $index === 0) || (!$isFuture && isset($seriesList[0]['start_date']) && $seriesList[0]['start_date'] > date('Y-m-d H:i:s') && $index === 1);

                            $badgeText = preg_match('/^\d+$/', $seriesCode)
                                ? sprintf('%02d', (int)$seriesCode)
                                : $seriesCode;

                            $cardClass = $isCurrent ? 'series-control-surface active-series' : 'series-control-surface';
                            $glowColor = htmlspecialchars($s['glow_color'] ?? '#42f485', ENT_QUOTES, 'UTF-8');
                        ?>
                            <a href="weekly-overview.php?schedule_id=<?php echo urlencode((string)$schedId); ?>"
                               class="<?php echo $cardClass; ?>"
                               style="border-left-color: <?php echo $glowColor; ?>;">
                                <div style="display: flex; align-items: center; gap: 15px;">
                                    <div class="series-id-badge">[ <?php echo htmlspecialchars($badgeText); ?> ]</div>

                                    <div class="series-meta">
                                        <div class="weight-class-tag" style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                            <span>WEIGHT CLASS: <?php echo htmlspecialchars((string)$weightClass); ?></span>
                                            <span><?php echo htmlspecialchars((string)$s['season_year']); ?></span>
                                            <?php if ($entryKind === 'PLAYOFF'): ?>
                                                <span class="status-badge-playoff">PLAYOFF</span>
                                            <?php endif; ?>
                                            <?php if ($seasonBlock): ?>
                                                <span class="status-badge-closed"><?php echo htmlspecialchars($seasonBlock); ?></span>
                                            <?php endif; ?>
                                            <?php if ($isFuture): ?>
                                                <span class="status-badge-future">UPCOMING</span>
                                            <?php elseif ($isCurrent): ?>
                                                <span class="status-badge-live">ONGOING</span>
                                            <?php else: ?>
                                                <span class="status-badge-closed">ARCHIVE</span>
                                            <?php endif; ?>
                                        </div>

                                        <div class="podium-mini-list">
                                            <span class="podium-item gold" title="Gold Winner">
                                                ★ <?php echo htmlspecialchars($podium['gold'] ?? 'TBD'); ?>
                                            </span>
                                            <span class="podium-item silver" title="Silver Winner">
                                                ★ <?php echo htmlspecialchars($podium['silver'] ?? 'TBD'); ?>
                                            </span>
                                            <span class="podium-item bronze" title="Bronze Winners">
                                                ★ <?php echo htmlspecialchars($bronzeDisplay); ?>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                                <div class="series-open-arrow">
                                    <?php echo $isCurrent ? 'ENTER &gt;' : 'OPEN &gt;'; ?>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- RIGHT HALF: VERTICAL SPLIT (GLYPH HOF TOP // OWNER LEADERBOARD BOTTOM) -->
            <div class="hub-right-column">
                <div class="weight-class-selector-box">
                    <span style="font-family: monospace; font-size: 0.75rem; color: var(--accent-green); font-weight: bold; letter-spacing: 1px;">
                        FILTER WEIGHT CLASS:
                    </span>
                    <form method="GET" action="" style="margin:0;">
                        <select name="weight_class" class="weight-class-select" onchange="this.form.submit()">
                            <option value="ALL" <?php echo $selectedWeightClass === 'ALL' ? 'selected' : ''; ?>>ALL CLASSES</option>
                            <option value="500" <?php echo $selectedWeightClass === '500' ? 'selected' : ''; ?>>500</option>
                            <option value="600" <?php echo $selectedWeightClass === '600' ? 'selected' : ''; ?>>600</option>
                            <option value="700" <?php echo $selectedWeightClass === '700' ? 'selected' : ''; ?>>700</option>
                            <option value="800" <?php echo $selectedWeightClass === '800' ? 'selected' : ''; ?>>800</option>
                        </select>
                    </form>
                </div>

                <!-- TOP SECTION: INDIVIDUAL GLYPH HALL OF FAME -->
                <div class="right-split-box">
                    <div class="panel-title" style="margin-bottom:10px;">HALL_OF_FAME // GLYPH STANDINGS (<?php echo count($decoratedGlyphs); ?>)</div>

                    <div class="split-scroll-area">
                        <?php if (empty($decoratedGlyphs)): ?>
                            <p style="color: #eee; font-family: monospace;">No decorated Glyphs found for this weight class.</p>
                        <?php else: ?>
                            <?php foreach ($decoratedGlyphs as $index => $glyph):
                                $rank = $index + 1;
                                $rankClass = $rank === 1 ? 'top-1' : ($rank === 2 ? 'top-2' : ($rank === 3 ? 'top-3' : ''));
                                $pCount = $glyph['series'];
                            ?>
                                <div class="glyph-matrix-card"
                                    data-gens="<?php echo $glyph['GENERATIONS']; ?>"
                                    data-peak="<?php echo $glyph['PEAK']; ?>"
                                    data-originHash="<?php echo htmlspecialchars($glyph['HASH']); ?>"
                                    data-pattern="<?php echo htmlspecialchars($glyph['BIN']); ?>">

                                    <div style="display: flex; gap: 10px; align-items: center;">
                                        <div style="flex: 1;">
                                            <div class="glyph-identity" style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                                <span class="rank-badge <?php echo $rankClass; ?>">#<?php echo sprintf('%02d', $rank); ?></span>
                                                <h3 style="margin: 0; display: inline-block;"><?php echo htmlspecialchars($glyph['BATTLE_NAME']); ?></h3>

                                                <div class="glyph-badges" style="display: inline-flex; align-items: center; gap: 4px;">
                                                    <?php echo renderConwayCupBadge((int)$glyph['cups']); ?>
                                                    <?php if ($glyph['gold'] > 0): ?><span class="medal-badge medal-gold" title="<?php echo $glyph['gold']; ?> Gold">★ <?php echo $glyph['gold']; ?></span><?php endif; ?>
                                                    <?php if ($glyph['silver'] > 0): ?><span class="medal-badge medal-silver" title="<?php echo $glyph['silver']; ?> Silver">★ <?php echo $glyph['silver']; ?></span><?php endif; ?>
                                                    <?php if ($glyph['bronze'] > 0): ?><span class="medal-badge medal-bronze" title="<?php echo $glyph['bronze']; ?> Bronze">★ <?php echo $glyph['bronze']; ?></span><?php endif; ?>

                                                    <div class="chevrons-wrapper">
                                                        <?php
                                                        if ($pCount > 0) {
                                                            $golds = floor($pCount / 5);
                                                            $greens = $pCount % 5;
                                                            for ($i = 0; $i < $golds; $i++) {
                                                                echo '<svg width="7" height="10" viewBox="0 0 7 10" style="filter: drop-shadow(0 0 3px #f4d042); margin-right: 1px;"><polyline points="1,1 6,5 1,9" fill="none" stroke="#f4d042" stroke-width="2.2" stroke-linecap="round"/></svg>';
                                                            }
                                                            for ($i = 0; $i < $greens; $i++) {
                                                                echo '<svg width="6" height="10" viewBox="0 0 6 10" style="filter: drop-shadow(0 0 2px var(--accent-green));"><polyline points="1,1 5,5 1,9" fill="none" stroke="var(--accent-green)" stroke-width="1.6" stroke-linecap="round"/></svg>';
                                                            }
                                                        } else {
                                                            echo '<span class="pip-rookie-label">NEW</span>';
                                                        }
                                                        ?>
                                                    </div>
                                                </div>
                                            </div>

                                            <div class="glyph-info-compact" style="margin-top: 4px;">
                                                Owner: <?php echo htmlspecialchars($glyph['OWNER'] ?: 'SYSTEM'); ?> | EFF: <?php echo number_format($glyph['efficiency'] * 100, 1); ?>%
                                            </div>
                                        </div>

                                        <div class="glyph-preview" data-pattern="<?php echo htmlspecialchars($glyph['BIN']); ?>"></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- BOTTOM SECTION: OPERATOR / OWNER AGGREGATE LEADERBOARD -->
                <div class="right-split-box">
                    <div class="panel-title" style="margin-bottom:10px;">OPERATOR_RANKINGS // OWNER AGGREGATE</div>

                    <div class="split-scroll-area">
                        <?php if (empty($ownerStats)): ?>
                            <p style="color: #eee; font-family: monospace;">No active owners found for this weight class.</p>
                        <?php else: ?>
                            <?php foreach ($ownerStats as $oIndex => $owner):
                                $oRank = $oIndex + 1;
                                $oRankClass = $oRank === 1 ? 'top-1' : ($oRank === 2 ? 'top-2' : ($oRank === 3 ? 'top-3' : ''));
                                $oSeries = $owner['series'];
                            ?>
                                <div class="owner-matrix-card">
                                    <div>
                                        <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                            <span class="rank-badge <?php echo $oRankClass; ?>">#<?php echo sprintf('%02d', $oRank); ?></span>
                                            <strong style="color: #fff; font-family: monospace; font-size: 0.85rem; text-transform: uppercase;">
                                                <?php echo htmlspecialchars($owner['username']); ?>
                                            </strong>

                                            <div class="glyph-badges" style="display: inline-flex; align-items: center; gap: 4px;">
                                                <?php echo renderConwayCupBadge((int)$owner['cups']); ?>
                                                <?php if ($owner['gold'] > 0): ?><span class="medal-badge medal-gold">★ <?php echo $owner['gold']; ?></span><?php endif; ?>
                                                <?php if ($owner['silver'] > 0): ?><span class="medal-badge medal-silver">★ <?php echo $owner['silver']; ?></span><?php endif; ?>
                                                <?php if ($owner['bronze'] > 0): ?><span class="medal-badge medal-bronze">★ <?php echo $owner['bronze']; ?></span><?php endif; ?>

                                                <div class="chevrons-wrapper">
                                                    <?php
                                                    if ($oSeries > 0) {
                                                        $oGolds = floor($oSeries / 5);
                                                        $oGreens = $oSeries % 5;
                                                        for ($i = 0; $i < $oGolds; $i++) {
                                                            echo '<svg width="7" height="10" viewBox="0 0 7 10" style="filter: drop-shadow(0 0 3px #f4d042); margin-right: 1px;"><polyline points="1,1 6,5 1,9" fill="none" stroke="#f4d042" stroke-width="2.2" stroke-linecap="round"/></svg>';
                                                        }
                                                        for ($i = 0; $i < $oGreens; $i++) {
                                                            echo '<svg width="6" height="10" viewBox="0 0 6 10" style="filter: drop-shadow(0 0 2px var(--accent-green));"><polyline points="1,1 5,5 1,9" fill="none" stroke="var(--accent-green)" stroke-width="1.6" stroke-linecap="round"/></svg>';
                                                        }
                                                    } else {
                                                        echo '<span class="pip-rookie-label">NEW</span>';
                                                    }
                                                    ?>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="glyph-info-compact" style="margin-top: 4px;">
                                            GLYPHS: <?php echo $owner['glyphs']; ?> | TOTAL SERIES PARTICIPATIONS: <?php echo $owner['series']; ?>
                                        </div>
                                    </div>

                                    <div class="owner-score-badge">
                                        <div style="font-size: 0.55rem; color: #888;">SCORE</div>
                                        <div class="owner-score-val"><?php echo number_format($owner['score']); ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <div style="border-top: 1px solid rgba(255,255,255,0.05); padding-top: 6px; font-size: 0.55rem; color: var(--frame-grey); text-align: center;">
                    RANKING HIERARCHY: CUPS &gt; GOLD &gt; SILVER &gt; BRONZE &gt; USER SCORE &gt; PARTICIPATIONS
                </div>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener("DOMContentLoaded", function() {
            renderGlyphPreviews();
        });

        function selectSeries(scheduleId) {
            window.location.href = `weekly-overview.php?schedule_id=${encodeURIComponent(scheduleId)}`;
        }

        function renderGlyphPreviews() {
            document.querySelectorAll('.glyph-preview').forEach(container => {
                const card = container.closest('.glyph-matrix-card');
                const hash = card.getAttribute('data-originHash');

                const hexColor = (hash && hash.length >= 9) ? '#' + hash.substring(3, 9) : 'var(--accent-green)';
                const pattern = container.getAttribute('data-pattern');
                const size = 16;
                let svg = `<svg width="40" height="40" viewBox="0 0 ${size} ${size}">`;

                for (let i = 0; i < pattern.length; i++) {
                    if (pattern[i] === '1') {
                        const x = i % size;
                        const y = Math.floor(i / size);
                        svg += `<rect x="${x}" y="${y}" width="0.8" height="0.8" fill="${hexColor}" />`;
                    }
                }
                svg += `</svg>`;
                container.innerHTML = svg;
            });
        }
    </script>
</body>
</html>
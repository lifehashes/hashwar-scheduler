<?php
    // Enable error reporting to surface issue details directly if further warnings occur
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
    error_reporting(E_ALL);

    include_once __DIR__ . '/../../priv/db_conf_laniakea.php';

    /**
     * Match rebuild_glyph_stats.php collation-safe glyph keys so log lookups
     * align with career/series_log entries.
     */
    function overviewGlyphKey(string $name): string
    {
        $upper = trim($name);
        if ($upper === '') {
            return '';
        }
        $upper = function_exists('mb_strtoupper') ? mb_strtoupper($upper, 'UTF-8') : strtoupper($upper);
        $upper = preg_replace('/\s+/u', ' ', $upper) ?? $upper;
        if (class_exists('Normalizer')) {
            $decomposed = Normalizer::normalize($upper, Normalizer::FORM_D);
            if ($decomposed !== false) {
                $upper = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $upper;
            }
        }
        $translit = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $upper);
        if (is_string($translit) && $translit !== '') {
            $upper = $translit;
        }
        return preg_replace('/\s+/', ' ', strtoupper(trim($upper))) ?? strtoupper(trim($upper));
    }

    // 1. Resolve schedule_id (primary), optional hshwr_series_id, or legacy series_id fallback
    $schedule_id = null;
    $requested_series_id = null;
    $legacy_series_param = null;

    if (isset($_GET['schedule_id']) && ctype_digit((string)$_GET['schedule_id'])) {
        $schedule_id = (int)$_GET['schedule_id'];
    } elseif (isset($_GET['hshwr_series_id']) && ctype_digit((string)$_GET['hshwr_series_id'])) {
        $requested_series_id = (int)$_GET['hshwr_series_id'];
    } elseif (isset($_GET['series_id']) && ctype_digit((string)$_GET['series_id'])) {
        $legacy_series_param = (int)$_GET['series_id'];
    }

    $scheduleMeta = null;
    try {
        if ($schedule_id !== null) {
            $metaStmt = $pdo->prepare("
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
                    s.designation AS series_designation,
                    s.status AS series_status
                FROM `hshwr_schedule` hs
                LEFT JOIN `hshwr_series` s ON s.schedule_id = hs.id
                WHERE hs.id = ?
                LIMIT 1
            ");
            $metaStmt->execute([$schedule_id]);
            $scheduleMeta = $metaStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } elseif ($requested_series_id !== null) {
            $seriesStmt = $pdo->prepare("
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
                    s.designation AS series_designation,
                    s.status AS series_status
                FROM `hshwr_series` s
                INNER JOIN `hshwr_schedule` hs ON hs.id = s.schedule_id
                WHERE s.id = ?
                LIMIT 1
            ");
            $seriesStmt->execute([$requested_series_id]);
            $scheduleMeta = $seriesStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($scheduleMeta) {
                $schedule_id = (int)$scheduleMeta['schedule_id'];
            }
        } elseif ($legacy_series_param !== null) {
            $bridgeStmt = $pdo->prepare("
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
                    s.designation AS series_designation,
                    s.status AS series_status
                FROM `hshwr_schedule` hs
                LEFT JOIN `hshwr_series` s ON s.schedule_id = hs.id
                WHERE hs.entry_kind = 'SERIES'
                  AND CAST(hs.series_code AS UNSIGNED) = ?
                ORDER BY hs.season_year DESC, hs.id DESC
                LIMIT 1
            ");
            $bridgeStmt->execute([$legacy_series_param]);
            $scheduleMeta = $bridgeStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($scheduleMeta) {
                $schedule_id = (int)$scheduleMeta['schedule_id'];
            }
        } else {
            $latestSchedStmt = $pdo->query("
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
                    s.designation AS series_designation,
                    s.status AS series_status
                FROM `hshwr_schedule` hs
                LEFT JOIN `hshwr_series` s ON s.schedule_id = hs.id
                ORDER BY hs.end_date DESC, hs.id DESC
                LIMIT 1
            ");
            $scheduleMeta = $latestSchedStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($scheduleMeta) {
                $schedule_id = (int)$scheduleMeta['schedule_id'];
            }
        }
    } catch (PDOException $e) {
        $scheduleMeta = null;
    }

    // Resolve adjacent schedules for prev/next week navigation arrows
    $prevSchedule = null;
    $nextSchedule = null;
    if ($scheduleMeta && !empty($scheduleMeta['schedule_id']) && !empty($scheduleMeta['end_date'])) {
        try {
            $prevStmt = $pdo->prepare("
                SELECT id, series_code, season_year, entry_kind
                FROM `hshwr_schedule`
                WHERE end_date < :end_date
                   OR (end_date = :end_date_eq AND id < :id)
                ORDER BY end_date DESC, id DESC
                LIMIT 1
            ");
            $prevStmt->execute([
                ':end_date'    => $scheduleMeta['end_date'],
                ':end_date_eq' => $scheduleMeta['end_date'],
                ':id'          => (int)$scheduleMeta['schedule_id'],
            ]);
            $prevSchedule = $prevStmt->fetch(PDO::FETCH_ASSOC) ?: null;

            $nextStmt = $pdo->prepare("
                SELECT id, series_code, season_year, entry_kind
                FROM `hshwr_schedule`
                WHERE end_date > :end_date
                   OR (end_date = :end_date_eq AND id > :id)
                ORDER BY end_date ASC, id ASC
                LIMIT 1
            ");
            $nextStmt->execute([
                ':end_date'    => $scheduleMeta['end_date'],
                ':end_date_eq' => $scheduleMeta['end_date'],
                ':id'          => (int)$scheduleMeta['schedule_id'],
            ]);
            $nextSchedule = $nextStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (PDOException $e) {
            $prevSchedule = null;
            $nextSchedule = null;
        }
    }

    // Canonical hshwr_series.id for both SERIES and PLAYOFF entries (no branching)
    $hshwrSeriesId = !empty($scheduleMeta['hshwr_series_id']) ? (int)$scheduleMeta['hshwr_series_id'] : null;

    // Header label & dates from hshwr_schedule
    $weekNumberLabel = $scheduleMeta['series_code'] ?? ($hshwrSeriesId ? (string)$hshwrSeriesId : '-');
    $seriesDates = ['start' => 'dd.mm.yyyy', 'end' => 'dd.mm.yyyy'];
    if ($scheduleMeta && !empty($scheduleMeta['start_date']) && !empty($scheduleMeta['end_date'])) {
        $seriesDates['start'] = date('d.m.Y', strtotime($scheduleMeta['start_date']));
        $seriesDates['end']   = date('d.m.Y', strtotime($scheduleMeta['end_date']));
    }

    /* First Draw (assigning Glyphs to groups) */
    $firstDraw = [];
    if ($hshwrSeriesId) {
        try {
            $query = $pdo->prepare("SELECT
                hsp.glyph_name,
                hsp.group_label,
                g.ITERATIONS,
                g.PEAK,
                g.BIN,
                g.HASH,
                g.OWNER
            FROM `hshwr_series_participants` hsp
            INNER JOIN `GLYPHREG` g ON UPPER(TRIM(hsp.glyph_name)) = UPPER(TRIM(g.BATTLE_NAME))
            WHERE hsp.hshwr_series_id = ? AND hsp.phase_id = '1'
            ORDER BY hsp.id");
            $query->execute([$hshwrSeriesId]);
            $firstDraw = $query->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $firstDraw = [];
        }
    }

    /* Phase 1 (Group Phase) */
    $phase1 = [];
    if ($hshwrSeriesId) {
        try {
            $query = $pdo->prepare("SELECT
                hsp.glyph_name,
                hsp.group_label,
                hsp.mode,
                hsp.tournament_id,
                SUM(
                    CASE
                        WHEN m.p1_glyph_name = hsp.glyph_name THEN mr.p1_final_score
                        WHEN m.p2_glyph_name = hsp.glyph_name THEN mr.p2_final_score
                        ELSE 0
                    END
                ) AS total_score
            FROM `hshwr_series_participants` hsp
            JOIN `matches` m ON hsp.tournament_id = m.tournament_id
                AND (hsp.glyph_name = m.p1_glyph_name OR hsp.glyph_name = m.p2_glyph_name)
            JOIN `match_rounds` mr ON m.id = mr.match_id
            WHERE hsp.hshwr_series_id = ? AND hsp.phase_id = '1'
            GROUP BY hsp.glyph_name, hsp.group_label, hsp.mode, hsp.tournament_id
            ORDER BY hsp.group_label ASC, total_score DESC");
            $query->execute([$hshwrSeriesId]);
            $phase1 = $query->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $phase1 = [];
        }
    }

    /* Common data retrieval function for phase 2 and 3 */
    function getTournamentMatches(PDO $pdo, int $hshwrSeriesId, string $phaseId): array {
        $sql = "SELECT
                    m.tournament_id,
                    m.id AS match_id,
                    hsp.group_label,
                    m.p1_glyph_name,
                    m.p2_glyph_name,
                    hsp1.mode AS p1_mode,
                    hsp2.mode AS p2_mode,
                    CASE WHEN mr.total_p1 > mr.total_p2 THEN 1 ELSE 0 END AS p1_win,
                    CASE WHEN mr.total_p2 > mr.total_p1 THEN 1 ELSE 0 END AS p2_win,
                    mr.total_p1,
                    mr.total_p2
                FROM `matches` m
                INNER JOIN (
                    SELECT DISTINCT tournament_id, group_label
                    FROM `hshwr_series_participants`
                    WHERE hshwr_series_id = :series_id1 AND phase_id = :phase_id1
                ) hsp ON m.tournament_id = hsp.tournament_id
                LEFT JOIN `hshwr_series_participants` hsp1 ON hsp1.hshwr_series_id = :series_id2
                    AND hsp1.phase_id = :phase_id2
                    AND hsp1.glyph_name = m.p1_glyph_name
                LEFT JOIN `hshwr_series_participants` hsp2 ON hsp2.hshwr_series_id = :series_id3
                    AND hsp2.phase_id = :phase_id3
                    AND hsp2.glyph_name = m.p2_glyph_name
                LEFT JOIN (
                    SELECT
                        match_id,
                        SUM(p1_final_score) AS total_p1,
                        SUM(p2_final_score) AS total_p2
                    FROM `match_rounds`
                    GROUP BY match_id
                ) mr ON m.id = mr.match_id
                ORDER BY hsp.group_label ASC, m.id ASC";

        $query = $pdo->prepare($sql);
        $query->execute([
            'series_id1' => $hshwrSeriesId,
            'phase_id1'  => $phaseId,
            'series_id2' => $hshwrSeriesId,
            'phase_id2'  => $phaseId,
            'series_id3' => $hshwrSeriesId,
            'phase_id3'  => $phaseId,
        ]);

        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /* Phase 2 (Redemption Day) */
    $phase2 = [];
    if ($hshwrSeriesId) {
        try {
            $phase2 = getTournamentMatches($pdo, $hshwrSeriesId, '2');
        } catch (PDOException $e) {
            $phase2 = [];
        }
    }

    /* Final Draw (assigning the qualifying contestants to match brackets) */
    $finalDraw = [];
    if ($hshwrSeriesId) {
        try {
            $query = $pdo->prepare("SELECT
                hsp.glyph_name,
                g.ITERATIONS,
                g.PEAK,
                g.BIN,
                g.HASH,
                g.OWNER
            FROM `hshwr_series_participants` hsp
            INNER JOIN `GLYPHREG` g ON UPPER(TRIM(hsp.glyph_name)) = UPPER(TRIM(g.BATTLE_NAME))
            WHERE hsp.hshwr_series_id = ? AND hsp.phase_id = '3'
            ORDER BY hsp.id");
            $query->execute([$hshwrSeriesId]);
            $finalDraw = $query->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $finalDraw = [];
        }
    }

    /* Phase 3 (Final Tournament) */
    $phase3 = [];
    if ($hshwrSeriesId) {
        try {
            $phase3 = getTournamentMatches($pdo, $hshwrSeriesId, '3');
        } catch (PDOException $e) {
            $phase3 = [];
        }
    }

    /* Fetch Pre-Series Participation Counts & Medals Tally from hshwr_glyph_series_log
     * Strictly before the active schedule entry (< end_date, or same end_date with < id)
     * so entering Glyphs never display badges earned during the current or future weeks. */
    $seriesCounts = [];
    $medals = [];

    try {
        if ($scheduleMeta && !empty($scheduleMeta['end_date']) && !empty($scheduleMeta['schedule_id'])) {
            $logStmt = $pdo->prepare("
                SELECT
                    l.glyph_name,
                    COALESCE(l.schedule_id, 0) AS effective_schedule_id,
                    l.series_id,
                    l.entry_kind,
                    l.medal
                FROM `hshwr_glyph_series_log` l
                LEFT JOIN `hshwr_schedule` hs
                    ON hs.id = l.schedule_id
                WHERE (
                    hs.id IS NOT NULL
                    AND (
                        hs.end_date < :cutoff_end_date
                        OR (hs.end_date = :cutoff_end_date_eq AND hs.id < :cutoff_schedule_id)
                    )
                )
                OR (
                    hs.id IS NULL
                    AND l.series_id IS NOT NULL
                    AND :fallback_series_id IS NOT NULL
                    AND l.series_id < :fallback_series_id_lt
                    AND :cutoff_season_year <= 2026
                )
            ");
            $logStmt->execute([
                ':cutoff_end_date'       => $scheduleMeta['end_date'],
                ':cutoff_end_date_eq'    => $scheduleMeta['end_date'],
                ':cutoff_schedule_id'     => (int)$scheduleMeta['schedule_id'],
                ':fallback_series_id'    => $legacy_series_param,
                ':fallback_series_id_lt' => $legacy_series_param,
                ':cutoff_season_year'    => (int)($scheduleMeta['season_year'] ?? 0),
            ]);
        } elseif ($legacy_series_param !== null && $legacy_series_param > 0) {
            $logStmt = $pdo->prepare("
                SELECT
                    glyph_name,
                    COALESCE(schedule_id, 0) AS effective_schedule_id,
                    series_id,
                    entry_kind,
                    medal
                FROM `hshwr_glyph_series_log`
                WHERE series_id IS NOT NULL
                  AND series_id < :max_series_id
            ");
            $logStmt->execute([':max_series_id' => $legacy_series_param]);
        } else {
            $logStmt = null;
        }

        if ($logStmt !== null) {
            $seenParticipationByGlyph = [];
            while ($row = $logStmt->fetch(PDO::FETCH_ASSOC)) {
                $key = overviewGlyphKey((string)$row['glyph_name']);
                if ($key === '') {
                    continue;
                }

                $effSchedId = (int)$row['effective_schedule_id'];
                $rowSeriesId = (int)($row['series_id'] ?? 0);
                $partBucket = $effSchedId > 0 ? ('S:' . $effSchedId) : ('N:' . $rowSeriesId);

                if (!isset($seenParticipationByGlyph[$key][$partBucket])) {
                    $seenParticipationByGlyph[$key][$partBucket] = true;
                    $seriesCounts[$key] = ($seriesCounts[$key] ?? 0) + 1;
                }

                if (!isset($medals[$key])) {
                    $medals[$key] = ['gold' => 0, 'silver' => 0, 'bronze' => 0];
                }

                $medal = strtoupper((string)($row['medal'] ?? 'NONE'));
                if ($medal === 'GOLD') {
                    $medals[$key]['gold']++;
                } elseif ($medal === 'SILVER') {
                    $medals[$key]['silver']++;
                } elseif ($medal === 'BRONZE') {
                    $medals[$key]['bronze']++;
                }
            }
        }
    } catch (PDOException $e) {
        $seriesCounts = [];
        $medals = [];
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HASHWAR // NETWORK CONSOLE</title>
    <link rel="stylesheet" href="styles.css">
    <style>
        #gamestatus {
            display: flex;
            justify-content: space-between;
            align-items: center;
            width: 100%;
        }
        a:link, a:visited { color: var(--accent-green); }
        a:hover { box-shadow: 0 0 20px var(--accent-green); }

        /* Week Stepper Arrows */
        .week-nav-arrows {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            margin-left: 6px;
            vertical-align: middle;
        }
        .week-arrow {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 22px;
            height: 22px;
            border: 1px solid rgba(66, 244, 133, 0.45);
            border-radius: 3px;
            text-decoration: none;
            font-size: 0.95rem;
            line-height: 1;
            transition: background 0.15s ease, box-shadow 0.15s ease;
        }
        .week-arrow:hover {
            background: rgba(66, 244, 133, 0.14);
        }
        .week-arrow.is-disabled {
            opacity: 0.25;
            pointer-events: none;
            border-color: rgba(255, 255, 255, 0.2);
            color: #888;
        }

        /* Medal Badges */
        .glyph-badges { display: inline-flex; align-items: center; gap: 4px; }
        .medal-badge { display: inline-flex; align-items: center; justify-content: center; font-size: 0.65rem; font-weight: bold; padding: 1px 5px; border-radius: 3px; font-family: monospace; line-height: 1; }
        .medal-gold { color: #ffd700; background: rgba(255, 215, 0, 0.15); border: 1px solid rgba(255, 215, 0, 0.5); box-shadow: 0 0 5px rgba(255, 215, 0, 0.3); }
        .medal-silver { color: #c0c0c0; background: rgba(192, 192, 192, 0.15); border: 1px solid rgba(192, 192, 192, 0.5); box-shadow: 0 0 5px rgba(192, 192, 192, 0.2); }
        .medal-bronze { color: #cd7f32; background: rgba(205, 127, 50, 0.15); border: 1px solid rgba(205, 127, 50, 0.5); box-shadow: 0 0 5px rgba(205, 127, 50, 0.2); }

        /* Chevrons */
        .pip-rookie-label { font-size: 0.6rem; font-family: monospace; color: #888; border: 1px dashed #555; padding: 0 3px; border-radius: 2px; }
        .chevrons-wrapper { display: inline-flex; align-items: center; vertical-align: middle; margin-left: 4px; gap: 1px; }

        /* Bracket & Finale Truncation (prevents grid blowout from long glyph names) */
        .brackets-wrapper > .bracket-column {
            min-width: 0;
        }
        .matchup-card {
            min-width: 0;
            overflow: hidden;
        }
        .matchup-slot {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            min-width: 0;
        }
        .matchup-slot .glyph-label {
            flex: 1 1 auto;
            min-width: 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .matchup-slot .score {
            flex: 0 0 auto;
            white-space: nowrap;
        }
        #weekly-champion-podium {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        /* Detailed match and round data for the group phase modal */
        .glyph-link {
            color: #007bff;
            cursor: pointer;
            text-decoration: underline;
        }
        .glyph-link:hover {
            color: #0056b3;
        }

        /* FORCE DARK CYBER THEME FOR MATCH MODAL */
        #glyphMatchModal.modal-overlay {
            position: fixed !important;
            top: 0 !important;
            left: 0 !important;
            width: 100% !important;
            height: 100% !important;
            background: rgba(0, 0, 0, 0.85) !important;
            backdrop-filter: blur(4px);
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 9999 !important;
        }

        #glyphMatchModal .modal-content {
            background: #0d1117 !important;
            background-color: #0d1117 !important;
            color: #c9d1d9 !important;
            border: 1px solid var(--accent-green, #42f485) !important;
            box-shadow: 0 0 25px rgba(66, 244, 133, 0.2) !important;
            font-family: monospace !important;
            padding: 24px !important;
            border-radius: 6px !important;
            width: 90% !important;
            max-width: 620px !important;
            max-height: 80vh !important;
            overflow-y: auto !important;
        }

        #glyphMatchModal #modalTitle {
            margin-top: 0 !important;
            margin-bottom: 18px !important;
            font-size: 1.05rem !important;
            color: var(--accent-green, #42f485) !important;
            letter-spacing: 1px !important;
            text-transform: uppercase !important;
            border-bottom: 1px dashed rgba(66, 244, 133, 0.3) !important;
            padding-bottom: 8px !important;
        }

        #glyphMatchModal .close-modal {
            position: absolute !important;
            right: 16px !important;
            top: 12px !important;
            font-size: 22px !important;
            cursor: pointer !important;
            color: #8b949e !important;
        }

        #glyphMatchModal .close-modal:hover {
            color: #ef4444 !important;
        }

        #glyphMatchModal .match-card {
            background: rgba(255, 255, 255, 0.04) !important;
            border: 1px solid rgba(255, 255, 255, 0.1) !important;
            margin-bottom: 12px !important;
            padding: 12px !important;
            border-radius: 4px !important;
            color: #e6edf3 !important;
        }

        #glyphMatchModal .match-card strong {
            color: #f4d042 !important;
        }

        #glyphMatchModal .match-card em {
            color: var(--accent-green, #42f485) !important;
            font-style: normal;
        }

        #glyphMatchModal .round-list {
            margin-top: 8px !important;
            margin-bottom: 0 !important;
            padding-left: 20px !important;
            font-size: 0.85em !important;
            color: #8b949e !important;
            line-height: 1.6 !important;
        }

        #glyphMatchModal .round-list li {
            margin-bottom: 2px !important;
        }
    </style>
</head>
<body>

    <!-- PRIMARY ENCOMPASSING OUTER FRAME -->
    <div class="outer-frame">

        <!-- HEADER READOUTS -->
        <header>
            <div class="title">
                Hashwar Series // Week <span id="weekNumber">-</span>
                <span class="week-nav-arrows" aria-label="Week navigation">
                    <?php if ($prevSchedule): ?>
                        <a class="week-arrow"
                           href="?schedule_id=<?php echo (int)$prevSchedule['id']; ?>"
                           title="Previous: <?php echo htmlspecialchars((string)$prevSchedule['season_year'] . ' // ' . (string)$prevSchedule['series_code']); ?>">&lsaquo;</a>
                    <?php else: ?>
                        <span class="week-arrow is-disabled" aria-disabled="true">&lsaquo;</span>
                    <?php endif; ?>

                    <?php if ($nextSchedule): ?>
                        <a class="week-arrow"
                           href="?schedule_id=<?php echo (int)$nextSchedule['id']; ?>"
                           title="Next: <?php echo htmlspecialchars((string)$nextSchedule['season_year'] . ' // ' . (string)$nextSchedule['series_code']); ?>">&rsaquo;</a>
                    <?php else: ?>
                        <span class="week-arrow is-disabled" aria-disabled="true">&rsaquo;</span>
                    <?php endif; ?>
                </span>
            </div>
            <div id="gamestatus">
                <span class="status-text">
                    Weekly Overview ( <span id="week-start">dd.mm.yyyy</span> - <span id="week-end">dd.mm.yyyy</span> )
                    <?php if ($scheduleMeta): ?>
                        <span style="color: #888; font-size: 0.75rem; margin-left: 8px;">
                            [<?php echo htmlspecialchars((string)$scheduleMeta['weight_class']); ?> // <?php echo htmlspecialchars((string)$scheduleMeta['season_year']); ?><?php if (!empty($scheduleMeta['season_block'])): ?> // <?php echo htmlspecialchars((string)$scheduleMeta['season_block']); ?><?php endif; ?>]
                        </span>
                    <?php endif; ?>
                </span>
                <span class="back-link">
                    <a href="weekly-series.php" target="_parent">[ BACK ]</a>
                </span>
            </div>
        </header>

        <!-- CONTROL PANEL WORKSPACE -->
        <div class="console-container">

            <!-- Hidden State Flags -->
            <input type="radio" name="console-tabs" id="tab-1" class="tab-state" checked>
            <input type="radio" name="console-tabs" id="tab-2" class="tab-state">
            <input type="radio" name="console-tabs" id="tab-3" class="tab-state">
            <input type="radio" name="console-tabs" id="tab-4" class="tab-state">
            <input type="radio" name="console-tabs" id="tab-5" class="tab-state">

            <!-- GRAPHIC RICH FILING CONTAINER LABELS -->
            <div class="tab-headers">

                <!-- CARD TAB 1 -->
                <label for="tab-1" class="tab-card">
                    <span class="tab-card-title">GROUP DRAWS</span>
                    <span class="tab-card-meta">Sunday</span>
                    <div class="tab-card-graphic">
                        <svg width="120" height="80" viewBox="0 0 120 80">
                            <rect x="10" y="10" width="22" height="18" fill="none" stroke="#666" stroke-width="1" stroke-dasharray="2,2"/>
                            <rect x="39" y="10" width="22" height="18" fill="none" stroke="#666" stroke-width="1" stroke-dasharray="2,2"/>
                            <rect x="68" y="10" width="22" height="18" fill="none" stroke="#666" stroke-width="1" stroke-dasharray="2,2"/>
                            <rect x="97" y="10" width="22" height="18" fill="none" stroke="#666" stroke-width="1" stroke-dasharray="2,2"/>
                            <rect x="10" y="45" width="22" height="18" fill="none" stroke="var(--accent-green)" stroke-width="1"/>
                            <rect x="39" y="45" width="22" height="18" fill="none" stroke="var(--accent-green)" stroke-width="1"/>
                            <rect x="68" y="45" width="22" height="18" fill="none" stroke="var(--accent-green)" stroke-width="1"/>
                            <rect x="97" y="45" width="22" height="18" fill="none" stroke="var(--accent-green)" stroke-width="1"/>
                            <path d="M 21 28 L 21 45 M 50 28 L 50 45 M 79 28 L 79 45" stroke="#444" stroke-width="1" fill="none"/>
                        </svg>
                    </div>
                </label>

                <!-- CARD TAB 2 -->
                <label for="tab-2" class="tab-card">
                    <span class="tab-card-title">GROUP PHASE</span>
                    <span class="tab-card-meta">Monday - Thursday</span>
                    <div class="tab-card-graphic">
                        <svg width="110" height="110" viewBox="0 0 110 110">
                            <polygon points="55,10 87,23 100,55 87,87 55,100 23,87 10,55 23,23" fill="none" stroke="rgba(255,255,255,0.06)" stroke-width="1"/>
                            <path d="M 55 10 L 100 55 M 55 10 L 55 100 M 55 10 L 10 55 M 87 23 L 87 87 M 87 23 L 23 87 M 100 55 L 10 55 M 23 23 L 87 87" stroke="rgba(255,255,255,0.04)" stroke-width="1"/>
                            <circle cx="55" cy="10" r="4.5" fill="#42f485"/> <circle cx="87" cy="23" r="4.5" fill="#42f485"/> <circle cx="100" cy="55" r="4.5" fill="#42f485"/> <circle cx="87" cy="87" r="4.5" fill="#f4d042"/> <circle cx="55" cy="100" r="4.5" fill="#f4d042"/> <circle cx="23" cy="87" r="4.5" fill="#f4d042"/> <circle cx="10" cy="55" r="4.5" fill="#f4d042"/> <circle cx="23" cy="23" r="4.5" fill="#ef4444"/>
                        </svg>
                    </div>
                </label>

                <!-- CARD TAB 3 -->
                <label for="tab-3" class="tab-card">
                    <span class="tab-card-title">REDEMPTION DAY & FINAL DRAW</span>
                    <span class="tab-card-meta">Friday</span>
                    <div class="tab-card-graphic">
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
                </label>

                <!-- CARD TAB 4 -->
                <label for="tab-4" class="tab-card">
                    <span class="tab-card-title">FINAL DRAWS</span>
                    <span class="tab-card-meta">Friday</span>
                    <div class="tab-card-graphic">
                        <svg width="120" height="80" viewBox="0 0 120 80">
                            <rect x="10" y="10" width="22" height="18" fill="none" stroke="#666" stroke-width="1" stroke-dasharray="2,2"/>
                            <rect x="39" y="10" width="22" height="18" fill="none" stroke="#666" stroke-width="1" stroke-dasharray="2,2"/>
                            <rect x="68" y="10" width="22" height="18" fill="none" stroke="#666" stroke-width="1" stroke-dasharray="2,2"/>
                            <rect x="97" y="10" width="22" height="18" fill="none" stroke="#666" stroke-width="1" stroke-dasharray="2,2"/>
                            <rect x="10" y="45" width="22" height="18" fill="none" stroke="var(--accent-green)" stroke-width="1"/>
                            <rect x="39" y="45" width="22" height="18" fill="none" stroke="var(--accent-green)" stroke-width="1"/>
                            <rect x="68" y="45" width="22" height="18" fill="none" stroke="var(--accent-green)" stroke-width="1"/>
                            <rect x="97" y="45" width="22" height="18" fill="none" stroke="var(--accent-green)" stroke-width="1"/>
                            <path d="M 21 28 L 21 45 M 50 28 L 50 45 M 79 28 L 79 45" stroke="#444" stroke-width="1" fill="none"/>
                        </svg>
                    </div>
                </label>

                <!-- CARD TAB 5 -->
                <label for="tab-5" class="tab-card">
                    <span class="tab-card-title">CHAMPIONSHIP</span>
                    <span class="tab-card-meta">Saturday</span>
                    <div class="tab-card-graphic">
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
                </label>

            </div>

            <!-- CENTRAL INTERACTIVE VIEWPORT PANEL -->
            <main class="content-panel">

                <!-- Tab Section 1 -->
                <div id="content-1" class="tab-content">
                    <h2>[00 // GROUP DRAWS]</h2>
                    <div class="scaffolding-blueprint">
                        [SYSTEM SYSTEMATICS READY]: 32 Conway Glyphs are randomly selected and assigned to 4 groups
                    </div>
                    <div class="groups-container">
                        <?php foreach (['A', 'B', 'C', 'D'] as $groupLetter): ?>
                            <div class="group-card" id="draw-group-<?php echo $groupLetter; ?>">
                                <h3 class="group-header">
                                    <span>GROUP <?php echo $groupLetter; ?></span>
                                    <span style="font-size: 0.65rem; color: #888;">#</span>
                                </h3>

                                <?php foreach ($firstDraw as $glyph): ?>
                                    <?php if (strtoupper($glyph['group_label']) !== $groupLetter) continue; ?>
                                    <div class="glyph-matrix-card"
                                        data-gens="<?php echo $glyph['ITERATIONS']; ?>"
                                        data-peak="<?php echo $glyph['PEAK']; ?>"
                                        data-originBin="<?php echo $glyph['BIN']; ?>"
                                        data-originHash="<?php echo $glyph['HASH']; ?>"
                                        data-name="<?php echo htmlspecialchars($glyph['glyph_name']); ?>">

                                        <div style="display: flex; gap: 10px;">
                                            <div style="flex: 1;">
                                                <?php
                                                    $glyphKey = overviewGlyphKey((string)$glyph['glyph_name']);
                                                    $gMedals  = $medals[$glyphKey] ?? ['gold' => 0, 'silver' => 0, 'bronze' => 0];
                                                    $pCount   = $seriesCounts[$glyphKey] ?? 0;
                                                ?>
                                                <div class="glyph-identity" style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                                    <h3 style="margin: 0; display: inline-block;"><?php echo htmlspecialchars($glyph['glyph_name']); ?></h3>
                                                    <div class="glyph-badges" style="display: inline-flex; align-items: center; gap: 4px;">
                                                        <?php if ($gMedals['gold'] > 0): ?><span class="medal-badge medal-gold" title="<?php echo $gMedals['gold']; ?> Gold">★ <?php echo $gMedals['gold']; ?></span><?php endif; ?>
                                                        <?php if ($gMedals['silver'] > 0): ?><span class="medal-badge medal-silver" title="<?php echo $gMedals['silver']; ?> Silver">★ <?php echo $gMedals['silver']; ?></span><?php endif; ?>
                                                        <?php if ($gMedals['bronze'] > 0): ?><span class="medal-badge medal-bronze" title="<?php echo $gMedals['bronze']; ?> Bronze">★ <?php echo $gMedals['bronze']; ?></span><?php endif; ?>
                                                        <div class="chevrons-wrapper">
                                                            <?php
                                                            if ($pCount > 0) {
                                                                $golds = (int)floor($pCount / 5);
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
                                                <div class="glyph-info-compact">
                                                    <div>Owner: <?php echo htmlspecialchars($glyph['OWNER'] ?? 'SYSTEM'); ?></div>
                                                    <div style="color: var(--accent-green);">
                                                        GENS: <?php echo $glyph['ITERATIONS'] ?? '0'; ?> | PEAK: <?php echo $glyph['PEAK'] ?? '0'; ?>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="glyph-preview" data-pattern='<?php echo $glyph['BIN'] ?? '0'; ?>'></div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Tab Section 2 -->
                <div id="content-2" class="tab-content">
                    <h2>[01 // GROUP MATCHES]</h2>
                    <div class="scaffolding-blueprint">
                        [NETWORK MATRIX READY]: Round-Robin Tournaments where every Glyph plays every other Glyph in the same group twice (56 matches total)
                    </div>
                    <div class="groups-container">
                        <?php foreach (['A', 'B', 'C', 'D'] as $groupLetter): ?>
                            <div class="group-card" id="group-<?php echo $groupLetter; ?>">
                                <h3 class="group-header">
                                    <span>GROUP <?php echo $groupLetter; ?></span>
                                    <span style="font-size: 0.65rem; color: #888;">ROUND-ROBIN</span>
                                </h3>
                                <table class="group-table">
                                    <thead>
                                        <tr>
                                            <th>#</th>
                                            <th>GLYPH NAME</th>
                                            <th style="text-align: right;">PTS</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php for ($i = 1; $i <= 3; $i++): ?>
                                            <tr class="row-advance"><td>0<?php echo $i; ?></td><td>[Awaiting Data]</td><td style="text-align: right;" class="stat-val">--</td></tr>
                                        <?php endfor; ?>
                                        <?php for ($i = 4; $i <= 7; $i++): ?>
                                            <tr class="row-redemption"><td>0<?php echo $i; ?></td><td>[Awaiting Data]</td><td style="text-align: right;" class="stat-val">--</td></tr>
                                        <?php endfor; ?>
                                        <tr class="row-pruned"><td>08</td><td>[Awaiting Data]</td><td style="text-align: right;" class="stat-val">--</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Tab Section 3 -->
                <div id="content-3" class="tab-content">
                    <h2>[02 // REDEMPTION DAY]</h2>
                    <div class="scaffolding-blueprint">
                        [BRACKET ARRAY READY]: 4 Knock-Out Tournaments between Glyphs placed #4 through #7 in each group - winner qualifies for the final tournament
                    </div>
                    <div class="groups-container">
                        <?php foreach (['A', 'B', 'C', 'D'] as $groupLetter): ?>
                            <div class="group-card redemption-card" id="redemption-<?php echo $groupLetter; ?>" style="border-color: rgba(244, 208, 66, 0.2);">
                                <h3 class="group-header" style="color: #f4d042; border-bottom-color: rgba(244, 208, 66, 0.3);">
                                    <span>REDEMPTION BRACKET <?php echo $groupLetter; ?></span>
                                </h3>
                                <div class="bracket-round-header">Semi-Finals</div>
                                <div class="matchup-card" style="margin-bottom: 10px;">
                                    <div class="matchup-slot"><span class="glyph-label">4th: [Awaiting Data]</span><span class="score">--</span></div>
                                    <div class="matchup-slot"><span class="glyph-label">7th: [Awaiting Data]</span><span class="score">--</span></div>
                                </div>
                                <div class="matchup-card" style="margin-bottom: 15px;">
                                    <div class="matchup-slot"><span class="glyph-label">5th: [Awaiting Data]</span><span class="score">--</span></div>
                                    <div class="matchup-slot"><span class="glyph-label">6th: [Awaiting Data]</span><span class="score">--</span></div>
                                </div>
                                <div class="bracket-round-header">Bracket Final (Winner Advances)</div>
                                <div class="matchup-card">
                                    <div class="matchup-slot"><span class="glyph-label">M1 Winner</span><span class="score">--</span></div>
                                    <div class="matchup-slot"><span class="glyph-label">M2 Winner</span><span class="score">--</span></div>
                                    <div class="match-meta">SLOT 1<?php echo (ord($groupLetter) - 65); ?> // FINALS PROJECTION</div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Tab Section 4 -->
                <div id="content-4" class="tab-content">
                    <h2>[03a // FINAL DRAWS]</h2>
                    <div class="scaffolding-blueprint">
                        [SYSTEM SYSTEMATICS READY]: Random draw for the 16 Glyphs that qualified for the Championship
                    </div>
                    <div class="groups-container bracket-draw-view">
                        <?php foreach (['LEFT', 'RIGHT'] as $groupLetter): ?>
                            <div class="group-card" id="bracket-<?php echo $groupLetter; ?>">
                                <h3 class="group-header">
                                    <span><?php echo $groupLetter; ?> BRACKET</span>
                                    <span style="font-size: 0.65rem; color: #888;">#</span>
                                </h3>
                                <?php foreach ($finalDraw as $index => $glyph): ?>
                                    <?php
                                    if ($groupLetter === 'LEFT' && $index >= 8) continue;
                                    if ($groupLetter === 'RIGHT' && $index < 8) continue;
                                    ?>
                                    <div class="glyph-matrix-card"
                                        data-gens="<?php echo $glyph['ITERATIONS']; ?>"
                                        data-peak="<?php echo $glyph['PEAK']; ?>"
                                        data-originBin="<?php echo $glyph['BIN']; ?>"
                                        data-originHash="<?php echo $glyph['HASH']; ?>"
                                        data-name="<?php echo htmlspecialchars($glyph['glyph_name']); ?>">
                                        <div style="display: flex; gap: 10px;">
                                            <div style="flex: 1;">
                                                <?php
                                                    $glyphKey = overviewGlyphKey((string)$glyph['glyph_name']);
                                                    $gMedals  = $medals[$glyphKey] ?? ['gold' => 0, 'silver' => 0, 'bronze' => 0];
                                                    $pCount   = $seriesCounts[$glyphKey] ?? 0;
                                                ?>
                                                <div class="glyph-identity" style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                                    <h3 style="margin: 0; display: inline-block;"><?php echo htmlspecialchars($glyph['glyph_name']); ?></h3>
                                                    <div class="glyph-badges" style="display: inline-flex; align-items: center; gap: 4px;">
                                                        <?php if ($gMedals['gold'] > 0): ?><span class="medal-badge medal-gold" title="<?php echo $gMedals['gold']; ?> Gold">★ <?php echo $gMedals['gold']; ?></span><?php endif; ?>
                                                        <?php if ($gMedals['silver'] > 0): ?><span class="medal-badge medal-silver" title="<?php echo $gMedals['silver']; ?> Silver">★ <?php echo $gMedals['silver']; ?></span><?php endif; ?>
                                                        <?php if ($gMedals['bronze'] > 0): ?><span class="medal-badge medal-bronze" title="<?php echo $gMedals['bronze']; ?> Bronze">★ <?php echo $gMedals['bronze']; ?></span><?php endif; ?>
                                                        <div class="chevrons-wrapper">
                                                            <?php
                                                            if ($pCount > 0) {
                                                                $golds = (int)floor($pCount / 5);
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
                                                <div class="glyph-info-compact">
                                                    <div>Owner: <?php echo htmlspecialchars($glyph['OWNER'] ?? 'SYSTEM'); ?></div>
                                                    <div style="color: var(--accent-green);">
                                                        GENS: <?php echo $glyph['ITERATIONS'] ?? '0'; ?> | PEAK: <?php echo $glyph['PEAK'] ?? '0'; ?>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="glyph-preview" data-pattern='<?php echo $glyph['BIN'] ?? '0'; ?>'></div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Tab Section 5 -->
                <div id="content-5" class="tab-content">
                    <h2>[03b // WEEKLY GRAND CHAMPION FINALS]</h2>
                    <div class="scaffolding-blueprint">
                        [BRACKET ARRAY READY]: The final weekly Knock-Out tournament where the 16 qualifying Glyphs compete
                    </div>
                    <div class="brackets-wrapper" style="display: grid; grid-template-columns: repeat(3, minmax(140px, 190px)) 1fr repeat(3, minmax(140px, 190px)); gap: 10px; align-items: center; width: 100%;">
                        <div class="bracket-column">
                            <div class="bracket-round-header">Round of 16 (Left)</div>
                            <?php for ($m = 1; $m <= 4; $m++): ?>
                                <div class="matchup-card" data-index="<?php echo $m-1; ?>">
                                    <div class="matchup-slot"><span class="glyph-label">[Seed / Draw Slot]</span><span class="score">--</span></div>
                                    <div class="matchup-slot"><span class="glyph-label">[Seed / Draw Slot]</span><span class="score">--</span></div>
                                    <div class="match-meta">FINALS // MATCH 0<?php echo $m; ?></div>
                                </div>
                            <?php endfor; ?>
                        </div>
                        <div class="bracket-column" style="display: flex; flex-direction: column; justify-content: space-around; height: 100%; min-height: 440px;">
                            <div class="bracket-round-header">Quarter-Finals</div>
                            <?php for ($m = 1; $m <= 2; $m++): ?>
                                <div class="matchup-card" data-index="<?php echo $m-1+8; ?>">
                                    <div class="matchup-slot"><span class="glyph-label">M<?php echo ($m * 2) - 1; ?> Winner</span><span class="score">--</span></div>
                                    <div class="matchup-slot"><span class="glyph-label">M<?php echo ($m * 2); ?> Winner</span><span class="score">--</span></div>
                                    <div class="match-meta">FINALS // MATCH 0<?php echo 8 + $m; ?></div>
                                </div>
                            <?php endfor; ?>
                        </div>
                        <div class="bracket-column" style="display: flex; flex-direction: column; justify-content: center; height: 100%; min-height: 440px;">
                            <div class="bracket-round-header">Semi-Final 1</div>
                            <div class="matchup-card" data-index="12">
                                <div class="matchup-slot"><span class="glyph-label">M09 Winner</span><span class="score">--</span></div>
                                <div class="matchup-slot"><span class="glyph-label">M10 Winner</span><span class="score">--</span></div>
                                <div class="match-meta">SEMI 1 // MATCH 13</div>
                            </div>
                        </div>
                        <div class="bracket-column" style="display: flex; flex-direction: column; justify-content: center; gap: 20px; align-items: center; border-left: 1px dashed rgba(255,255,255,0.08); border-right: 1px dashed rgba(255,255,255,0.08); padding: 0 10px; height: 100%; min-height: 460px;">
                            <div style="width: 100%; text-align: center;">
                                <div class="bracket-round-header" style="text-align: center; color: var(--accent-green); letter-spacing: 2px;">Grand Championship</div>
                                <div class="matchup-card" style="border: 1px solid var(--accent-green); box-shadow: 0 0 15px rgba(66, 244, 133, 0.15);" data-index="14">
                                    <div class="matchup-slot"><span class="glyph-label">M13 Champion</span><span class="score">--</span></div>
                                    <div class="matchup-slot"><span class="glyph-label">M14 Champion</span><span class="score">--</span></div>
                                    <div class="match-meta" style="color: var(--accent-green);">FINALS // MATCH 15</div>
                                </div>
                            </div>
                            <div style="width: 100%; text-align: center; opacity: 0.85;">
                                <div class="bracket-round-header" style="text-align: center; color: #f4d042; letter-spacing: 1px;">3rd Place Playoff</div>
                                <div class="matchup-card" style="border: 1px solid rgba(244, 208, 66, 0.4);" data-index="15">
                                    <div class="matchup-slot"><span class="glyph-label">M13 Loser</span><span class="score">--</span></div>
                                    <div class="matchup-slot"><span class="glyph-label">M14 Loser</span><span class="score">--</span></div>
                                    <div class="match-meta" style="color: #f4d042;">BRONZE // MATCH 16</div>
                                </div>
                            </div>
                            <div style="text-align: center; width: 100%;">
                                <span class="profile-label" style="font-size: 0.65rem; letter-spacing: 2px;">PROCLAIMED WEEKLY CHAMPION</span>
                                <div class="seed-display-box winner-pulse-glow" id="weekly-champion-podium" style="color: var(--accent-green); font-size: 1rem; border-color: var(--accent-green); text-transform: uppercase; font-weight: bold; padding: 12px; margin: 5px 0 0 0;">
                                    AWAITING RESOLUTION
                                </div>
                            </div>
                        </div>
                        <div class="bracket-column" style="display: flex; flex-direction: column; justify-content: center; height: 100%; min-height: 440px;">
                            <div class="bracket-round-header" style="text-align: right;">Semi-Final 2</div>
                            <div class="matchup-card" data-index="13">
                                <div class="matchup-slot"><span class="glyph-label">M11 Winner</span><span class="score">--</span></div>
                                <div class="matchup-slot"><span class="glyph-label">M12 Winner</span><span class="score">--</span></div>
                                <div class="match-meta">SEMI 2 // MATCH 14</div>
                            </div>
                        </div>
                        <div class="bracket-column" style="display: flex; flex-direction: column; justify-content: space-around; height: 100%; min-height: 440px;">
                            <div class="bracket-round-header" style="text-align: right;">Quarter-Finals</div>
                            <?php for ($m = 3; $m <= 4; $m++): ?>
                                <div class="matchup-card" data-index="<?php echo $m-1+8; ?>">
                                    <div class="matchup-slot"><span class="glyph-label">M<?php echo ($m * 2) - 1; ?> Winner</span><span class="score">--</span></div>
                                    <div class="matchup-slot"><span class="glyph-label">M<?php echo ($m * 2); ?> Winner</span><span class="score">--</span></div>
                                    <div class="match-meta">FINALS // MATCH <?php echo 8 + $m; ?></div>
                                </div>
                            <?php endfor; ?>
                        </div>
                        <div class="bracket-column">
                            <div class="bracket-round-header" style="text-align: right;">Round of 16 (Right)</div>
                            <?php for ($m = 5; $m <= 8; $m++): ?>
                                <div class="matchup-card" data-index="<?php echo $m-1; ?>">
                                    <div class="matchup-slot"><span class="glyph-label">[Seed / Draw Slot]</span><span class="score">--</span></div>
                                    <div class="matchup-slot"><span class="glyph-label">[Seed / Draw Slot]</span><span class="score">--</span></div>
                                    <div class="match-meta">FINALS // MATCH 0<?php echo $m; ?></div>
                                </div>
                            <?php endfor; ?>
                        </div>
                    </div>
                </div>

            </main>
        </div>

        <!-- LOWER TERMINAL STATUS READOUT FOOTER -->
        <footer>
            <div>LOCATION: [48.7186° N, 8.5097° E]</div>
            <div>SECURITY STATE: OVERWATCH LAYER SECURED</div>
            <div>© 2026 HASHWAR PROTOCOLS // DATA CONSOLE v4.82</div>
        </footer>

    </div>

    <!-- Match Details Modal -->
    <div id="glyphMatchModal" class="modal-overlay" style="display: none;">
        <div class="modal-content">
            <span class="close-modal" onclick="closeGlyphModal()">&times;</span>
            <h3 id="modalTitle">Match History</h3>
            <div id="modalBody"></div>
        </div>
    </div>

    <script>
        let firstDraw = null;
        let phase1 = null;
        let phase2 = null;
        let finalDraw = null;
        let phase3 = null;

        document.addEventListener('DOMContentLoaded', () => {
            const scheduleId = getURLParameter('schedule_id') || <?php echo json_encode($schedule_id); ?>;
            const seriesId = getURLParameter('hshwr_series_id') || getURLParameter('series_id') || <?php echo json_encode($hshwrSeriesId); ?>;
            const weekLabel = <?php echo json_encode($weekNumberLabel); ?>;

            firstDraw = <?php echo json_encode($firstDraw); ?>;
            phase1 = <?php echo json_encode($phase1); ?>;
            phase2 = <?php echo json_encode($phase2); ?>;
            finalDraw = <?php echo json_encode($finalDraw); ?>;
            phase3 = <?php echo json_encode($phase3); ?>;

            document.getElementById("weekNumber").innerText = weekLabel || scheduleId || seriesId || '-';

            if (firstDraw.length > 0) { renderGlyphPreviews(); }
            if (phase1.length > 0) { populatePhase(1); }
            if (phase2.length > 0) { populatePhase(2); }
            if (phase3.length > 0) { populatePhase(3); }

            const seriesDates = <?php echo json_encode($seriesDates); ?>;
            document.getElementById("week-start").innerText = seriesDates.start;
            document.getElementById("week-end").innerText = seriesDates.end;
        });

        function getURLParameter(myParameter) {
            const urlParams = new URLSearchParams(window.location.search);
            return urlParams.get(myParameter);
        }

        function escapeHtml(value) {
            return String(value ?? '')
                .replace(/&/g, '&amp;')
                .replace(/"/g, '&quot;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;');
        }

        function formatGlyphSlotLabel(name, mode) {
            const full = (name || '') + getModeBadge(mode);
            const escaped = escapeHtml(full);
            return `<span class="glyph-label" title="${escaped}">${escaped}</span>`;
        }

        function renderGlyphPreviews() {
            document.querySelectorAll('.glyph-preview').forEach(container => {
                const card = container.closest('.glyph-matrix-card');
                const hash = card ? card.getAttribute('data-originHash') : null;
                const hexColor = (hash && hash.length >= 9) ? '#' + hash.substring(3, 9) : 'var(--accent-green)';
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
                svg += `</svg>`;
                container.innerHTML = svg;
            });
        }

        function populatePhase(myPhase) {
            if (myPhase == '1') {
                document.querySelectorAll('.group-table tbody').forEach(el => el.innerHTML = '');
                document.querySelectorAll('.matchup-card .matchup-slot').forEach(el => {
                    if (!el.parentElement.querySelector('.match-meta')) {
                        el.innerHTML = '<span class="glyph-label">--</span><span class="score">--</span>';
                    }
                });

                const groups = { 'A': [], 'B': [], 'C': [], 'D': [] };
                phase1.forEach(p => groups[p.group_label]?.push(p));

                Object.keys(groups).forEach(groupLetter => {
                    const contestants = groups[groupLetter];
                    const tbody = document.querySelector(`#group-${groupLetter} .group-table tbody`);
                    const redemptionCard = document.getElementById(`redemption-${groupLetter}`);

                    contestants.forEach((p, idx) => {
                        const rank = idx + 1;

                        if (tbody) {
                            const rowClass = rank <= 3 ? 'row-advance' : (rank <= 7 ? 'row-redemption' : 'row-pruned');
                            const modeSuffix = getModeBadge(p.mode ?? p.MODE);
                            const glyphClickable = `<span class="glyph-link" data-glyph="${escapeHtml(p.glyph_name)}" data-tournament-id="${escapeHtml(p.tournament_id)}">${escapeHtml(p.glyph_name)}</span>`;

                            tbody.insertAdjacentHTML('beforeend', `
                                <tr class="${rowClass}">
                                    <td>0${rank}</td>
                                    <td>${glyphClickable}${escapeHtml(modeSuffix)}</td>
                                    <td style="text-align: right;">${escapeHtml(p.total_score)}</td>
                                </tr>
                            `);
                        }

                        if (rank >= 4 && rank <= 7 && redemptionCard) {
                            const slotMap = { 4: 0, 7: 1, 5: 2, 6: 3 };
                            const targetSlot = redemptionCard.querySelectorAll('.matchup-slot')[slotMap[rank]];
                            if (targetSlot) {
                                const label = `${rank}th: ${p.glyph_name}`;
                                targetSlot.innerHTML = `<span class="glyph-label" title="${escapeHtml(label)}">${escapeHtml(label)}</span><span class="score"></span>`;
                            }
                        }
                    });
                });
            }

            if (myPhase == '2') {
                const groups = { 'A': [], 'B': [], 'C': [], 'D': [] };
                phase2.forEach(p => groups[p.group_label]?.push(p));

                Object.keys(groups).forEach(groupLetter => {
                    const c = groupLetter.charCodeAt(0) - 65;
                    for (let i = 0; i < 3; i++) {
                        const match = groups[groupLetter] ? groups[groupLetter][i] : null;
                        if (!match) continue;

                        const g1 = formatGlyphSlotLabel(match.p1_glyph_name, match.p1_mode);
                        const g2 = formatGlyphSlotLabel(match.p2_glyph_name, match.p2_mode);
                        const p1 = match.total_p1;
                        const p2 = match.total_p2;

                        const targetSlot1 = document.querySelectorAll('#content-3 .matchup-slot')[2 * i + c * 6];
                        const targetSlot2 = document.querySelectorAll('#content-3 .matchup-slot')[2 * i + 1 + c * 6];

                        if (targetSlot1 && targetSlot2) {
                            targetSlot1.innerHTML = `${g1}<span class="score">${escapeHtml(p1 ?? '--')}</span>`;
                            targetSlot2.innerHTML = `${g2}<span class="score">${escapeHtml(p2 ?? '--')}</span>`;
                            if (p1 > p2) {
                                targetSlot1.style.borderLeft = "2px solid var(--accent-green)";
                                targetSlot2.style.borderLeft = "2px solid #f44242";
                            } else {
                                targetSlot1.style.borderLeft = "2px solid #f44242";
                                targetSlot2.style.borderLeft = "2px solid var(--accent-green)";
                            }
                        }
                    }
                });
            }

            if (myPhase == '3') {
                phase3.forEach((match, index) => {
                    const matchCard = document.querySelector(`#content-5 .matchup-card[data-index="${index}"]`);
                    if (!matchCard) return;

                    const slots = matchCard.querySelectorAll('.matchup-slot');
                    if (slots.length < 2) return;

                    const p1Label = formatGlyphSlotLabel(match.p1_glyph_name, match.p1_mode);
                    const p2Label = formatGlyphSlotLabel(match.p2_glyph_name, match.p2_mode);

                    slots[0].innerHTML = `${p1Label}<span class="score">${escapeHtml(match.total_p1 ?? '--')}</span>`;
                    if (parseInt(match.p1_win, 10) === 1) {
                        slots[0].classList.add('winner-highlight');
                    } else {
                        slots[0].classList.remove('winner-highlight');
                    }

                    slots[1].innerHTML = `${p2Label}<span class="score">${escapeHtml(match.total_p2 ?? '--')}</span>`;
                    if (parseInt(match.p2_win, 10) === 1) {
                        slots[1].style.borderLeft = "2px solid var(--accent-green)";
                        slots[0].style.borderLeft = "2px solid #f44242";
                    } else {
                        slots[0].style.borderLeft = "2px solid var(--accent-green)";
                        slots[1].style.borderLeft = "2px solid #f44242";
                    }
                });

                const grandFinal = phase3[14];
                if (grandFinal) {
                    const podium = document.getElementById('weekly-champion-podium');
                    if (podium) {
                        const winnerName = parseInt(grandFinal.p1_win, 10) === 1
                            ? grandFinal.p1_glyph_name
                            : grandFinal.p2_glyph_name;
                        const winnerMode = parseInt(grandFinal.p1_win, 10) === 1
                            ? grandFinal.p1_mode
                            : grandFinal.p2_mode;

                        const fullWinner = (winnerName || '') + getModeBadge(winnerMode);
                        podium.textContent = fullWinner;
                        podium.title = fullWinner;
                    }
                }
            }
        }

        function getModeBadge(mode) {
            if (!mode) return '';
            const m = mode.trim().toUpperCase();
            if (m === 'BALANCED' || m === 'B') return ' (B)';
            if (m === 'OFFENSIVE' || m === 'O') return ' (O)';
            if (m === 'DEFENSIVE' || m === 'D') return ' (D)';
            return '';
        }

        document.addEventListener('click', function(e) {
            const link = e.target.closest('.glyph-link');
            if (link) {
                const glyph = link.getAttribute('data-glyph');
                const tournamentId = link.getAttribute('data-tournament-id');
                openGlyphModal(glyph, tournamentId);
            }
        });

        function openGlyphModal(glyph, tournamentId) {
            const modal = document.getElementById('glyphMatchModal');
            const modalTitle = document.getElementById('modalTitle');
            const modalBody = document.getElementById('modalBody');

            modalTitle.innerText = `Matches for ${glyph} (Tournament #${tournamentId})`;
            modalBody.innerHTML = '<p>Loading match data...</p>';
            modal.style.display = 'flex';

            const params = new URLSearchParams({
                tournament_id: tournamentId,
                glyph: glyph
            });

            fetch(`php/get_glyph_matches.php?${params.toString()}`)
                .then(async response => {
                    const text = await response.text();
                    try {
                        return JSON.parse(text);
                    } catch (e) {
                        throw new Error(`Invalid JSON response: ${text}`);
                    }
                })
                .then(data => {
                    if (!data.success || !data.matches || data.matches.length === 0) {
                        modalBody.innerHTML = '<p>No matches found for this Glyph in this tournament.</p>';
                        return;
                    }

                    let html = '';
                    data.matches.forEach(m => {
                        let totalP1 = 0;
                        let totalP2 = 0;

                        const roundRows = (m.rounds || []).map(r => {
                            totalP1 += parseInt(r.p1_score, 10) || 0;
                            totalP2 += parseInt(r.p2_score, 10) || 0;
                            return `<li>Round ${escapeHtml(r.round)}: ${escapeHtml(m.p1)} (${escapeHtml(r.p1_score)}) vs ${escapeHtml(m.p2)} (${escapeHtml(r.p2_score)})</li>`;
                        }).join('');

                        const p1WithMode = escapeHtml((m.p1 || '') + getModeBadge(m.p1_mode));
                        const p2WithMode = escapeHtml((m.p2 || '') + getModeBadge(m.p2_mode));

                        html += `
                        <div class="match-card">
                            <strong>Match ${escapeHtml(m.designation || '#' + m.match_id)}</strong>: ${p1WithMode} <em>(${totalP1})</em> vs ${p2WithMode} <em>(${totalP2})</em>
                            <ul class="round-list">
                                ${roundRows || '<li>No round specifics recorded</li>'}
                            </ul>
                        </div>
                        `;
                    });
                    modalBody.innerHTML = html;
                })
                .catch(err => {
                    modalBody.innerHTML = '<p>Error loading match history.</p>';
                    console.error('Fetch error:', err);
                });
        }

        function closeGlyphModal() {
            document.getElementById('glyphMatchModal').style.display = 'none';
        }
    </script>

</body>
</html>
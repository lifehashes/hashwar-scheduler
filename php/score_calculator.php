<?php

class ScoreCalculator
{
    private $db;

    public function __construct($dbConnection)
    {
        $this->db = $dbConnection;
    }

    /**
     * Recalculates scores. Returns execution summary and logs.
     */
    public function recalculate($userId = null): array
    {
        $logs = [];

        if ($userId) {
            $result = $this->computeUserScore((int)$userId);
            $stmt = $this->db->prepare("UPDATE users SET score = ? WHERE id = ?");
            $stmt->execute([$result['score'], (int)$userId]);
            $logs[$result['username']] = $result;
        } else {
            $stmt = $this->db->query("SELECT id, username FROM users");
            $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $updateStmt = $this->db->prepare("UPDATE users SET score = ? WHERE id = ?");

            foreach ($users as $user) {
                $result = $this->computeUserScore((int)$user['id'], (string)$user['username']);
                $updateStmt->execute([$result['score'], $user['id']]);
                $logs[$user['username']] = $result;
            }
        }

        return [
            'success' => true,
            'summary' => $logs
        ];
    }

    /**
     * Calculates total score and builds a detailed log breakdown for a given user.
     */
    public function computeUserScore(int $userId, ?string $username = null): array
    {
        if (!$username) {
            $stmt = $this->db->prepare("SELECT username FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $username = $stmt->fetchColumn();

            if (!$username) {
                return ['score' => 0, 'username' => 'Unknown', 'breakdown' => []];
            }
        }

        $totalScore = 0;
        $breakdown = [];

        // --- RULE 1: Finale Participation Points ---
        $finaleStmt = $this->db->prepare("
            SELECT DISTINCT
                COALESCE(
                    NULLIF(TRIM(hs.series_code), ''),
                    CAST(hsp.hshwr_series_id AS CHAR)
                ) AS series_id,
                hs.series_code,
                hs.season_year,
                hsp.hshwr_series_id,
                hsp.schedule_id,
                hsp.tournament_id,
                g.BATTLE_NAME AS glyph_name
            FROM `hshwr_series_participants` hsp
            JOIN `GLYPHREG` g
                ON UPPER(TRIM(hsp.glyph_name)) = UPPER(TRIM(g.BATTLE_NAME))
            LEFT JOIN `hshwr_series` s
                ON s.id = hsp.hshwr_series_id
            LEFT JOIN `hshwr_schedule` hs
                ON hs.id = COALESCE(s.schedule_id, hsp.schedule_id)
            WHERE g.OWNER = ?
              AND hsp.phase_id = '3'
        ");
        $finaleStmt->execute([$username]);
        $finaleEntries = $finaleStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($finaleEntries as $entry) {
            $seriesLabel = $this->formatSeriesLabel($entry);
            $totalScore += 1;
            $breakdown[] = [
                'rule' => 'FINALE_QUALIFICATION',
                'points' => 1,
                'series_id' => $entry['series_id'],
                'hshwr_series_id' => $entry['hshwr_series_id'],
                'schedule_id' => $entry['schedule_id'],
                'glyph_name' => $entry['glyph_name'],
                'message' => "Awarded 1 point for Glyph '{$entry['glyph_name']}' qualifying for the finale in Series #{$seriesLabel}."
            ];
        }

        // --- RULE 2: Placement Medal Bonuses ---
        $medalsStmt = $this->db->prepare("
            WITH match_scores AS (
                SELECT
                    m.id AS match_id,
                    m.tournament_id,
                    m.match_designation,
                    m.p1_glyph_name,
                    m.p2_glyph_name,
                    SUM(mr.p1_final_score) AS p1_total,
                    SUM(mr.p2_final_score) AS p2_total
                FROM `matches` m
                JOIN `match_rounds` mr ON m.id = mr.match_id
                GROUP BY m.id, m.tournament_id, m.match_designation, m.p1_glyph_name, m.p2_glyph_name
            ),
            placements AS (
                -- Gold
                SELECT
                    ms.tournament_id,
                    CASE WHEN ms.p1_total > ms.p2_total THEN ms.p1_glyph_name ELSE ms.p2_glyph_name END AS glyph_name,
                    3 AS points,
                    'Gold Medal' AS medal
                FROM match_scores ms WHERE ms.match_designation LIKE '%MATCH 1/1'

                UNION ALL

                -- Silver
                SELECT
                    ms.tournament_id,
                    CASE WHEN ms.p1_total < ms.p2_total THEN ms.p1_glyph_name ELSE ms.p2_glyph_name END AS glyph_name,
                    2 AS points,
                    'Silver Medal' AS medal
                FROM match_scores ms WHERE ms.match_designation LIKE '%MATCH 1/1'

                UNION ALL

                -- Bronze
                SELECT
                    ms.tournament_id,
                    CASE WHEN ms.p1_total < ms.p2_total THEN ms.p1_glyph_name ELSE ms.p2_glyph_name END AS glyph_name,
                    1 AS points,
                    'Bronze Medal' AS medal
                FROM match_scores ms WHERE ms.match_designation LIKE '%MATCH 1/2' OR ms.match_designation LIKE '%MATCH 2/2'
            )
            SELECT DISTINCT
                g.BATTLE_NAME AS glyph_name,
                p.points,
                p.medal,
                COALESCE(
                    NULLIF(TRIM(hs.series_code), ''),
                    CAST(hsp.hshwr_series_id AS CHAR)
                ) AS series_id,
                hs.series_code,
                hs.season_year,
                hsp.hshwr_series_id,
                hsp.schedule_id,
                p.tournament_id
            FROM placements p
            JOIN `hshwr_series_participants` hsp
                ON p.tournament_id = hsp.tournament_id
               AND UPPER(TRIM(p.glyph_name)) = UPPER(TRIM(hsp.glyph_name))
            JOIN `GLYPHREG` g
                ON UPPER(TRIM(p.glyph_name)) = UPPER(TRIM(g.BATTLE_NAME))
            LEFT JOIN `hshwr_series` s
                ON s.id = hsp.hshwr_series_id
            LEFT JOIN `hshwr_schedule` hs
                ON hs.id = COALESCE(s.schedule_id, hsp.schedule_id)
            WHERE hsp.phase_id = '3'
              AND g.OWNER = ?
        ");

        $medalsStmt->execute([$username]);
        $medalEntries = $medalsStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($medalEntries as $entry) {
            $pts = (int)$entry['points'];
            $seriesLabel = $this->formatSeriesLabel($entry);
            $totalScore += $pts;
            $breakdown[] = [
                'rule' => 'MEDAL_BONUS',
                'points' => $pts,
                'series_id' => $entry['series_id'],
                'hshwr_series_id' => $entry['hshwr_series_id'],
                'schedule_id' => $entry['schedule_id'],
                'glyph_name' => $entry['glyph_name'],
                'message' => "Awarded {$pts} bonus point(s) ({$entry['medal']}) for Glyph '{$entry['glyph_name']}' in Series #{$seriesLabel}."
            ];
        }

        return [
            'username' => $username,
            'score' => $totalScore,
            'breakdown' => $breakdown
        ];
    }

    private function formatSeriesLabel(array $entry): string
    {
        $rawCode = isset($entry['series_code']) ? trim((string)$entry['series_code']) : '';
        if ($rawCode !== '') {
            return ltrim($rawCode, '0') !== '' ? ltrim($rawCode, '0') : '0';
        }

        return (string)($entry['series_id'] ?? $entry['hshwr_series_id'] ?? '');
    }
}
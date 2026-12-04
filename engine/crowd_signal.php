<?php
declare(strict_types=1);

namespace SafeCedi;

/**
 * Crowd-report signal (Phase 3).
 *
 * Looks up moderator-approved reports in `reports` for a host or sender number,
 * weights each report by the reporter's dynamic trust (derived from
 * `report_votes`, matching M2's reporter_trust() formula) and corroborating
 * votes on that report, caps any single reporter so one person cannot dominate,
 * and emits REP_CROWD (host) or SEND_REPORTED (number) only once the combined
 * trust-weighted score crosses the multi-reporter threshold.
 *
 * The pure scoring function scoreReports() is separated from SQL so tests can
 * verify every trust/cap/threshold rule offline without a database.
 */
final class CrowdSignal
{
    public const RULE_HOST = 'REP_CROWD';
    public const WEIGHT_HOST = 20;

    public const RULE_NUMBER = 'SEND_REPORTED';
    public const WEIGHT_NUMBER = 22;

    /**
     * Any single reporter contributes at most 1.50, while firing requires >= 2.00.
     * That guarantees one reporter (even at max trust 2.00) can NEVER flip a
     * verdict alone ("reported by more than one trusted reporter").
     */
    public const MAX_PER_REPORTER = 1.50;
    public const THRESHOLD = 2.00;

    private ?object $db;

    public function __construct(?object $db = null)
    {
        $this->db = $db;
    }

    /** @return array<string,mixed> */
    public function checkHost(string $host, array $snippetContext = []): array
    {
        $norm = strtolower(rtrim(trim($host), '.'));
        return $this->check('host', $norm, $snippetContext);
    }

    /** @return array<string,mixed> */
    public function checkNumber(string $number, array $snippetContext = []): array
    {
        $norm = (string) preg_replace('/[\s\-()]+/', '', trim($number));
        return $this->check('number', $norm, $snippetContext);
    }

    /**
     * Query approved reports + vote corroboration from DB, then score purely.
     *
     * @return array{
     *   type:string,
     *   value:string,
     *   approved_reports:int,
     *   distinct_reporters:int,
     *   weighted_score:float,
     *   triggered:bool,
     *   signal:?array<string,mixed>
     * }
     */
    public function check(string $type, string $value, array $snippetContext = []): array
    {
        if (!in_array($type, ['host', 'number'], true) || $value === '') {
            return self::scoreReports([], $type, $value, $snippetContext);
        }

        $rows = $this->all(
            "SELECT r.id,
                    r.user_id,
                    COALESCE(SUM(CASE WHEN v.agrees = 1 AND (r.user_id IS NULL OR v.user_id <> r.user_id) THEN 1 ELSE 0 END), 0) AS agree_votes,
                    COALESCE(SUM(CASE WHEN v.agrees = 0 AND (r.user_id IS NULL OR v.user_id <> r.user_id) THEN 1 ELSE 0 END), 0) AS disagree_votes
               FROM reports r
               LEFT JOIN report_votes v ON v.report_id = r.id
              WHERE r.report_type = ?
                AND r.reported_value = ?
                AND r.status = 'approved'
              GROUP BY r.id, r.user_id",
            [mb_substr($type, 0, 16, 'UTF-8'), mb_substr($value, 0, 255, 'UTF-8')]
        );

        if ($rows === []) {
            return self::scoreReports([], $type, $value, $snippetContext);
        }

        // Compute dynamic trust once per distinct reporter (matches M2's
        // reporter_trust() in includes/queries.php, since `users` has no column).
        $trustByUser = [];
        foreach ($rows as $row) {
            $uid = $row['user_id'] !== null ? (int) $row['user_id'] : null;
            if ($uid !== null && !array_key_exists($uid, $trustByUser)) {
                $trustByUser[$uid] = $this->fetchReporterTrust($uid);
            }
        }

        $enriched = [];
        foreach ($rows as $row) {
            $uid = $row['user_id'] !== null ? (int) $row['user_id'] : null;
            $enriched[] = [
                'user_id'        => $uid,
                'trust_score'    => $uid !== null ? $trustByUser[$uid] : 0.50,
                'agree_votes'    => (int) ($row['agree_votes'] ?? 0),
                'disagree_votes' => (int) ($row['disagree_votes'] ?? 0),
            ];
        }

        return self::scoreReports($enriched, $type, $value, $snippetContext);
    }

    /**
     * Pure scoring function: turns a list of approved report records into a
     * capped trust-weighted score and optional REP_CROWD / SEND_REPORTED signal.
     *
     * @param list<array{user_id:?int,trust_score?:?float,agree_votes?:int,disagree_votes?:int}> $reports
     * @return array{
     *   type:string,
     *   value:string,
     *   approved_reports:int,
     *   distinct_reporters:int,
     *   weighted_score:float,
     *   triggered:bool,
     *   signal:?array<string,mixed>
     * }
     */
    public static function scoreReports(
        array $reports,
        string $type,
        string $value,
        array $snippetContext = []
    ): array {
        if ($reports === [] || !in_array($type, ['host', 'number'], true) || $value === '') {
            return [
                'type'               => $type,
                'value'              => $value,
                'approved_reports'   => 0,
                'distinct_reporters' => 0,
                'weighted_score'     => 0.0,
                'triggered'          => false,
                'signal'             => null,
            ];
        }

        // Collapse multiple reports by the same reporter so one user cannot
        // inflate the score by submitting the same host/number repeatedly.
        $perReporter = [];
        foreach ($reports as $rep) {
            $uid = $rep['user_id'] ?? null;
            $key = $uid === null ? 'anon' : 'u_' . (int) $uid;

            $trust = $uid === null
                ? 0.50
                : max(0.0, min(2.0, (float) ($rep['trust_score'] ?? 1.0)));

            $agree = max(0, (int) ($rep['agree_votes'] ?? 0));
            $disagree = max(0, (int) ($rep['disagree_votes'] ?? 0));
            $net = $agree - $disagree;

            // Net agrees boost up to 1.5x; net disagrees push toward 0.0.
            $voteFactor = $net >= 0
                ? min(1.5, 1.0 + 0.15 * $net)
                : max(0.0, 1.0 + 0.25 * $net);

            $contribution = min(self::MAX_PER_REPORTER, round($trust * $voteFactor, 4));
            if (!isset($perReporter[$key]) || $contribution > $perReporter[$key]) {
                $perReporter[$key] = $contribution;
            }
        }

        $totalWeight = round(array_sum($perReporter), 2);
        $distinctReporters = count($perReporter);
        $triggered = $distinctReporters >= 2 && $totalWeight >= self::THRESHOLD;

        $signal = null;
        if ($triggered) {
            $isHost = $type === 'host';
            $signal = [
                'code'     => $isHost ? self::RULE_HOST : self::RULE_NUMBER,
                'category' => $isHost ? 'reputation' : 'sender',
                'weight'   => $isHost ? self::WEIGHT_HOST : self::WEIGHT_NUMBER,
                'snippet'  => (string) ($snippetContext['snippet'] ?? $snippetContext['raw'] ?? $value),
                'start'    => (int) ($snippetContext['start'] ?? 0),
                'length'   => (int) ($snippetContext['length'] ?? 0),
                'detail'   => sprintf(
                    '%s %s reported by %d trusted reporters (weighted score %.2f)',
                    $isHost ? 'Host' : 'Sender',
                    $value,
                    $distinctReporters,
                    $totalWeight
                ),
            ];
        }

        return [
            'type'               => $type,
            'value'              => $value,
            'approved_reports'   => count($reports),
            'distinct_reporters' => $distinctReporters,
            'weighted_score'     => $totalWeight,
            'triggered'          => $triggered,
            'signal'             => $signal,
        ];
    }

    private function fetchReporterTrust(int $userId): float
    {
        $row = $this->one(
            'SELECT COUNT(*)                                     AS votes,
                    SUM(CASE WHEN v.agrees = 1 THEN 1 ELSE 0 END) AS agreed
               FROM report_votes v
               JOIN reports r ON r.id = v.report_id
              WHERE r.user_id = ?
                AND v.user_id <> r.user_id',
            [$userId]
        );

        $votes = (int) ($row['votes'] ?? 0);
        if ($votes === 0) {
            return 1.00;
        }
        return round(((int) ($row['agreed'] ?? 0) / $votes) * 2, 2);
    }

    private function one(string $sql, array $params = []): ?array
    {
        if ($this->db !== null) {
            return $this->db->one($sql, $params);
        }
        $this->requireDbHelpers();
        return \db_one($sql, $params);
    }

    private function all(string $sql, array $params = []): array
    {
        if ($this->db !== null) {
            return $this->db->all($sql, $params);
        }
        $this->requireDbHelpers();
        return \db_all($sql, $params);
    }

    private function requireDbHelpers(): void
    {
        if (!function_exists('db_run')) {
            throw new \RuntimeException('Database helpers (includes/db.php) are not loaded and no DB adapter was injected.');
        }
    }
}

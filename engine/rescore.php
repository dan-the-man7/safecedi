<?php
declare(strict_types=1);

namespace SafeCedi;

require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/rules.php';
require_once __DIR__ . '/evaluate.php';

/**
 * Re-score path for historical submissions (Phase 3).
 *
 * Loads a stored submission's `raw_text`, evaluates it with the current engine
 * (or supplied updated rule weights), and appends a NEW `verdicts` row plus
 * its `verdict_signals` inside one transaction — never overwriting or
 * deleting earlier verdicts, so historical scores remain auditable.
 */
final class Rescore
{
    private ?object $db;

    public function __construct(?object $db = null)
    {
        $this->db = $db;
    }

    /**
     * Re-score one submission and persist a new verdict row.
     *
     * @param array<int,array<string,mixed>>|null $rulesOverride   Defaults to Rules::starter()
     * @param string|null                         $versionOverride Defaults to Engine::VERSION
     * @param array<string,array<string,mixed>>   $resolutions     Optional RedirectResolver outputs keyed by url
     * @return array{
     *   submission_id:int,
     *   verdict_id:int,
     *   score:int,
     *   band:string,
     *   band_slug:string,
     *   engine_version:string,
     *   signals:list<array<string,mixed>>,
     *   skipped_codes:list<string>
     * }
     */
    public function rescoreSubmission(
        int $submissionId,
        ?array $rulesOverride = null,
        ?string $versionOverride = null,
        array $resolutions = []
    ): array {
        $sub = $this->one(
            'SELECT id, raw_text FROM submissions WHERE id = ? LIMIT 1',
            [$submissionId]
        );
        if ($sub === null) {
            throw new \RuntimeException("Submission {$submissionId} not found");
        }

        $rules = $rulesOverride ?? Rules::starter();
        $result = Engine::evaluate(
            (string) $sub['raw_text'],
            $rules,
            true,
            LinkRules::CATALOG,
            $resolutions
        );

        $band = \score_band((int) $result['score']);
        $bandSlug = \band_slug($band);
        $engineVersion = mb_substr($versionOverride ?? Engine::VERSION, 0, 16, 'UTF-8');

        $ruleIdMap = [];
        foreach ($this->all('SELECT id, rule_code FROM rules') as $row) {
            $ruleIdMap[(string) $row['rule_code']] = (int) $row['id'];
        }

        $skippedCodes = [];

        $this->begin();
        try {
            $this->run(
                'INSERT INTO verdicts (submission_id, score, band, engine_version)
                 VALUES (?, ?, ?, ?)',
                [
                    $submissionId,
                    (float) $result['score'],
                    $bandSlug,
                    $engineVersion,
                ]
            );
            $verdictId = (int) $this->lastId();

            foreach ($result['signals'] as $sig) {
                $code = (string) ($sig['code'] ?? '');
                if (!isset($ruleIdMap[$code])) {
                    $skippedCodes[] = $code;
                    continue;
                }

                $snippet = isset($sig['snippet']) && $sig['snippet'] !== ''
                    ? mb_substr((string) $sig['snippet'], 0, 255, 'UTF-8')
                    : null;

                $this->run(
                    'INSERT INTO verdict_signals
                        (verdict_id, rule_id, weight_contributed, matched_text, match_start, match_length)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    [
                        $verdictId,
                        $ruleIdMap[$code],
                        (float) ($sig['weight'] ?? 0),
                        $snippet,
                        isset($sig['start']) ? (int) $sig['start'] : null,
                        isset($sig['length']) ? (int) $sig['length'] : null,
                    ]
                );
            }

            $this->commit();
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }

        if ($skippedCodes !== []) {
            error_log('[SafeCedi][Rescore] Skipped missing rule codes: ' . implode(',', array_unique($skippedCodes)));
        }

        return [
            'submission_id'  => $submissionId,
            'verdict_id'     => $verdictId,
            'score'          => (int) $result['score'],
            'band'           => $band,
            'band_slug'      => $bandSlug,
            'engine_version' => $engineVersion,
            'signals'        => $result['signals'],
            'skipped_codes'  => array_values(array_unique($skippedCodes)),
        ];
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

    private function run(string $sql, array $params = []): mixed
    {
        if ($this->db !== null) {
            return $this->db->run($sql, $params);
        }
        $this->requireDbHelpers();
        return \db_run($sql, $params);
    }

    private function lastId(): string|int
    {
        if ($this->db !== null) {
            return $this->db->lastId();
        }
        $this->requireDbHelpers();
        return \db_insert_id();
    }

    private function begin(): void
    {
        if ($this->db !== null) {
            $this->db->begin();
            return;
        }
        $this->requireDbHelpers();
        \db_begin();
    }

    private function commit(): void
    {
        if ($this->db !== null) {
            $this->db->commit();
            return;
        }
        $this->requireDbHelpers();
        \db_commit();
    }

    private function rollBack(): void
    {
        if ($this->db !== null) {
            $this->db->rollBack();
            return;
        }
        $this->requireDbHelpers();
        \db_rollback();
    }

    private function requireDbHelpers(): void
    {
        if (!function_exists('db_run')) {
            throw new \RuntimeException('Database helpers (includes/db.php) are not loaded and no DB adapter was injected.');
        }
    }
}

<?php
declare(strict_types=1);

namespace SafeCedi;

/**
 * Persistence for redirect-chain resolution hops (Phase 3).
 *
 * Writes every hop (including SSRF-refused hops with their refusal reason) into
 * M2's `url_resolutions` table inside a single transaction using prepared
 * statements. Callable standalone outside any web request (cron / CLI / worker).
 *
 * Accepts an injected DB object exposing run/one/all/value/lastId/begin/commit/rollBack
 * (for unit tests with a fake), or null to use M2's procedural db_*() helpers in
 * includes/db.php.
 */
final class ResolutionStore
{
    private ?object $db;

    public function __construct(?object $db = null)
    {
        $this->db = $db;
    }

    /**
     * Save all resolved hops for one extracted_urls.id inside one transaction.
     * Replaces any earlier hops for the same url_id so re-resolution stays clean.
     *
     * @param list<array<string,mixed>> $hops
     */
    public function save(int $urlId, array $hops): void
    {
        $this->begin();
        try {
            $this->run('DELETE FROM url_resolutions WHERE url_id = ?', [$urlId]);

            foreach ($hops as $hop) {
                $this->run(
                    'INSERT INTO url_resolutions
                        (url_id, hop_number, hop_url, hop_host, resolved_ip, status_code, refused, refused_reason)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $urlId,
                        (int) ($hop['hop_number'] ?? 0),
                        mb_substr((string) ($hop['url'] ?? ''), 0, 2048, 'UTF-8'),
                        mb_substr((string) ($hop['host'] ?? ''), 0, 255, 'UTF-8'),
                        isset($hop['resolved_ip']) && $hop['resolved_ip'] !== null
                            ? mb_substr((string) $hop['resolved_ip'], 0, 45, 'UTF-8')
                            : null,
                        isset($hop['status_code']) && $hop['status_code'] !== null
                            ? (int) $hop['status_code']
                            : null,
                        !empty($hop['refused']) ? 1 : 0,
                        isset($hop['refused_reason']) && $hop['refused_reason'] !== null
                            ? mb_substr((string) $hop['refused_reason'], 0, 120, 'UTF-8')
                            : null,
                    ]
                );
            }

            $this->commit();
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    /** @return list<array<string,mixed>> */
    public function findByUrlId(int $urlId): array
    {
        return $this->all(
            'SELECT id, url_id, hop_number, hop_url, hop_host, resolved_ip, status_code, refused, refused_reason, resolved_at
               FROM url_resolutions
              WHERE url_id = ?
              ORDER BY hop_number ASC, id ASC',
            [$urlId]
        );
    }

    private function run(string $sql, array $params = []): mixed
    {
        if ($this->db !== null) {
            return $this->db->run($sql, $params);
        }
        $this->requireDbHelpers();
        return \db_run($sql, $params);
    }

    private function all(string $sql, array $params = []): array
    {
        if ($this->db !== null) {
            return $this->db->all($sql, $params);
        }
        $this->requireDbHelpers();
        return \db_all($sql, $params);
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

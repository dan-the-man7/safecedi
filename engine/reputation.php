<?php
declare(strict_types=1);

namespace SafeCedi;

/**
 * Host reputation lookup via Google Safe Browsing Lookup API v4 with
 * database caching in `reputation_cache` and graceful degradation (Phase 3).
 *
 * Verified against Google Safe Browsing Lookup API v4 docs:
 *   POST https://safebrowsing.googleapis.com/v4/threatMatches:find
 *   JSON body: { client: {clientId, clientVersion}, threatInfo: {threatTypes, platformTypes, threatEntryTypes, threatEntries} }
 *   Non-commercial use only under standard quota; commercial apps must use Web Risk API.
 *
 * Design rules:
 *   - Looks up per HOST, caches in `reputation_cache` with TTL (`expires_at`)
 *     via INSERT ... ON DUPLICATE KEY UPDATE on (host, source).
 *   - Never requires config.php directly; reads SAFE_BROWSING_API_KEY via an
 *     injected key/callable or function_exists('config') fallback.
 *   - Never hardcodes or logs the API key.
 *   - Degrades gracefully: missing key or API outage never fails scoring;
 *     returns available=false with a clear "unavailable" note for the evidence panel.
 */
final class Reputation
{
    public const SOURCE = 'google_safebrowsing_v4';
    public const ENDPOINT = 'https://safebrowsing.googleapis.com/v4/threatMatches:find';
    public const RULE_CODE = 'REP_SAFEBROWSING';
    public const RULE_WEIGHT = 35;
    public const DEFAULT_TTL_SECONDS = 3600;
    public const TIMEOUT_SECONDS = 3;

    private ?object $db;
    /** @var string|callable|null */
    private mixed $apiKey;
    /** @var callable */
    private mixed $http;
    /** @var callable */
    private mixed $clock;
    private int $ttlSeconds;

    /**
     * @param object|null          $db         Fake DB adapter or null to use M2's db_*() helpers
     * @param string|callable|null $apiKey     API key string, callable returning key, or null for config('SAFE_BROWSING_API_KEY')
     * @param callable|null        $http       fn(string $endpoint, string $jsonBody, string $apiKey): array{status_code:?int,body:?string,error:?string}
     * @param callable|null        $clock      fn(): int (UTC Unix timestamp)
     */
    public function __construct(
        ?object $db = null,
        string|callable|null $apiKey = null,
        ?callable $http = null,
        ?callable $clock = null,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS
    ) {
        $this->db         = $db;
        $this->apiKey     = $apiKey;
        $this->http       = $http ?? [self::class, 'defaultHttp'];
        $this->clock      = $clock ?? static fn(): int => time();
        $this->ttlSeconds = max(60, $ttlSeconds);
    }

    /**
     * Check one host against cache first, then Google Safe Browsing v4.
     *
     * @return array{
     *   host:string,
     *   flagged:bool,
     *   cached:bool,
     *   available:bool,
     *   status:string,
     *   signal:?array<string,mixed>,
     *   note:?string
     * }
     */
    public function checkHost(string $host, array $snippetContext = []): array
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '') {
            return [
                'host'      => '',
                'flagged'   => false,
                'cached'    => false,
                'available' => false,
                'status'    => 'unavailable',
                'signal'    => null,
                'note'      => 'Safe Browsing check skipped (empty host).',
            ];
        }

        $now = (int) ($this->clock)();

        // 1. Fresh cache lookup.
        $cached = $this->one(
            'SELECT is_flagged, raw_response, fetched_at, expires_at
               FROM reputation_cache
              WHERE host = ? AND source = ?
              LIMIT 1',
            [mb_substr($host, 0, 255, 'UTF-8'), self::SOURCE]
        );

        if ($cached !== null && isset($cached['expires_at'])) {
            $expiresTs = strtotime((string) $cached['expires_at'] . ' UTC');
            if ($expiresTs !== false && $expiresTs > $now) {
                $flagged = !empty($cached['is_flagged']);
                return [
                    'host'      => $host,
                    'flagged'   => $flagged,
                    'cached'    => true,
                    'available' => true,
                    'status'    => $flagged ? 'flagged' : 'clean',
                    'signal'    => $flagged ? $this->buildSignal($host, 'cached match', $snippetContext) : null,
                    'note'      => null,
                ];
            }
        }

        // 2. Resolve API key without ever requiring config.php or logging the secret.
        $key = $this->resolveApiKey();
        if ($key === '') {
            return [
                'host'      => $host,
                'flagged'   => false,
                'cached'    => false,
                'available' => false,
                'status'    => 'unavailable',
                'signal'    => null,
                'note'      => 'Safe Browsing reputation check unavailable (API key not configured); scored using local rules only.',
            ];
        }

        // 3. Call Safe Browsing Lookup API v4.
        $payload = json_encode([
            'client' => [
                'clientId'      => 'safecedi',
                'clientVersion' => '0.3.0',
            ],
            'threatInfo' => [
                'threatTypes'      => ['MALWARE', 'SOCIAL_ENGINEERING', 'UNWANTED_SOFTWARE'],
                'platformTypes'    => ['ANY_PLATFORM'],
                'threatEntryTypes' => ['URL'],
                'threatEntries'    => [
                    ['url' => 'http://' . $host . '/'],
                    ['url' => 'https://' . $host . '/'],
                ],
            ],
        ], JSON_UNESCAPED_SLASHES);

        $resp = ($this->http)(self::ENDPOINT, (string) $payload, $key);
        $statusCode = isset($resp['status_code']) ? (int) $resp['status_code'] : null;
        $body = $resp['body'] ?? null;

        if (!empty($resp['error']) || $statusCode !== 200 || !is_string($body)) {
            $reason = !empty($resp['error']) ? (string) $resp['error'] : 'http_' . ($statusCode ?? 'none');
            error_log("[SafeCedi][SafeBrowsing] Unavailable for host={$host} reason={$reason}");
            return [
                'host'      => $host,
                'flagged'   => false,
                'cached'    => false,
                'available' => false,
                'status'    => 'unavailable',
                'signal'    => null,
                'note'      => 'Safe Browsing reputation check unavailable (service error); scored using local rules only.',
            ];
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            error_log("[SafeCedi][SafeBrowsing] Unavailable for host={$host} reason=invalid_json");
            return [
                'host'      => $host,
                'flagged'   => false,
                'cached'    => false,
                'available' => false,
                'status'    => 'unavailable',
                'signal'    => null,
                'note'      => 'Safe Browsing reputation check unavailable (invalid response); scored using local rules only.',
            ];
        }

        $matches = isset($decoded['matches']) && is_array($decoded['matches']) ? $decoded['matches'] : [];
        $flagged = $matches !== [];
        $threatSummary = $this->summarizeThreats($matches);

        // 4. Persist to reputation_cache with UPSERT on (host, source).
        $fetchedAt = gmdate('Y-m-d H:i:s', $now);
        $expiresAt = gmdate('Y-m-d H:i:s', $now + $this->ttlSeconds);
        $rawToStore = mb_substr($body, 0, 65000, 'UTF-8');

        $this->run(
            'INSERT INTO reputation_cache (host, source, is_flagged, raw_response, fetched_at, expires_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                is_flagged   = VALUES(is_flagged),
                raw_response = VALUES(raw_response),
                fetched_at   = VALUES(fetched_at),
                expires_at   = VALUES(expires_at)',
            [
                mb_substr($host, 0, 255, 'UTF-8'),
                self::SOURCE,
                $flagged ? 1 : 0,
                $rawToStore,
                $fetchedAt,
                $expiresAt,
            ]
        );

        return [
            'host'      => $host,
            'flagged'   => $flagged,
            'cached'    => false,
            'available' => true,
            'status'    => $flagged ? 'flagged' : 'clean',
            'signal'    => $flagged ? $this->buildSignal($host, $threatSummary, $snippetContext) : null,
            'note'      => null,
        ];
    }

    /**
     * Default cURL client for Safe Browsing v4.
     *
     * @return array{status_code:?int,body:?string,error:?string}
     */
    public static function defaultHttp(string $endpoint, string $jsonBody, string $apiKey): array
    {
        if (!function_exists('curl_init')) {
            return ['status_code' => null, 'body' => null, 'error' => 'curl_unavailable'];
        }

        // Send API key via X-Goog-Api-Key header so it never sits in a URL string.
        $ch = curl_init($endpoint);
        if ($ch === false) {
            return ['status_code' => null, 'body' => null, 'error' => 'curl_init_failed'];
        }

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $jsonBody,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'X-Goog-Api-Key: ' . $apiKey,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        ]);

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false || $errno !== 0) {
            return [
                'status_code' => $status > 0 ? $status : null,
                'body'        => null,
                'error'       => 'curl_errno_' . $errno,
            ];
        }

        return [
            'status_code' => $status > 0 ? $status : null,
            'body'        => (string) $body,
            'error'       => null,
        ];
    }

    private function resolveApiKey(): string
    {
        if (is_callable($this->apiKey)) {
            return trim((string) ($this->apiKey)());
        }
        if (is_string($this->apiKey)) {
            return trim($this->apiKey);
        }
        if (function_exists('config')) {
            return trim((string) (\config('SAFE_BROWSING_API_KEY', '') ?? ''));
        }
        return '';
    }

    private function summarizeThreats(array $matches): string
    {
        $types = [];
        foreach ($matches as $m) {
            if (isset($m['threatType'])) {
                $types[] = (string) $m['threatType'];
            }
        }
        $types = array_values(array_unique($types));
        return $types !== [] ? implode(', ', $types) : 'flagged';
    }

    /** @return array<string,mixed> */
    private function buildSignal(string $host, string $detailReason, array $ctx): array
    {
        return [
            'code'     => self::RULE_CODE,
            'category' => 'reputation',
            'weight'   => self::RULE_WEIGHT,
            'snippet'  => (string) ($ctx['snippet'] ?? $ctx['raw'] ?? $host),
            'start'    => (int) ($ctx['start'] ?? 0),
            'length'   => (int) ($ctx['length'] ?? 0),
            'detail'   => "Google Safe Browsing flagged '{$host}' ({$detailReason})",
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

    private function run(string $sql, array $params = []): mixed
    {
        if ($this->db !== null) {
            return $this->db->run($sql, $params);
        }
        $this->requireDbHelpers();
        return \db_run($sql, $params);
    }

    private function requireDbHelpers(): void
    {
        if (!function_exists('db_run')) {
            throw new \RuntimeException('Database helpers (includes/db.php) are not loaded and no DB adapter was injected.');
        }
    }
}

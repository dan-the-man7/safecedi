<?php
declare(strict_types=1);

// Run with:  php tests/reputation_tests.php
require __DIR__ . '/../engine/reputation.php';

use SafeCedi\Reputation;

$passed = 0;
$failed = 0;
function check(string $name, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  ok    $name\n"; }
    else       { $failed++; echo "  FAIL  $name\n"; }
}

final class ReputationFakeDb
{
    /** @var array<string,array<string,mixed>> */
    public array $cache = [];
    public array $queries = [];

    public function one(string $sql, array $params = []): ?array
    {
        $this->queries[] = [$sql, $params];
        $key = ($params[0] ?? '') . '|' . ($params[1] ?? '');
        return $this->cache[$key] ?? null;
    }

    public function run(string $sql, array $params = []): void
    {
        $this->queries[] = [$sql, $params];
        if (str_contains($sql, 'INSERT INTO reputation_cache')) {
            $key = $params[0] . '|' . $params[1];
            $this->cache[$key] = [
                'host'         => $params[0],
                'source'       => $params[1],
                'is_flagged'   => $params[2],
                'raw_response' => $params[3],
                'fetched_at'   => $params[4],
                'expires_at'   => $params[5],
            ];
        }
    }
}

$logFile = tempnam(sys_get_temp_dir(), 'safecedi_sb_log_');
$prevLog = ini_get('error_log');
ini_set('error_log', $logFile);

$now = 1764850000;
$clock = static function () use (&$now): int { return $now; };

echo "\n== Missing API key degrades gracefully ==\n";
$db = new ReputationFakeDb();
$httpCalls = 0;
$http = static function () use (&$httpCalls): array {
    $httpCalls++;
    return ['status_code' => 200, 'body' => '{}', 'error' => null];
};
$repNoKey = new Reputation($db, '', $http, $clock);
$r1 = $repNoKey->checkHost('example.com');
check('missing key returns available=false and status=unavailable', !$r1['available'] && $r1['status'] === 'unavailable' && !$r1['flagged']);
check('missing key includes clear unavailable note', str_contains((string) $r1['note'], 'unavailable'));
check('missing key makes zero HTTP calls', $httpCalls === 0);

echo "\n== Clean lookup writes cache and hits cache before TTL ==\n";
$cleanHttp = static function (string $endpoint, string $body, string $key) use (&$httpCalls): array {
    $httpCalls++;
    $decoded = json_decode($body, true);
    $okShape = $endpoint === Reputation::ENDPOINT
        && $key === 'fake-sb-key'
        && isset($decoded['threatInfo']['threatEntries'])
        && count($decoded['threatInfo']['threatEntries']) === 2;
    return ['status_code' => $okShape ? 200 : 400, 'body' => '{}', 'error' => null];
};
$rep = new Reputation($db, static fn(): string => 'fake-sb-key', $cleanHttp, $clock, 600);
$r2 = $rep->checkHost('mtn.com.gh');
check('clean host queried via v4 format and returns clean', $r2['available'] && !$r2['flagged'] && !$r2['cached'] && $httpCalls === 1);
check('UPSERT query uses ON DUPLICATE KEY UPDATE on reputation_cache',
    str_contains($db->queries[array_key_last($db->queries)][0], 'ON DUPLICATE KEY UPDATE'));

$now += 300; // still inside 600s TTL
$r3 = $rep->checkHost('mtn.com.gh');
check('second lookup within TTL hits cache without HTTP', $r3['cached'] && !$r3['flagged'] && $httpCalls === 1);

echo "\n== Expired TTL refreshes and flags malicious host ==\n";
$now += 400; // past 600s TTL
$flagHttp = static function () use (&$httpCalls): array {
    $httpCalls++;
    return [
        'status_code' => 200,
        'body'        => json_encode([
            'matches' => [
                ['threatType' => 'SOCIAL_ENGINEERING', 'platformType' => 'ANY_PLATFORM'],
            ],
        ]),
        'error'       => null,
    ];
};
$repFlag = new Reputation($db, 'fake-sb-key', $flagHttp, $clock, 600);
$r4 = $repFlag->checkHost('mtn.com.gh', ['snippet' => 'https://mtn.com.gh', 'start' => 6, 'length' => 18]);
check('expired cache refreshes via HTTP', !$r4['cached'] && $httpCalls === 2);
check('flagged host emits REP_SAFEBROWSING with weight 35',
    $r4['flagged']
    && ($r4['signal']['code'] ?? '') === 'REP_SAFEBROWSING'
    && ($r4['signal']['weight'] ?? 0) === 35
    && ($r4['signal']['start'] ?? -1) === 6);

$r5 = $repFlag->checkHost('mtn.com.gh');
check('cached flagged host still emits REP_SAFEBROWSING without HTTP',
    $r5['cached'] && $r5['flagged'] && ($r5['signal']['code'] ?? '') === 'REP_SAFEBROWSING' && $httpCalls === 2);

echo "\n== API outage / HTTP 500 degrades gracefully and never logs API key ==\n";
$downHttp = static fn(): array => ['status_code' => 503, 'body' => 'service down', 'error' => null];
$repDown = new Reputation($db, 'super-secret-key-xyz', $downHttp, $clock);
$r6 = $repDown->checkHost('uncached-evil.top');
check('API 503 returns available=false, flagged=false, unavailable note',
    !$r6['available'] && !$r6['flagged'] && $r6['status'] === 'unavailable' && str_contains((string) $r6['note'], 'unavailable'));
check('API outage is NOT cached as clean', !isset($db->cache['uncached-evil.top|' . Reputation::SOURCE]));

$logs = (string) file_get_contents($logFile);
check('API error logged without leaking secret key',
    str_contains($logs, 'uncached-evil.top') && !str_contains($logs, 'super-secret-key-xyz'));

if ($prevLog !== false) {
    ini_set('error_log', $prevLog);
}
@unlink($logFile);

echo "\nPassed: $passed   Failed: $failed\n";
exit($failed > 0 ? 1 : 0);

<?php
declare(strict_types=1);

// Run with:  php tests/redirect_resolver_tests.php
require __DIR__ . '/../engine/redirect_resolver.php';
require __DIR__ . '/../engine/resolution_store.php';
require __DIR__ . '/../engine/engine.php';
require __DIR__ . '/../engine/rules.php';
require __DIR__ . '/../engine/evaluate.php';

use SafeCedi\Engine;
use SafeCedi\LinkRules;
use SafeCedi\RedirectResolver;
use SafeCedi\ResolutionStore;
use SafeCedi\Rules;
use SafeCedi\SsrfGuard;

$passed = 0;
$failed = 0;
function check(string $name, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  ok    $name\n"; }
    else       { $failed++; echo "  FAIL  $name\n"; }
}

// Capture error_log output to a temp file so we can verify SSRF refusal logging.
$logFile = tempnam(sys_get_temp_dir(), 'safecedi_ssrf_log_');
$prevLog = ini_get('error_log');
ini_set('error_log', $logFile);

$dnsMap = [
    'bit.ly'           => ['67.199.248.10'],
    'hop1.test'        => ['93.184.216.34'],
    'mtn-promo.top'    => ['93.184.216.40'],
    'loop-a.test'      => ['93.184.216.34'],
    'loop-b.test'      => ['93.184.216.35'],
    'chain.test'       => ['93.184.216.34'],
    'rel.test'         => ['93.184.216.34'],
    'other.test'       => ['93.184.216.36'],
    'evil.test'        => ['93.184.216.34'],
    'mixed-dns.test'   => ['93.184.216.34', '10.0.0.8'],
    'slow.test'        => ['93.184.216.34'],
    'huge.test'        => ['93.184.216.34'],
    'official.test'    => ['93.184.216.34'],
];
$dns = static fn(string $host): array => $dnsMap[$host] ?? [];

$makeHttp = static function (array $routes): callable {
    return static function (string $url, array $check) use ($routes): array {
        if (!isset($routes[$url])) {
            return ['status_code' => null, 'headers' => [], 'error' => 'not_found_in_stub'];
        }
        $r = $routes[$url];
        $r['_pinned_seen'] = SsrfGuard::pinnedResolveEntry($check);
        return $r;
    };
};

echo "\n== Normal redirect chain & final-host scoring ==\n";
$pinnedCalls = [];
$routes = [
    'https://bit.ly/promo' => ['status_code' => 301, 'headers' => ['Location' => 'https://hop1.test/go']],
    'https://hop1.test/go' => ['status_code' => 302, 'headers' => ['Location' => 'https://mtn-promo.top/login']],
    'https://mtn-promo.top/login' => ['status_code' => 200, 'headers' => []],
];
$http = static function (string $url, array $check) use ($routes, &$pinnedCalls): array {
    $pinnedCalls[] = SsrfGuard::pinnedResolveEntry($check);
    return $routes[$url];
};
$res = RedirectResolver::resolve('https://bit.ly/promo', $http, $dns);
check('normal 3-hop chain resolves cleanly', !$res['refused'] && !$res['loop'] && !$res['truncated'] && !$res['unreachable']);
check('normal chain records 3 ordered hops', count($res['hops']) === 3 && $res['hops'][0]['hop_number'] === 1 && $res['hops'][2]['hop_number'] === 3);
check('normal chain lands on final_url and final_host', $res['final_url'] === 'https://mtn-promo.top/login' && $res['final_host'] === 'mtn-promo.top');
check('every hop received pinned IP from SsrfGuard', $pinnedCalls === [
    'bit.ly:443:67.199.248.10',
    'hop1.test:443:93.184.216.34',
    'mtn-promo.top:443:93.184.216.40',
]);

$evalWithRes = Engine::evaluate(
    'Complete KYC at https://bit.ly/promo',
    Rules::starter(),
    true,
    LinkRules::CATALOG,
    ['https://bit.ly/promo' => $res]
);
$evalCodes = array_column($evalWithRes['signals'], 'code');
check('final-hop Lookalike fires through shortener', in_array('LINK_LOOKALIKE', $evalCodes, true));
check('final-hop Risky TLD + Cred path fire', in_array('LINK_RISKY_TLD', $evalCodes, true) && in_array('LINK_CRED_PATH', $evalCodes, true));
check('redirect chain & cross-domain signals fire', in_array('LINK_REDIRECT_CHAIN', $evalCodes, true) && in_array('LINK_REDIRECT_CROSS_DOMAIN', $evalCodes, true));
check('shortener + lookalike destination scores Dangerous (>= 60)', $evalWithRes['score'] >= 60);

echo "\n== Redirect loop & 6+ hop truncation ==\n";
$loopHttp = $makeHttp([
    'https://loop-a.test/1' => ['status_code' => 302, 'headers' => ['Location' => 'https://loop-b.test/2']],
    'https://loop-b.test/2' => ['status_code' => 302, 'headers' => ['Location' => 'https://loop-a.test/1']],
]);
$loopRes = RedirectResolver::resolve('https://loop-a.test/1', $loopHttp, $dns);
check('loop detected and stopped cleanly', $loopRes['loop'] === true && count($loopRes['hops']) === 2);

$longRoutes = [];
for ($i = 1; $i <= 7; $i++) {
    $longRoutes["https://chain.test/step{$i}"] = [
        'status_code' => 302,
        'headers'     => ['Location' => "https://chain.test/step" . ($i + 1)],
    ];
}
$longRes = RedirectResolver::resolve('https://chain.test/step1', $makeHttp($longRoutes), $dns);
check('6+ hops stopped at MAX_HOPS=5 with truncated=true', $longRes['truncated'] === true && count($longRes['hops']) === SsrfGuard::MAX_HOPS);

echo "\n== Relative Location & missing Location ==\n";
$relHttp = $makeHttp([
    'https://rel.test/a/b/start' => ['status_code' => 302, 'headers' => ['Location' => '../c']],
    'https://rel.test/a/c'       => ['status_code' => 307, 'headers' => ['Location' => '/final']],
    'https://rel.test/final'     => ['status_code' => 308, 'headers' => ['Location' => '?ok=1']],
    'https://rel.test/final?ok=1'=> ['status_code' => 303, 'headers' => ['Location' => '//other.test/done']],
    'https://other.test/done'    => ['status_code' => 200, 'headers' => []],
]);
$relRes = RedirectResolver::resolve('https://rel.test/a/b/start', $relHttp, $dns);
check('relative Location forms resolved cleanly', !$relRes['refused'] && $relRes['final_url'] === 'https://other.test/done' && count($relRes['hops']) === 5);

$noLocHttp = $makeHttp([
    'https://official.test/r' => ['status_code' => 302, 'headers' => []],
]);
$noLocRes = RedirectResolver::resolve('https://official.test/r', $noLocHttp, $dns);
check('302 without Location stops cleanly', count($noLocRes['hops']) === 1 && $noLocRes['final_url'] === 'https://official.test/r' && !$noLocRes['refused']);

echo "\n== SSRF refusals on redirect hops (recorded + logged) ==\n";
$ssrfTargets = [
    '127.0.0.1'       => ['http://127.0.0.1/admin', 'blocked_address'],
    '169.254.169.254' => ['http://169.254.169.254/latest/meta-data/', 'blocked_address'],
    '10.0.0.5'        => ['http://10.0.0.5/internal', 'blocked_address'],
    '192.168.1.1'     => ['http://192.168.1.1/router', 'blocked_address'],
    'file://'         => ['file:///etc/passwd', 'malformed_url'],
    'gopher://'       => ['gopher://evil.test/1', 'scheme_not_allowed'],
    'port 8080'       => ['https://evil.test:8080/panel', 'port_not_allowed'],
    'mixed DNS'       => ['https://mixed-dns.test/x', 'blocked_address'],
];
foreach ($ssrfTargets as $label => [$target, $expectedReason]) {
    $ssrfHttp = $makeHttp([
        'https://bit.ly/ssrf' => ['status_code' => 302, 'headers' => ['Location' => $target]],
    ]);
    $r = RedirectResolver::resolve('https://bit.ly/ssrf', $ssrfHttp, $dns, ['submission_id' => 99, 'url_id' => 7]);
    $hop2 = $r['hops'][1] ?? null;
    check(
        "redirect to {$label} refused and recorded [{$expectedReason}]",
        $r['refused'] === true
        && $hop2 !== null
        && $hop2['refused'] === true
        && $hop2['refused_reason'] === $expectedReason
    );
}

$logContents = (string) file_get_contents($logFile);
check('SSRF refusals logged via error_log with submission context and reason',
    str_contains($logContents, '[SafeCedi][SSRF] Refused hop=2 reason=blocked_address submission_id=99 url_id=7 url=http://169.254.169.254/latest/meta-data/'));

echo "\n== DNS rebinding across consecutive lookups ==\n";
$lookupCount = 0;
$rebindDns = static function (string $host) use (&$lookupCount): array {
    if ($host === 'rebind.test') {
        $lookupCount++;
        // First lookup: public IP; second lookup (after redirect): loopback!
        return $lookupCount === 1 ? ['93.184.216.34'] : ['127.0.0.1'];
    }
    return [];
};
$rebindHttp = $makeHttp([
    'https://rebind.test/step1' => ['status_code' => 302, 'headers' => ['Location' => 'https://rebind.test/step2']],
    'https://rebind.test/step2' => ['status_code' => 200, 'headers' => []],
]);
$rebindRes = RedirectResolver::resolve('https://rebind.test/step1', $rebindHttp, $rebindDns);
check('DNS rebinding caught on hop 2 re-check',
    $rebindRes['refused'] === true
    && ($rebindRes['hops'][1]['refused'] ?? false) === true
    && ($rebindRes['hops'][1]['refused_reason'] ?? '') === 'blocked_address');

echo "\n== Oversized response & timeout (unreachable => Unclear, never Safe) ==\n";
$hugeRes = RedirectResolver::resolve(
    'https://huge.test/blob',
    $makeHttp(['https://huge.test/blob' => ['status_code' => 200, 'headers' => [], 'oversized' => true]]),
    $dns
);
check('oversized response sets unreachable + response_too_large',
    $hugeRes['unreachable'] === true && $hugeRes['error'] === 'response_too_large');

$timeoutRes = RedirectResolver::resolve(
    'https://slow.test/hang',
    $makeHttp(['https://slow.test/hang' => ['status_code' => null, 'headers' => [], 'timeout' => true]]),
    $dns
);
check('timeout sets unreachable + timeout',
    $timeoutRes['unreachable'] === true && $timeoutRes['error'] === 'timeout');

$unreachableEval = Engine::evaluate(
    'Check https://slow.test/hang',
    Rules::starter(),
    true,
    LinkRules::CATALOG,
    ['https://slow.test/hang' => $timeoutRes]
);
check('unreachable URL emits REP_UNREACHABLE and scores >= 15 (Unclear, never Looks Safe)',
    in_array('REP_UNREACHABLE', array_column($unreachableEval['signals'], 'code'), true)
    && score_band($unreachableEval['score']) !== 'Looks Safe');

echo "\n== ResolutionStore persistence (fake DB) ==\n";
final class FakeDb
{
    public array $queries = [];
    public int $begun = 0;
    public int $committed = 0;
    public int $rolledBack = 0;
    public bool $failOnInsert = false;
    public array $cannedRows = [];

    public function begin(): void { $this->begun++; }
    public function commit(): void { $this->committed++; }
    public function rollBack(): void { $this->rolledBack++; }
    public function run(string $sql, array $params = []): void
    {
        if ($this->failOnInsert && str_starts_with($sql, 'INSERT')) {
            throw new RuntimeException('Simulated SQL failure');
        }
        $this->queries[] = [$sql, $params];
    }
    public function all(string $sql, array $params = []): array
    {
        $this->queries[] = [$sql, $params];
        return $this->cannedRows;
    }
}

$fakeDb = new FakeDb();
$store = new ResolutionStore($fakeDb);
$ssrfSample = RedirectResolver::resolve(
    'https://bit.ly/ssrf',
    $makeHttp(['https://bit.ly/ssrf' => ['status_code' => 302, 'headers' => ['Location' => 'http://127.0.0.1/']]]),
    $dns
);
$store->save(42, $ssrfSample['hops']);
check('ResolutionStore commits 1 DELETE + 2 hop INSERTs in one transaction',
    $fakeDb->begun === 1 && $fakeDb->committed === 1 && $fakeDb->rolledBack === 0 && count($fakeDb->queries) === 3);
check('refused hop stored with refused=1 and refused_reason=blocked_address',
    $fakeDb->queries[2][1][0] === 42
    && $fakeDb->queries[2][1][1] === 2
    && $fakeDb->queries[2][1][6] === 1
    && $fakeDb->queries[2][1][7] === 'blocked_address');

$failingDb = new FakeDb();
$failingDb->failOnInsert = true;
$threw = false;
try {
    (new ResolutionStore($failingDb))->save(42, $ssrfSample['hops']);
} catch (RuntimeException $e) {
    $threw = true;
}
check('ResolutionStore rolls back transaction on error',
    $threw && $failingDb->begun === 1 && $failingDb->committed === 0 && $failingDb->rolledBack === 1);

$fakeDb->cannedRows = [['id' => 1, 'url_id' => 42, 'hop_number' => 1]];
check('ResolutionStore::findByUrlId returns rows', count($store->findByUrlId(42)) === 1);

if ($prevLog !== false) {
    ini_set('error_log', $prevLog);
}
@unlink($logFile);

echo "\nPassed: $passed   Failed: $failed\n";
exit($failed > 0 ? 1 : 0);

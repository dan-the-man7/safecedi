<?php
declare(strict_types=1);

// Run with:  php tests/link_follow_tests.php
// Tests evaluate_with_links(), the wrapper check.php calls around M3's
// RedirectResolver, and the "Where the links go" sentences. Offline: DNS
// and HTTP are fakes.
require __DIR__ . '/../engine/evaluate.php';
require_once __DIR__ . '/../includes/ui.php';

use SafeCedi\RedirectResolver;

$passed = 0;
$failed = 0;
function check(string $name, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  ok    $name\n"; }
    else       { $failed++; echo "  FAIL  $name\n"; }
}

$dns = static fn(string $host): array => match ($host) {
    'bit.ly'              => ['67.199.248.10'],
    'mtn-momo-verify.xyz' => ['93.184.216.34'],
    'sneaky.example'      => ['93.184.216.36'],
    default               => [],
};
$web = static function (array $routes): callable {
    return static function (string $url, array $check) use ($routes): array {
        $r = $routes[$url] ?? null;
        if ($r === null) {
            return ['status_code' => null, 'headers' => [], 'error' => 'connect_failed', 'oversized' => false, 'timeout' => false];
        }
        return ['status_code' => $r[0], 'headers' => $r[1] ? ['location' => $r[1]] : [], 'error' => null, 'oversized' => false, 'timeout' => false];
    };
};
// The wrapper passes its deadline-aware $http; tests swap in fake routes but
// keep the wrapper's call shape.
$resolverFor = static fn(array $routes): callable
    => static fn(string $url, callable $http): array => RedirectResolver::resolve($url, $web($routes), $dns);

echo "\n== A short link is scored by where it lands ==\n";
$text = 'Your parcel is waiting. Track it here: https://bit.ly/3xYz';
$plain = evaluate($text);
$r = evaluate_with_links($text, $resolverFor([
    'https://bit.ly/3xYz' => [301, 'https://mtn-momo-verify.xyz/login'],
    'https://mtn-momo-verify.xyz/login' => [200, null],
]));
$codes = array_column($r['signals'], 'code');
check('without following, LINK_LOOKALIKE is not found', !in_array('LINK_LOOKALIKE', array_column($plain['signals'], 'code'), true));
check('after following, the final host fires LINK_LOOKALIKE', in_array('LINK_LOOKALIKE', $codes, true));
check('and LINK_REDIRECT_CROSS_DOMAIN', in_array('LINK_REDIRECT_CROSS_DOMAIN', $codes, true));
check('score rises', $r['score'] > $plain['score']);
check('band matches the new score', $r['band'] === score_band($r['score']) && $r['band_slug'] === band_slug($r['band']));
check('each rule fires once', count($codes) === count(array_unique($codes)));
check('the chain is kept on the link for url_resolutions', count($r['urls'][0]['resolution']['hops'] ?? []) === 2);
check('signals from the final host highlight the link the reader can see',
    mb_substr($text, $r['signals'][array_search('LINK_LOOKALIKE', $codes, true)]['start'], 19) === 'https://bit.ly/3xYz');
check('sentence: redirect', link_trail_note($r['urls'][0]['resolution']) === 'Redirects 1 time and ends at mtn-momo-verify.xyz.');

echo "\n== A redirect to an internal address ==\n";
$r = evaluate_with_links('Claim at https://sneaky.example/go', $resolverFor([
    'https://sneaky.example/go' => [302, 'http://169.254.169.254/latest/meta-data/'],
]));
$codes = array_column($r['signals'], 'code');
check('LINK_REDIRECT_REFUSED fires', in_array('LINK_REDIRECT_REFUSED', $codes, true));
check('refused hop is kept for url_resolutions', ($r['urls'][0]['resolution']['hops'][1]['refused_reason'] ?? '') === 'blocked_address');
check('sentence: refusal', link_trail_note($r['urls'][0]['resolution'])
    === 'Redirects to 169.254.169.254, which was not opened because it points to a private or internal address.');

$direct = RedirectResolver::resolve('http://127.0.0.1/admin', $web([]), $dns);
check('sentence: a link straight to 127.0.0.1', link_trail_note($direct)
    === 'This link was not opened because it points to a private or internal address.');

echo "\n== Limits ==\n";
$calls = 0;
evaluate_with_links('a.example.com/1 b.example.com/2 c.example.com/3 d.example.com/4', static function (string $url, callable $http) use (&$calls, $dns, $web): array {
    $calls++;
    return RedirectResolver::resolve($url, $web([]), $dns);
});
check('only the first ' . LINK_FOLLOW_MAX . ' links are followed', $calls === LINK_FOLLOW_MAX);

// The real deadline-aware $http answers "timeout" once the budget is spent.
$seen = null;
evaluate_with_links('https://bit.ly/x', static function (string $url, callable $http) use (&$seen): array {
    $seen = $http;
    return RedirectResolver::resolve($url, static fn() => ['status_code' => 200, 'headers' => [], 'error' => null, 'oversized' => false, 'timeout' => false], static fn() => ['93.184.216.34']);
});
check('the wrapper hands the resolver a deadline-aware HTTP function', is_callable($seen));

$opened = RedirectResolver::resolve('https://bit.ly/ok', $web(['https://bit.ly/ok' => [200, null]]), $dns);
check('sentence: no redirect', link_trail_note($opened) === 'Opens bit.ly directly, with no redirects.');
$down = RedirectResolver::resolve('https://bit.ly/down', $web([]), $dns);
check('sentence: unreachable', link_trail_note($down) === 'Could not reach bit.ly.');

echo "\n== Google Safe Browsing on the final site ==\n";
// Fake Google: answers through M3's Reputation class with a fake HTTP
// client and an in-memory cache, so no request leaves the machine.
$fakeDb = new class {
    public array $rows = [];
    public function one(string $sql, array $p): ?array { return $this->rows[$p[0]] ?? null; }
    public function run(string $sql, array $p): bool { $this->rows[$p[0]] = ['is_flagged' => $p[2], 'expires_at' => $p[5]]; return true; }
};
$googleCalls = [];
$google = static function (string $endpoint, string $body, string $key) use (&$googleCalls): array {
    $googleCalls[] = json_decode($body, true)['threatInfo']['threatEntries'][0]['url'];
    $bad = str_contains($body, 'mtn-momo-verify.xyz');
    return ['status_code' => 200, 'body' => $bad ? '{"matches":[{"threatType":"SOCIAL_ENGINEERING"}]}' : '{}', 'error' => null];
};
$rep = new SafeCedi\Reputation($fakeDb, 'test-key', $google);
$repFn = static fn(string $host, array $link): array => $rep->checkHost($host, $link);

$short = $resolverFor([
    'https://bit.ly/3xYz' => [301, 'https://mtn-momo-verify.xyz/login'],
    'https://mtn-momo-verify.xyz/login' => [200, null],
]);
$r = evaluate_with_links('Track it: https://bit.ly/3xYz', $short, $repFn);
$codes = array_column($r['signals'], 'code');
check('Google is asked about the FINAL site, not the shortener', $googleCalls === ['http://mtn-momo-verify.xyz/']);
check('a Google match adds REP_SAFEBROWSING', in_array('REP_SAFEBROWSING', $codes, true));
check('band follows the new score', $r['band'] === score_band($r['score']));
check('the answer is kept on the link for the result page', ($r['urls'][0]['reputation']['status'] ?? '') === 'flagged');
check('sentence: flagged', safe_browsing_note($r['urls'][0]['reputation']) === 'Google Safe Browsing lists mtn-momo-verify.xyz as dangerous.');

$googleCalls = [];
evaluate_with_links('Track it: https://bit.ly/3xYz', $short, $repFn);
check('a second check of the same site is answered from the cache', $googleCalls === []);

$r = evaluate_with_links('Claim at https://sneaky.example/go', $resolverFor([
    'https://sneaky.example/go' => [302, 'http://169.254.169.254/'],
]), $repFn);
check('a refused (internal) address is never sent to Google', !isset($r['urls'][0]['reputation']));

$noKey = new SafeCedi\Reputation($fakeDb, '', $google);
$r = evaluate_with_links('See https://bit.ly/ok', $resolverFor(['https://bit.ly/ok' => [200, null]]),
    static fn(string $h, array $l): array => $noKey->checkHost($h, $l));
check('without a key the link is still scored, marked unavailable', ($r['urls'][0]['reputation']['status'] ?? '') === 'unavailable');
check('sentence: unavailable', str_starts_with(safe_browsing_note($r['urls'][0]['reputation']), 'Google Safe Browsing could not be checked'));

$r = evaluate_with_links('See https://bit.ly/ok', $resolverFor(['https://bit.ly/ok' => [200, null]]),
    static function (): array { throw new RuntimeException('database down'); });
check('a failing lookup never costs the visitor their verdict', isset($r['score']) && ($r['urls'][0]['reputation']['status'] ?? '') === 'unavailable');

echo "\nPassed: $passed   Failed: $failed\n";
exit($failed > 0 ? 1 : 0);

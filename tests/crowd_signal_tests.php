<?php
declare(strict_types=1);

// Run with:  php tests/crowd_signal_tests.php
require __DIR__ . '/../engine/crowd_signal.php';

use SafeCedi\CrowdSignal;

$passed = 0;
$failed = 0;
function check(string $name, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  ok    $name\n"; }
    else       { $failed++; echo "  FAIL  $name\n"; }
}

echo "\n== Pure scoring: threshold & single-reporter cap ==\n";
$oneHighTrust = CrowdSignal::scoreReports([
    ['user_id' => 1, 'trust_score' => 2.0, 'agree_votes' => 10, 'disagree_votes' => 0],
    ['user_id' => 1, 'trust_score' => 2.0, 'agree_votes' => 10, 'disagree_votes' => 0], // same user twice
], 'host', 'evil.top');
check('single high-trust reporter capped at 1.50 and cannot trigger alone',
    $oneHighTrust['distinct_reporters'] === 1
    && $oneHighTrust['weighted_score'] === 1.50
    && !$oneHighTrust['triggered']
    && $oneHighTrust['signal'] === null);

$twoTrusted = CrowdSignal::scoreReports([
    ['user_id' => 1, 'trust_score' => 1.0, 'agree_votes' => 0, 'disagree_votes' => 0],
    ['user_id' => 2, 'trust_score' => 1.0, 'agree_votes' => 0, 'disagree_votes' => 0],
], 'host', 'evil.top', ['snippet' => 'https://evil.top', 'start' => 4, 'length' => 16]);
check('two neutral-trust reporters cross threshold and emit REP_CROWD (weight 20)',
    $twoTrusted['triggered']
    && $twoTrusted['weighted_score'] === 2.00
    && ($twoTrusted['signal']['code'] ?? '') === 'REP_CROWD'
    && ($twoTrusted['signal']['weight'] ?? 0) === 20
    && ($twoTrusted['signal']['start'] ?? -1) === 4);

$disputed = CrowdSignal::scoreReports([
    ['user_id' => 1, 'trust_score' => 1.0, 'agree_votes' => 0, 'disagree_votes' => 4],
    ['user_id' => 2, 'trust_score' => 1.0, 'agree_votes' => 0, 'disagree_votes' => 3],
], 'number', '0241234567');
check('heavily disputed reports lose weight and do NOT trigger',
    !$disputed['triggered'] && $disputed['weighted_score'] === 0.25);

$twoTrustedNumber = CrowdSignal::scoreReports([
    ['user_id' => 1, 'trust_score' => 1.4, 'agree_votes' => 2, 'disagree_votes' => 0],
    ['user_id' => 2, 'trust_score' => 1.2, 'agree_votes' => 1, 'disagree_votes' => 0],
], 'number', '0241234567');
check('two trusted reporters on a sender number emit SEND_REPORTED (weight 22)',
    $twoTrustedNumber['triggered']
    && ($twoTrustedNumber['signal']['code'] ?? '') === 'SEND_REPORTED'
    && ($twoTrustedNumber['signal']['weight'] ?? 0) === 22);

$lowTrustPair = CrowdSignal::scoreReports([
    ['user_id' => 1, 'trust_score' => 0.2, 'agree_votes' => 0, 'disagree_votes' => 0],
    ['user_id' => 2, 'trust_score' => 0.4, 'agree_votes' => 0, 'disagree_votes' => 0],
], 'host', 'maybe.com');
check('two discredited reporters stay below threshold 2.00',
    !$lowTrustPair['triggered'] && $lowTrustPair['weighted_score'] === 0.60);

echo "\n== SQL integration with fake DB (status=approved + dynamic trust) ==\n";
final class CrowdFakeDb
{
    public array $queries = [];
    public array $reportRows = [];
    /** @var array<int,array{votes:int,agreed:int}> */
    public array $trustRows = [];

    public function all(string $sql, array $params = []): array
    {
        $this->queries[] = [$sql, $params];
        return $this->reportRows;
    }

    public function one(string $sql, array $params = []): ?array
    {
        $this->queries[] = [$sql, $params];
        $uid = (int) ($params[0] ?? 0);
        return $this->trustRows[$uid] ?? ['votes' => 0, 'agreed' => 0];
    }
}

$fakeDb = new CrowdFakeDb();
$fakeDb->reportRows = [
    ['id' => 10, 'user_id' => 7, 'agree_votes' => 2, 'disagree_votes' => 0],
    ['id' => 11, 'user_id' => 8, 'agree_votes' => 1, 'disagree_votes' => 0],
];
$fakeDb->trustRows = [
    7 => ['votes' => 4, 'agreed' => 4], // trust = 2.00 -> capped 1.50
    8 => ['votes' => 0, 'agreed' => 0], // neutral = 1.00 * 1.15 = 1.15
];

$crowd = new CrowdSignal($fakeDb);
$hostRes = $crowd->checkHost('Mtn-Promo.TOP.');
check('checkHost normalises host and filters approved reports',
    str_contains($fakeDb->queries[0][0], "status = 'approved'")
    && $fakeDb->queries[0][1] === ['host', 'mtn-promo.top']
    && $hostRes['triggered']
    && ($hostRes['signal']['code'] ?? '') === 'REP_CROWD');

$numRes = $crowd->checkNumber('024 123-4567');
check('checkNumber strips spaces/dashes and queries number type',
    $fakeDb->queries[3][1] === ['number', '0241234567']
    && ($numRes['signal']['code'] ?? '') === 'SEND_REPORTED');

$emptyDb = new CrowdFakeDb();
check('empty host returns triggered=false', !$crowd->checkHost('')['triggered']);
$noRowsRes = (new CrowdSignal($emptyDb))->checkHost('clean.com.gh');
check('no approved reports returns clean non-triggered result',
    $noRowsRes['approved_reports'] === 0 && !$noRowsRes['triggered'] && $noRowsRes['signal'] === null);

echo "\nPassed: $passed   Failed: $failed\n";
exit($failed > 0 ? 1 : 0);

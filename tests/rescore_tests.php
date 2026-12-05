<?php
declare(strict_types=1);

// Run with:  php tests/rescore_tests.php
require __DIR__ . '/../engine/rescore.php';

use SafeCedi\Engine;
use SafeCedi\Rescore;
use SafeCedi\Rules;

$passed = 0;
$failed = 0;
function check(string $name, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  ok    $name\n"; }
    else       { $failed++; echo "  FAIL  $name\n"; }
}

final class RescoreFakeDb
{
    public array $submissions = [];
    public array $rules = [];
    public array $verdicts = [];
    public array $signals = [];
    public array $queries = [];
    public int $begun = 0;
    public int $committed = 0;
    public int $rolledBack = 0;
    public bool $failOnSignalInsert = false;
    private int $nextVerdictId = 100;

    public function begin(): void { $this->begun++; }
    public function commit(): void { $this->committed++; }
    public function rollBack(): void { $this->rolledBack++; }

    public function one(string $sql, array $params = []): ?array
    {
        $this->queries[] = [$sql, $params];
        if (str_contains($sql, 'FROM submissions')) {
            $id = (int) ($params[0] ?? 0);
            return $this->submissions[$id] ?? null;
        }
        return null;
    }

    public function all(string $sql, array $params = []): array
    {
        $this->queries[] = [$sql, $params];
        if (str_contains($sql, 'FROM rules')) {
            return $this->rules;
        }
        return [];
    }

    public function run(string $sql, array $params = []): void
    {
        $this->queries[] = [$sql, $params];
        if (str_contains($sql, 'INSERT INTO verdicts')) {
            $this->nextVerdictId++;
            $this->verdicts[] = [
                'id'             => $this->nextVerdictId,
                'submission_id'  => $params[0],
                'score'          => $params[1],
                'band'           => $params[2],
                'engine_version' => $params[3],
            ];
            return;
        }
        if (str_contains($sql, 'INSERT INTO verdict_signals')) {
            if ($this->failOnSignalInsert) {
                throw new RuntimeException('Simulated signal insert error');
            }
            $this->signals[] = [
                'verdict_id'         => $params[0],
                'rule_id'            => $params[1],
                'weight_contributed' => $params[2],
                'matched_text'       => $params[3],
                'match_start'        => $params[4],
                'match_length'       => $params[5],
            ];
        }
    }

    public function lastId(): int
    {
        return $this->nextVerdictId;
    }
}

echo "\n== Re-scoring appends a new verdict row without overwriting the old one ==\n";
$db = new RescoreFakeDb();
$db->submissions[5] = [
    'id'       => 5,
    'raw_text' => 'Urgent! Your SIM will be blocked. Send your PIN now.',
];
// Seed an existing historical Phase 1 verdict row for submission 5.
$db->verdicts[] = [
    'id'             => 1,
    'submission_id'  => 5,
    'score'          => 75.0,
    'band'           => 'dangerous',
    'engine_version' => '0.1.0-phase1',
];
$db->rules = [
    ['id' => 1, 'rule_code' => 'LANG_URGENCY'],
    ['id' => 2, 'rule_code' => 'LANG_SIM_BLOCK'],
    ['id' => 3, 'rule_code' => 'LANG_PIN_REQUEST'],
];

$rescore = new Rescore($db);
$v1 = $rescore->rescoreSubmission(5);
check('initial rescore writes a second verdict row (id=101), keeping old verdict (id=1)',
    count($db->verdicts) === 2
    && $db->verdicts[0]['id'] === 1
    && $db->verdicts[0]['engine_version'] === '0.1.0-phase1'
    && $db->verdicts[1]['id'] === 101
    && $db->verdicts[1]['engine_version'] === Engine::VERSION);
check('rescore commits in one transaction and writes 3 signals',
    $db->begun === 1 && $db->committed === 1 && $db->rolledBack === 0 && count($db->signals) === 3);

echo "\n== Weight change produces a new version and updated score ==\n";
$tweakedRules = Rules::starter();
foreach ($tweakedRules as &$r) {
    if ($r['code'] === 'LANG_PIN_REQUEST') {
        $r['weight'] = 10; // lowered from 35 -> 10
    }
    if ($r['code'] === 'LANG_SIM_BLOCK') {
        $r['weight'] = 10; // lowered from 25 -> 10
    }
}
unset($r);

$v2 = $rescore->rescoreSubmission(5, $tweakedRules, '0.3.1-tuned');
check('re-score after weight change creates a third verdict row with new version and lower score',
    count($db->verdicts) === 3
    && $v2['score'] !== $v1['score']
    && $v2['score'] === 35
    && $v2['band'] === 'Suspicious'
    && $v2['band_slug'] === 'suspicious'
    && $v2['engine_version'] === '0.3.1-tuned');
check('old verdicts remain untouched',
    $db->verdicts[0]['score'] === 75.0 && $db->verdicts[1]['score'] === 75.0 && $db->verdicts[2]['score'] === 35.0);

echo "\n== Error handling, truncation, and rollback ==\n";
$longText = str_repeat('a', 300);
$longRules = [[
    'code'     => 'LANG_URGENCY',
    'category' => 'language',
    'weight'   => 15,
    'active'   => true,
    'pattern'  => '~a{270,}~u',
]];
$db->submissions[6] = ['id' => 6, 'raw_text' => $longText];
$rescore->rescoreSubmission(6, $longRules, '0.3.1-test');
$lastSig = $db->signals[array_key_last($db->signals)];
check('matched_text is truncated to <= 255 characters for VARCHAR(255)',
    mb_strlen((string) $lastSig['matched_text'], 'UTF-8') === 255);

$db->failOnSignalInsert = true;
$threw = false;
try {
    $rescore->rescoreSubmission(5);
} catch (RuntimeException $e) {
    $threw = true;
}
check('signal insert failure rolls back transaction', $threw && $db->rolledBack === 1);

$missingThrew = false;
try {
    $rescore->rescoreSubmission(9999);
} catch (RuntimeException $e) {
    $missingThrew = true;
}
check('missing submission throws RuntimeException cleanly', $missingThrew);

echo "\nPassed: $passed   Failed: $failed\n";
exit($failed > 0 ? 1 : 0);

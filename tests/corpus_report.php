<?php
declare(strict_types=1);

// Run with:  php tests/corpus_report.php [--split=tune] [--threshold=30] [path/to/corpus.csv]
//
// Reads database/corpus.csv (columns: label,text,category,source_type,
// source_url,reported_date,split,notes).
//
// DEFAULT IS --split=tune. Tune rules on 'tune' rows only.
// The 'test' rows give the README's precision/recall, so they must stay unseen
// while you tune. Use --split=test ONCE, at the end, for the final number.

require __DIR__ . '/../engine/Rules.php';
require __DIR__ . '/../engine/Engine.php';

use SafeCedi\Engine;
use SafeCedi\Rules;

$path = __DIR__ . '/../database/corpus.csv';
$threshold = 30;
$split = 'tune';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--split=')) { $split = substr($arg, 8); }
    elseif (str_starts_with($arg, '--threshold=')) { $threshold = (int) substr($arg, 12); }
    else { $path = $arg; }
}

if (!is_file($path)) {
    fwrite(STDERR, "Corpus not found: $path\n");
    exit(1);
}
if ($split === 'test') {
    fwrite(STDERR, "NOTE: you are using the TEST split. Do not tune rules against these results.\n");
}

$rules = Rules::starter();
$tp = $fp = $fn = $tn = 0;
$misses = [];
$perRule = []; // code => [fires on scam, fires on legit]

$fh = fopen($path, 'r');
$header = fgetcsv($fh, 0, ',', '"', '');
$header[0] = ltrim((string) $header[0], "\xEF\xBB\xBF"); // strip a BOM if present
$col = array_flip($header);
foreach (['label', 'text', 'split'] as $need) {
    if (!isset($col[$need])) {
        fwrite(STDERR, "CSV is missing column '$need'. Found: " . implode(',', $header) . "\n");
        exit(1);
    }
}

while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    if (!isset($row[$col['split']]) || trim($row[$col['split']]) !== $split) { continue; }
    $isScam = strtolower(trim($row[$col['label']])) === 'scam';
    $result = Engine::evaluate($row[$col['text']], $rules);
    $flagged = $result['score'] >= $threshold;
    $cat = $row[$col['category'] ?? 0] ?? '';

    foreach ($result['signals'] as $s) {
        $perRule[$s['code']] ??= [0, 0];
        $perRule[$s['code']][$isScam ? 0 : 1]++;
    }

    if ($isScam && $flagged)       { $tp++; }
    elseif (!$isScam && $flagged)  { $fp++; $misses[] = ['FALSE POSITIVE', $result['score'], $cat, $row[$col['text']]]; }
    elseif ($isScam && !$flagged)  { $fn++; $misses[] = ['MISSED SCAM', $result['score'], $cat, $row[$col['text']]]; }
    else                           { $tn++; }
}
fclose($fh);

$precision = ($tp + $fp) > 0 ? $tp / ($tp + $fp) : 0.0;
$recall    = ($tp + $fn) > 0 ? $tp / ($tp + $fn) : 0.0;

printf("Engine %s, split=%s, threshold %d\n", Engine::VERSION, $split, $threshold);
printf("TP=%d  FP=%d  FN=%d  TN=%d\n", $tp, $fp, $fn, $tn);
printf("Precision: %.1f%%   Recall: %.1f%%\n\n", $precision * 100, $recall * 100);

echo "Rule fire counts (on scam rows / on legit rows):\n";
ksort($perRule);
foreach ($perRule as $code => [$onScam, $onLegit]) {
    printf("  %-24s scam=%-3d legit=%d\n", $code, $onScam, $onLegit);
}
echo "\n";
foreach ($misses as [$kind, $score, $cat, $text]) {
    printf("[%s] score=%d  (%s)  %s\n", $kind, $score, $cat, mb_substr($text, 0, 110));
}

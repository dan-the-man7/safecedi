<?php
declare(strict_types=1);

/** Owner: M3. The entry point the app calls (docs/integration-contract.md). */

require_once __DIR__ . '/rules.php';
require_once __DIR__ . '/engine.php';

use SafeCedi\Engine;
use SafeCedi\Rules;

/**
 * Map a 0..100 risk score to one of the four user-facing bands.
 * Justified from the tune split in docs/m3-thresholds.md:
 *   - 0..14  Looks Safe  (routine balance / USSD notices sit at 0..5)
 *   - 15..29 Unclear     (single weak/ambiguous clue; max legit tune = 15)
 *   - 30..59 Suspicious  (multiple medium clues; min scam tune = 40)
 *   - 60+    Dangerous   (corroborated high-risk signals; 0 legit rows here)
 */
function score_band(int $score): string
{
    return match (true) {
        $score >= 60 => 'Dangerous',
        $score >= 30 => 'Suspicious',
        $score >= 15 => 'Unclear',
        default      => 'Looks Safe',
    };
}

/** Database ENUM slug matching verdicts.band. */
function band_slug(string $band): string
{
    return match ($band) {
        'Dangerous'  => 'dangerous',
        'Suspicious' => 'suspicious',
        'Unclear'    => 'unclear',
        default      => 'looks_safe',
    };
}

function evaluate(string $text): array
{
    $r = Engine::evaluate($text, Rules::starter());
    $r['band'] = score_band($r['score']);
    $r['band_slug'] = band_slug($r['band']);
    foreach ($r['signals'] as &$s) {
        $s['rule']  = $s['code'];
        $s['match'] = $s['snippet'];
    }
    unset($s);
    return $r;
}
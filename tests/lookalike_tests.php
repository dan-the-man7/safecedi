<?php
declare(strict_types=1);

// Run with:  php tests/lookalike_tests.php
require __DIR__ . '/../engine/lookalike.php';

use SafeCedi\Brands;
use SafeCedi\Lookalike;

$passed = 0;
$failed = 0;
function check(string $name, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  ok    $name\n"; }
    else       { $failed++; echo "  FAIL  $name\n"; }
}

echo "\n== Official domains are never flagged ==\n";
foreach (['mtn.com.gh', 'www.mtn.com.gh', 'my.mtn.com.gh', 'telecel.com.gh', 'ecg.com.gh', 'gcb.com.gh', 'ghanapost.com.gh'] as $host) {
    check("$host allowed", Lookalike::check($host) === null);
}

echo "\n== Brand-combo domains caught ==\n";
$combos = [
    'mtn-promo.top'            => 'mtn',
    'momo-restore-gh.xyz'      => 'momo',
    'verify-gcb.click'         => 'gcb',
    'telecel-bonus.online'     => 'telecel',
    'ecg-meter-pay.xyz'        => 'ecg',
    'login.mtn.evil-site.top'  => 'mtn',
    'myghanapost.top'          => 'ghanapost',
];
foreach ($combos as $host => $expectedBrand) {
    $hit = Lookalike::check($host);
    check("$host -> $expectedBrand", $hit !== null && $hit['brand'] === $expectedBrand);
}

echo "\n== Homoglyph folding & IDN spoofing ==\n";
check('fold() maps digits and digraphs', Lookalike::fold('rntn0') === 'mtno');
check('fold() maps Cyrillic lookalikes', Lookalike::fold("mt\u{043F}") === 'mtn');
check('m7n-verify.top caught via digit homoglyph', (Lookalike::check('m7n-verify.top')['brand'] ?? null) === 'mtn');
check('rntn.com.gh caught via rn->m digraph', (Lookalike::check('rntn.com.gh')['brand'] ?? null) === 'mtn');
check('m0m0-pay.top caught via 0->o', (Lookalike::check('m0m0-pay.top')['brand'] ?? null) === 'momo');
check('te1ece1.com.gh caught via 1->l', (Lookalike::check('te1ece1.com.gh')['brand'] ?? null) === 'telecel');
check('f1de1ity.com.gh caught via 1->i/l', (Lookalike::check('f1de1ity.com.gh')['brand'] ?? null) === 'fidelity');

if (function_exists('idn_to_ascii')) {
    $cyrillicMtn = idn_to_ascii("mt\u{043F}.com.gh", IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
    check('punycode Cyrillic mtп.com.gh caught', is_string($cyrillicMtn) && (Lookalike::check($cyrillicMtn)['brand'] ?? null) === 'mtn');
    $cyrillicGcb = idn_to_ascii("g\u{0441}b.com.gh", IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
    check('punycode Cyrillic gсb.com.gh caught', is_string($cyrillicGcb) && (Lookalike::check($cyrillicGcb)['brand'] ?? null) === 'gcb');
} else {
    echo "  skip  intl idn_to_ascii not enabled\n";
}

echo "\n== Typosquatting via edit distance ==\n";
$typos = [
    'telecl.com.gh'     => 'telecel',
    'telecell.top'      => 'telecel',
    'ghanapst.top'      => 'ghanapost',
    'ecobnak.com'       => 'ecobank',
    'vodafoen.com.gh'   => 'vodafone',
    'stanbc.com.gh'     => 'stanbic',
    'momoa.top'         => 'momo',
];
foreach ($typos as $host => $expectedBrand) {
    $hit = Lookalike::check($host);
    check("$host -> $expectedBrand (typosquat)", $hit !== null && $hit['brand'] === $expectedBrand);
}

echo "\n== Non-brand words and edge cases must NOT false-positive ==\n";
foreach (['man.com', 'cab.com', 'egg.com', 'era.org', 'example.com', 'google.com', '127.0.0.1', ''] as $safe) {
    check("safe host '$safe' not flagged", Lookalike::check($safe) === null);
}
check('Brands::isOfficialHost handles subdomains', Brands::isOfficialHost('portal.gcb.com.gh'));
check('Brands::isOfficialHost rejects lookalike suffix', !Brands::isOfficialHost('evil-gcb.com.gh'));

echo "\nPassed: $passed   Failed: $failed\n";
exit($failed > 0 ? 1 : 0);

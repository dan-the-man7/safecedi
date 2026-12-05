<?php
declare(strict_types=1);

// Run with:  php tests/link_rules_tests.php
require __DIR__ . '/../engine/url_extractor.php';
require __DIR__ . '/../engine/link_rules.php';

use SafeCedi\LinkRules;
use SafeCedi\UrlExtractor;

$passed = 0;
$failed = 0;
function check(string $name, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  ok    $name\n"; }
    else       { $failed++; echo "  FAIL  $name\n"; }
}
function linkCodes(string $text): array
{
    $links = UrlExtractor::extract($text);
    $all = [];
    foreach ($links as $l) {
        foreach (LinkRules::analyse($l) as $s) {
            $all[] = $s['code'];
        }
    }
    return array_values(array_unique($all));
}

echo "\n== Catalog structure ==\n";
check('at least 13 link heuristics defined', count(LinkRules::CATALOG) >= 13);
$allValidMeta = true;
foreach (LinkRules::CATALOG as $code => $meta) {
    if (strlen($code) > 32 || !isset($meta['category'], $meta['weight'], $meta['description'])) {
        $allValidMeta = false;
    }
}
check('every catalog entry has valid code length <= 32 and metadata', $allValidMeta);

echo "\n== splitHost() ==\n";
$s1 = LinkRules::splitHost('www.mtn.com.gh');
check('splitHost handles .com.gh registrable', $s1['registrable'] === 'mtn.com.gh' && $s1['tld'] === 'com.gh' && $s1['subdomains'] === ['www']);
$s2 = LinkRules::splitHost('a.b.evil.top');
check('splitHost handles nested subdomains', $s2['registrable'] === 'evil.top' && $s2['subdomains'] === ['a', 'b'] && $s2['domain'] === 'evil');
$s3 = LinkRules::splitHost('192.168.1.1');
check('splitHost keeps IP intact', $s3['registrable'] === '192.168.1.1' && $s3['tld'] === '');

echo "\n== Each link heuristic fires on its target pattern ==\n";
$cases = [
    'LINK_IP_HOST'       => 'Visit http://198.51.100.10/login now',
    'LINK_PUNYCODE'      => 'Check https://xn--mtn-promo-8za.com/offer',
    'LINK_LOOKALIKE'     => 'Restore at https://mtn-promo.com/bonus',
    'LINK_USERINFO'      => 'Open https://mtn.com.gh@evil.com/login',
    'LINK_OBFUSCATED'    => 'Go to hxxp://evil[.]com/verify',
    'LINK_NON_STD_PORT'  => 'Connect to https://evil.com:8443/pay',
    'LINK_SHORTENER'     => 'Click bit.ly/ghcard-link',
    'LINK_RISKY_TLD'     => 'Track at https://ghpost-redelivery.top/track',
    'LINK_SUBDOMAINS'    => 'Open https://mtn.momo.verify.evil.com/form',
    'LINK_CRED_PATH'     => 'Sign in at https://example.com/verify?id=1',
    'LINK_BRAND_PATH'    => 'Claim at https://example.com/momo/reward',
    'LINK_HYPHEN_HOST'   => 'Pay at https://traffitech-gh-pay.com/fine',
    'LINK_INSECURE_HTTP' => 'Open http://example.com/page',
];
foreach ($cases as $code => $text) {
    check("$code fires", in_array($code, linkCodes($text), true));
}

echo "\n== Legitimate links stay quiet or low ==\n";
check('official https://mtn.com.gh emits zero signals', linkCodes('Visit https://mtn.com.gh for info') === []);
check('official www.gcb.com.gh/personal emits zero signals', linkCodes('Visit www.gcb.com.gh/personal') === []);
check('official portal.ecg.com.gh emits zero signals', linkCodes('See https://portal.ecg.com.gh/app') === []);
check('bare official mtn.com.gh does not trigger LINK_INSECURE_HTTP', !in_array('LINK_INSECURE_HTTP', linkCodes('Visit mtn.com.gh'), true));
check('LINK_BRAND_PATH does not double-fire when LINK_LOOKALIKE already matched',
    !in_array('LINK_BRAND_PATH', linkCodes('https://mtn-promo.top/mtn/claim'), true));

echo "\n== Offsets and metadata preserved ==\n";
$msg = 'Open hxxp://evil[.]top/login now';
$links = UrlExtractor::extract($msg);
$sigs = LinkRules::analyse($links[0]);
check('signal snippet matches raw extracted link', $sigs[0]['snippet'] === 'hxxp://evil[.]top/login');
check('signal offsets align to original text', mb_substr($msg, $sigs[0]['start'], $sigs[0]['length']) === $sigs[0]['snippet']);

echo "\nPassed: $passed   Failed: $failed\n";
exit($failed > 0 ? 1 : 0);

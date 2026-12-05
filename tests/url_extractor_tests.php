<?php
declare(strict_types=1);

// Run with:  php tests/url_extractor_tests.php
require __DIR__ . '/../engine/url_extractor.php';

use SafeCedi\UrlExtractor;

$passed = 0;
$failed = 0;
function check(string $name, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  ok    $name\n"; }
    else       { $failed++; echo "  FAIL  $name\n"; }
}
/** first extracted link, or null */
function first(string $text): ?array
{
    return UrlExtractor::extract($text)[0] ?? null;
}
function none(string $text): bool
{
    return UrlExtractor::extract($text) === [];
}

$hasIntl = function_exists('idn_to_ascii');

echo "\n== Finds links in the common shapes ==\n";
$r = first('Pay now at https://ghpost-redelivery.top/track?id=7 today');
check('scheme link: host', $r !== null && $r['host'] === 'ghpost-redelivery.top');
check('scheme link: path + query kept', $r !== null && $r['path'] === '/track?id=7');
check('scheme link: scheme recorded', $r !== null && $r['scheme'] === 'https');
$r = first('Visit www.example.com/promo for details');
check('www link', $r !== null && $r['host'] === 'www.example.com' && $r['path'] === '/promo');
check('www link gets assumed http://', $r !== null && $r['url'] === 'http://www.example.com/promo' && $r['scheme'] === null);
$r = first('Complete KYC at bit.ly/ghcard-link or it will be frozen.');
check('bare shortener with path', $r !== null && $r['host'] === 'bit.ly' && $r['path'] === '/ghcard-link');
$r = first('Claim at mtn-bonus.top now');
check('bare risky-TLD domain, no path', $r !== null && $r['host'] === 'mtn-bonus.top');
$r = first('See mtn.com.gh/promo');
check('multi-part TLD (com.gh)', $r !== null && $r['host'] === 'mtn.com.gh');
$r = first('Go to example.co.uk/x');
check('example.co.uk', $r !== null && $r['host'] === 'example.co.uk');
$r = first('Try t.co/AbC123 quickly');
check('weak TLD (.co) accepted with a path', $r !== null && $r['host'] === 't.co');

echo "\n== Trailing punctuation ==\n";
$r = first('(see link.com/x).');
check('"(see link.com/x)." -> path /x', $r !== null && $r['host'] === 'link.com' && $r['path'] === '/x');
$r = first('Visit example.com.');
check('sentence-ending dot removed', $r !== null && $r['host'] === 'example.com' && $r['raw'] === 'example.com');
$r = first('Open https://a.example.com/x, then reply');
check('trailing comma removed', $r !== null && $r['raw'] === 'https://a.example.com/x');
$r = first('Click "https://a.example.com/x"!');
check('quotes and ! removed', $r !== null && $r['raw'] === 'https://a.example.com/x');
$r = first("Click \u{201C}https://a.example.com/x\u{201D}.");
check('curly quotes removed', $r !== null && $r['raw'] === 'https://a.example.com/x');
$r = first('Read https://en.wikipedia.org/wiki/Foo_(bar) now');
check('balanced bracket inside a link is kept', $r !== null && $r['path'] === '/wiki/Foo_(bar)');

echo "\n== Obfuscation ==\n";
$r = first('Go to example[.]com now');
check('example[.]com', $r !== null && $r['host'] === 'example.com' && $r['obfuscated'] === true);
$r = first('hxxp://evil[.]com/login');
check('hxxp://evil[.]com/login', $r !== null && $r['host'] === 'evil.com' && $r['url'] === 'http://evil.com/login' && $r['scheme'] === 'http');
$r = first('hXXps://evil(.)com/a');
check('hXXps and (.)', $r !== null && $r['url'] === 'https://evil.com/a');
$r = first('open evil (dot) com/login please');
check('"evil (dot) com/login"', $r !== null && $r['host'] === 'evil.com' && $r['path'] === '/login');
$r = first("Visit example\u{FF0E}com/login");
check('fullwidth dot', $r !== null && $r['host'] === 'example.com');
$r = first('https://plain.example.com/x');
check('normal link is not marked obfuscated', $r !== null && $r['obfuscated'] === false);

echo "\n== Normalisation ==\n";
$r = first('HTTP://EXAMPLE.COM/Path/CaseKept');
check('host lowercased, path case preserved', $r !== null && $r['host'] === 'example.com' && $r['path'] === '/Path/CaseKept');
check('scheme lowercased', $r !== null && $r['scheme'] === 'http');
$r = first('https://example.com:443/x');
check('default port dropped', $r !== null && $r['port'] === null && $r['url'] === 'https://example.com/x');
$r = first('http://example.com:8080/x');
check('non-default port kept', $r !== null && $r['port'] === 8080 && $r['url'] === 'http://example.com:8080/x');
$r = first('http://mtn.com@evil.top/login');
check('userinfo trick: real host is evil.top', $r !== null && $r['host'] === 'evil.top' && $r['userinfo'] === 'mtn.com');
$r = first('http://192.168.1.1/admin');
check('IP literal host flagged ip_like', $r !== null && $r['host'] === '192.168.1.1' && $r['ip_like'] === true);
$r = first('http://2130706433/');
check('decimal-number host flagged ip_like', $r !== null && $r['ip_like'] === true);
$r = first('http://0x7f.0.0.1/');
check('hex-style host flagged ip_like', $r !== null && $r['ip_like'] === true);
$r = first('http://[::1]:80/x');
check('IPv6 literal', $r !== null && $r['host'] === '::1' && $r['ip_like'] === true);
$r = first('https://xn--mtn-bonus-9ya.com/x');
check('punycode host flagged is_idn', $r !== null && $r['is_idn'] === true && $r['host'] === 'xn--mtn-bonus-9ya.com');
if ($hasIntl) {
    $r = first("https://mtn-b\u{00F3}nus.com/x");
    check('Unicode host converted to punycode (intl)', $r !== null && $r['is_idn'] === true
        && str_starts_with($r['host'], 'xn--') && $r['host_unicode'] === "mtn-b\u{00F3}nus.com");
} else {
    echo "  skip  Unicode host conversion (PHP intl extension not installed)\n";
}

echo "\n== Things that must NOT be extracted ==\n";
check('"Ref: 12345.67"', none('Ref: 12345.67'));
check('"GHS 20.00 only"', none('Pay GHS 20.00 only'));
check('"Mr.Mensah called"', none('Mr.Mensah called you'));
check('"e.g. this"', none('Use something e.g. this one'));
check('email address', none('Contact kwame@gmail.com for help'));
check('weak TLD without path: "send.to"', none('Please send.to everyone'));
check('plain sentence', none('Your parcel is out for delivery today.'));
check('empty string', none(''));
check('phone number', none('Call 0241234567 now'));
check('version number "v1.2.3"', none('Update to v1.2.3 now'));

echo "\n== Multiple links, order, duplicates ==\n";
$list = UrlExtractor::extract('First bit.ly/aaa then https://x.example.com/b and again bit.ly/aaa');
check('two unique links (duplicate dropped)', count($list) === 2);
check('in order of appearance', count($list) === 2 && $list[0]['host'] === 'bit.ly' && $list[1]['host'] === 'x.example.com');

echo "\n== Offsets (for highlighting in the evidence panel) ==\n";
$text = 'Pay at https://ghpost-redelivery.top/track.';
$r = first($text);
check('start/length point at raw text', $r !== null && mb_substr($text, $r['start'], $r['length']) === $r['raw']);
$text = "Ama\u{2019}s \u{20B5}50 due: bit.ly/xyz123 now";
$r = first($text);
check('offsets correct after multibyte characters', $r !== null && mb_substr($text, $r['start'], $r['length']) === $r['raw'] && $r['host'] === 'bit.ly');
$text = 'x evil (dot) com/login y';
$r = first($text);
check('offsets correct for obfuscated link', $r !== null && mb_substr($text, $r['start'], $r['length']) === $r['raw']);

echo "\n== Robustness ==\n";
$many = implode(' ', array_map(fn($i) => "https://h$i.example.com/p", range(1, 60)));
check('capped at 20 links', count(urlExtractor::extract($many)) === urlExtractor::MAX_URLS);
check('invalid UTF-8 does not crash', is_array(urlExtractor::extract("bad \xB1\x31 bytes bit.ly/abc")));
$t0 = microtime(true);
urlExtractor::extract(str_repeat('a.', 2500));
urlExtractor::extract(str_repeat('a', 5000));
urlExtractor::extract(str_repeat('a-', 2500));
urlExtractor::extract(str_repeat('http://', 700));
check('hostile input is fast (< 1 second)', (microtime(true) - $t0) < 1.0);
check('very long input is truncated, not fatal', is_array(urlExtractor::extract(str_repeat('a ', 50000) . 'bit.ly/x')));
check('invalid host dropped (label starts with hyphen)', none('http://-bad.example.com/'));
check('scheme with no host dropped', none('http:// and more'));

echo "\n";
echo "Passed: $passed   Failed: $failed\n";
exit($failed === 0 ? 0 : 1);

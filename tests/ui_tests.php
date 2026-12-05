<?php
declare(strict_types=1);

// Tests for the display helpers in includes/ui.php (owner: M4).
// Run with:  php tests/ui_tests.php
require __DIR__ . '/../includes/security.php';   // e(), the escaping the pages use
require __DIR__ . '/../includes/ui.php';
require __DIR__ . '/../engine/evaluate.php';

$passed = 0;
$failed = 0;
function check(string $name, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  ok    $name\n"; }
    else       { $failed++; echo "  FAIL  $name\n"; }
}

/** Join the pieces back together, the way check.php prints them. */
function render(array $pieces): string
{
    $html = '';
    foreach ($pieces as $p) {
        $html .= $p['sig'] === null ? e($p['text']) : '<mark data-sig="' . $p['sig'] . '">' . e($p['text']) . '</mark>';
    }
    return $html;
}

echo "\n== band_ui ==\n";
check('engine form "Looks Safe" maps to safe', band_ui('Looks Safe')['slug'] === 'safe');
check('database form "looks_safe" maps to safe', band_ui('looks_safe')['slug'] === 'safe');
check('"Dangerous" maps to dangerous', band_ui('Dangerous')['slug'] === 'dangerous');
check('null falls back to unclear', band_ui(null)['slug'] === 'unclear');
check('nonsense falls back to unclear', band_ui('<script>')['slug'] === 'unclear');

echo "\n== rule_explanation ==\n";
check('known rule has a plain label', rule_explanation('LANG_PIN_REQUEST')['label'] === 'Asks for your PIN or code');
check('unknown rule still shows, by its code', rule_explanation('NEW_RULE')['label'] === 'NEW_RULE');

echo "\n== evidence_segments ==\n";
$text = 'Hello. Send your PIN now.';
$signals = [['code' => 'X', 'weight' => 35, 'start' => 7, 'length' => 13]];
$pieces = evidence_segments($text, $signals);
check('three pieces: before, mark, after', count($pieces) === 3);
check('the marked piece is the matched phrase', $pieces[1]['text'] === 'Send your PIN' && $pieces[1]['sig'] === 0);
check('pieces join back to the original text', implode('', array_column($pieces, 'text')) === $text);

$overlap = [
    ['code' => 'LOW',  'weight' => 15, 'start' => 0, 'length' => 10],
    ['code' => 'HIGH', 'weight' => 35, 'start' => 5, 'length' => 10],
];
$pieces = evidence_segments('abcdefghijklmnopqrst', $overlap);
check('overlap: the heavier signal owns the shared characters', $pieces[1]['text'] === 'fghijklmno' && $pieces[1]['sig'] === 1);
check('overlap: the lighter signal keeps the rest', $pieces[0]['text'] === 'abcde' && $pieces[0]['sig'] === 0);

$pieces = evidence_segments('short', [['code' => 'X', 'weight' => 10, 'start' => 3, 'length' => 99]]);
check('a length past the end is cut at the end', implode('', array_column($pieces, 'text')) === 'short');

$pieces = evidence_segments('Ɛyɛ MoMo PIN: send', [['code' => 'X', 'weight' => 10, 'start' => 4, 'length' => 4]]);
check('offsets count characters, not bytes (Twi letters)', $pieces[1]['text'] === 'MoMo');

$pieces = evidence_segments('no signals here', [['code' => 'SENDER', 'weight' => 18]]);
check('a signal with no position marks nothing', count($pieces) === 1 && $pieces[0]['sig'] === null);

echo "\n== evidence panel is safe against hostile messages ==\n";
$hostile = 'Send your PIN <script>alert(1)</script> to <img src=x onerror=alert(2)>';
$result = evaluate($hostile);
$html = render(evidence_segments($hostile, order_signals($result['signals'])));
check('the engine still finds the PIN request', in_array('LANG_PIN_REQUEST', array_column($result['signals'], 'code'), true));
check('no live <script> tag reaches the page', !str_contains($html, '<script>'));
check('no live <img> tag reaches the page', !str_contains($html, '<img'));
check('the script text is shown escaped', str_contains($html, '&lt;script&gt;'));

echo "\n== order_signals ==\n";
$ordered = order_signals([
    ['code' => 'B', 'weight' => 10, 'start' => 20, 'length' => 2],
    ['code' => 'SENDER', 'weight' => 18],
    ['code' => 'A', 'weight' => 10, 'start' => 3, 'length' => 2],
]);
check('reading order, signals without a position last', array_column($ordered, 'code') === ['A', 'B', 'SENDER']);

echo "\n== time_ago ==\n";
$now = strtotime('2026-12-04 12:00:00');
check('seconds ago is "just now"', time_ago('2026-12-04 11:59:30', $now) === 'just now');
check('one hour', time_ago('2026-12-04 11:00:00', $now) === '1 hour ago');
check('three days', time_ago('2026-12-01 12:00:00', $now) === '3 days ago');
check('older than a week shows the date', time_ago('2026-11-01 12:00:00', $now) === '1 Nov 2026');

echo "\n== mask_contact_details ==\n";
check('local number hidden, network prefix kept', mask_contact_details('Call 0241234567 now') === 'Call 024 XXX XXXX now');
check('spaced number', mask_contact_details('Send to 024 123 4567.') === 'Send to 024 XXX XXXX.');
check('+233 number', mask_contact_details('WhatsApp +233 55 123 4567') === 'WhatsApp 055 XXX XXXX');
check('233 without plus', mask_contact_details('233201234567') === '020 XXX XXXX');
check('email hidden', mask_contact_details('mail ama.mensah@gmail.com today') === 'mail [email hidden] today');
check('USSD code untouched', mask_contact_details('Dial *170# or *713*55*0241234567#') === 'Dial *170# or *713*55*0241234567#');
check('money amounts untouched', mask_contact_details('GHS 1,500.00 and GHS 450') === 'GHS 1,500.00 and GHS 450');
check('a long transaction ID is not a phone number', mask_contact_details('ID: 64892031751') === 'ID: 64892031751');

echo "\n";
echo "Passed: $passed   Failed: $failed\n";
exit($failed === 0 ? 0 : 1);

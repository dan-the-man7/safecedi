<?php
/**
 * Display helpers  (owner: M4, UI)
 *
 * Small pure functions the pages share: how a band is named and coloured,
 * what each rule means in plain words, and how the evidence panel cuts the
 * message into highlighted pieces. Nothing here touches the database, so
 * every function can be tested on its own (tests/ui_tests.php).
 */
declare(strict_types=1);


/**
 * One place that knows the four bands.
 *
 * The engine says 'Looks Safe', the verdicts column says 'looks_safe'.
 * Both arrive here, and the page gets back a CSS slug, the words to show
 * and one sentence telling the reader what to do next. Anything unknown is
 * treated as 'unclear', the same choice M2 made in band_to_column().
 *
 * @return array{slug:string,label:string,advice:string}
 */
function band_ui(?string $band): array
{
    $key = strtolower(str_replace([' ', '-'], '_', trim((string) $band)));

    return match ($key) {
        'looks_safe', 'safe' => [
            'slug'   => 'safe',
            'label'  => 'Looks safe',
            'advice' => 'Nothing here matched a known scam pattern. That is not a promise: if it asks for money or your PIN, call your provider on its official number first.',
        ],
        'suspicious' => [
            'slug'   => 'suspicious',
            'label'  => 'Suspicious',
            'advice' => 'This has the marks of a scam. Do not reply, do not tap any link and do not dial any code in it.',
        ],
        'dangerous' => [
            'slug'   => 'dangerous',
            'label'  => 'Dangerous',
            'advice' => 'This is written the way MoMo scams are written. Do not reply, never share your PIN, and warn others by reporting the number.',
        ],
        default => [
            'slug'   => 'unclear',
            'label'  => 'Unclear',
            'advice' => 'A few warning signs, not enough to call it. Check with the sender another way before you act on it.',
        ],
    };
}


/**
 * Plain-English meaning of each rule.
 *
 *   label - the row title in the "why" list
 *   note  - two to four words, hand-written above the phrase in the message
 *   why   - one sentence a worried reader can act on
 *
 * Rules missing from this list (a new rule M3 adds later) still show: they
 * fall back to their code, so the evidence panel never hides a signal just
 * because nobody has written its explanation yet.
 *
 * @return array{label:string,note:string,why:string}
 */
function rule_explanation(string $code): array
{
    static $rules = [
        'LANG_URGENCY' => ['Rushes you to act', 'rushing you',
            'Scammers set a short deadline so you act before you think or ask anyone.'],
        'LANG_SIM_BLOCK' => ['Threatens to block your SIM or wallet', 'threat to block',
            'Networks do not warn you of a block by SMS and then ask you to fix it on the spot.'],
        'LANG_PIN_REQUEST' => ['Asks for your PIN or code', 'asks for your PIN',
            'MTN, Telecel and banks never ask for your PIN, OTP or password. Anyone who does is stealing it.'],
        'LANG_DIAL_CODE' => ['Tells you to dial a code', 'dial code trick',
            'Dialling a code someone sent you can approve a payment out of your own wallet.'],
        'LANG_MISTAKEN_TRANSFER' => ['The “wrong transfer” story', 'wrong transfer story',
            'A stranger who "sent money by mistake" wants you to send real money back before theirs is reversed.'],
        'LANG_PRIZE' => ['Says you have won something', 'too-good prize',
            'You cannot win a promo you never entered. The prize is the bait.'],
        'LANG_AUTHORITY' => ['Pretends to be an official', 'claims to be official',
            'Real officials do not message from personal numbers. Call the official line to check.'],
        'LANG_ACCOUNT_UPDATE' => ['Demands an account update', 'fake account update',
            'Updates to your SIM or MoMo registration happen at an official shop, not over SMS.'],
        'LANG_CLICK_CTA' => ['Pushes you onto a link', 'pushes a link',
            'The link is the trap. Type the official address yourself instead.'],
        'LANG_ADVANCE_FEE' => ['Asks for a fee before paying you', 'pay first, get later',
            'A payout that needs a fee first is not a payout.'],
        'LANG_THREAT_DEADLINE' => ['Threatens what happens if you wait', 'threat if you wait',
            'An "or else" deadline is pressure, not information. A real company gives you time to check.'],
        'LANG_OFFICIAL_FINE' => ['Claims you owe a fine', 'fake fine',
            'Police and courts do not collect fines by SMS or MoMo. Check at an official office.'],
        'LANG_PIN_ENTRY' => ['Tells you to enter your PIN', 'enter your PIN',
            'Entering your PIN on a prompt someone else started approves a payment out of your wallet.'],
        'LANG_CODE_RELAY' => ['Asks you to pass on a code', 'pass on a code',
            'A code sent to your phone is a key to your account. Whoever asks you to read it out wants that key.'],
        'LANG_DIAL_INSTRUCTION' => ['Tells you to dial and approve', 'dial and approve',
            'Dialling a code and approving the prompt can send money out of your own wallet.'],
        'LANG_PAY_TO_PERSON' => ['Asks you to pay a personal number', 'pay a person',
            'Official payments go to a company account, not to someone’s own MoMo number.'],
        'LANG_FAMILY_EMERGENCY' => ['A relative in trouble on a new number', 'new number story',
            'Call the person on the number you already have before you send anything.'],
        'LANG_INVESTMENT' => ['Promises guaranteed returns', 'guaranteed returns',
            'No real investment can promise to double your money. Guaranteed profit is the hook.'],
        'LANG_JOB_OFFER' => ['A job you did not apply for', 'surprise job offer',
            'Real employers do not hire by text and never ask you to pay to start.'],
        'LANG_LOAN_OFFER' => ['A loan you did not ask for', 'surprise loan',
            'An instant loan with no checks usually ends with a "fee" you pay first.'],
        'SEND_PERSONAL' => ['Personal number posing as a shortcode', 'not a real shortcode',
            'Official messages come from short codes, not ordinary 10-digit numbers.'],
        'SEND_REPORTED' => ['The number has been reported before', 'reported before',
            'Other people have already reported this number as a scam.'],
        'SEND_FOREIGN' => ['Foreign number for a local service', 'foreign number',
            'A Ghanaian network would not text you from abroad.'],
        'SEND_SHORTCODE_CLAIM' => ['Claims to be an official shortcode', 'claims a shortcode',
            'Saying it is official does not make it so. Check the sender.'],
        'LINK_SHORTENER' => ['Link hides where it really goes', 'hidden link',
            'A shortened link hides the real address until it is too late.'],
        'LINK_IP_HOST' => ['Link is a bare number, not a name', 'bare IP link',
            'Real services use their own name in the address, never a raw number.'],
        'LINK_PUNYCODE' => ['Link uses look-alike letters', 'look-alike letters',
            'Letters from other alphabets can make a fake address look real.'],
        'LINK_SUBDOMAINS' => ['Link is padded with extra names', 'padded address',
            'Extra pieces in front of an address are a way to hide the real site.'],
        'LINK_RISKY_TLD' => ['Link ends in a throwaway domain', 'throwaway domain',
            'This kind of ending is cheap and popular with short-lived scam sites.'],
        'LINK_CRED_PATH' => ['Link looks like a login trap', 'login trap',
            'The address is shaped like a page that collects passwords.'],
        'LINK_LOOKALIKE' => ['Link imitates a real brand', 'imitates a brand',
            'The address is one or two letters away from a real company name.'],
        'LINK_ACTION' => ['Tells you to act on a link', 'act on this link',
            'Paying, logging in or "verifying" through a link in a text is how accounts get taken.'],
        'LINK_USERINFO' => ['Link hides its real address behind an @', 'hidden real address',
            'Everything before the @ in a link is decoration. The real site comes after it.'],
        'LINK_OBFUSCATED' => ['Link is written to dodge filters', 'disguised link',
            'Writing a link as [.] or hxxp is a trick to get past spam filters.'],
        'LINK_NON_STD_PORT' => ['Link uses an unusual port', 'unusual port',
            'Real sites do not need a number after their name. Scam servers often do.'],
        'LINK_BRAND_PATH' => ['A brand name on someone else’s site', 'borrowed brand name',
            'The brand name is in the path, but the site itself belongs to someone else.'],
        'LINK_HYPHEN_HOST' => ['Link address is strung together with hyphens', 'hyphenated address',
            'Names like brand-verify-gh are made up to look official. Real companies use their own name.'],
        'LINK_INSECURE_HTTP' => ['Link is not secure', 'not secure',
            'An http:// link sends what you type in the open. Real payment pages use https.'],
        'LINK_REDIRECT_CHAIN' => ['Link bounces through several redirects', 'many redirects',
            'Real sites link straight to the page. Hopping through several addresses is how scammers hide the last one.'],
        'LINK_REDIRECT_CROSS_DOMAIN' => ['Link ends up on a different site', 'goes elsewhere',
            'The address you can see is not where you land. The page that opens belongs to someone else.'],
        'LINK_REDIRECT_REFUSED' => ['Link points at a blocked address', 'blocked address',
            'Following the link led to a private or unsafe address, so SafeCedi refused to open it.'],
        'REP_SAFEBROWSING' => ['Google has flagged this site', 'flagged by Google',
            'Google Safe Browsing lists this site as dangerous.'],
        'REP_CROWD' => ['Reported by trusted users', 'reported by users',
            'More than one trusted reporter has flagged this.'],
        'REP_UNREACHABLE' => ['The site could not be reached', 'site unreachable',
            'We could not check the site, so it is unclear, not safe.'],
        'REP_ALLOWLIST' => ['On the trusted list', 'trusted site',
            'This site is on our allowlist, with a written reason.'],
    ];

    if (isset($rules[$code])) {
        [$label, $note, $why] = $rules[$code];
        return ['label' => $label, 'note' => $note, 'why' => $why];
    }

    return ['label' => $code, 'note' => strtolower($code), 'why' => 'A rule matched this part of the message.'];
}


/**
 * One plain sentence about where a link went when SafeCedi followed it.
 * $res is one RedirectResolver::resolve() result (M3, engine/redirect_resolver.php).
 */
function link_trail_note(array $res): string
{
    $hops  = $res['hops'] ?? [];
    $last  = $hops === [] ? [] : $hops[count($hops) - 1];
    $first = (string) ($res['initial_host'] ?? '');
    $final = (string) ($res['final_host'] ?? '');
    $redirects = max(0, count($hops) - 1);

    if (!empty($res['refused'])) {
        $why = match ((string) ($res['error'] ?? '')) {
            'blocked_address'      => 'it points to a private or internal address',
            'scheme_not_allowed'   => 'it is not a normal web link',
            'port_not_allowed'     => 'it uses an unusual port',
            'userinfo_not_allowed' => 'it hides the real address behind an @ sign',
            'numeric_host_form'    => 'the address is written as a number',
            'unresolvable'         => 'its address could not be found',
            default                => 'the address is broken',
        };
        $where = count($hops) > 1 ? 'Redirects to ' . (($last['host'] ?? '') ?: 'another address') . ', which' : 'This link';
        return $where . ' was not opened because ' . $why . '.';
    }
    if (!empty($res['loop'])) {
        return 'Goes round in a loop of redirects.';
    }
    if (!empty($res['truncated'])) {
        return 'Stopped after ' . count($hops) . ' redirects. It was heading to ' . ($final ?: 'another site') . '.';
    }
    if (!empty($res['unreachable'])) {
        return ($res['error'] ?? '') === 'time_budget' || ($res['error'] ?? '') === 'timeout'
            ? 'Ran out of time following this link.'
            : 'Could not reach ' . ($final ?: $first ?: 'this site') . '.';
    }
    if ($redirects === 0 || $final === $first) {
        return 'Opens ' . $final . ' directly, with no redirects.';
    }
    return 'Redirects ' . plural($redirects, 'time') . ' and ends at ' . $final . '.';
}


/**
 * One plain sentence about what Google Safe Browsing said about a link's
 * final site. $rep is one Reputation::checkHost() result (M3).
 */
function safe_browsing_note(array $rep): string
{
    $host = (string) ($rep['host'] ?? 'this site');
    return match ((string) ($rep['status'] ?? '')) {
        'flagged' => 'Google Safe Browsing lists ' . $host . ' as dangerous.',
        'clean'   => 'Google Safe Browsing has no warning for ' . $host . '. That does not make it safe: new scam sites are not listed yet.',
        default   => 'Google Safe Browsing could not be checked just now, so this link was scored on SafeCedi\'s own rules.',
    };
}


/**
 * Strength of one signal, used only for its highlight colour.
 * The cut-offs follow the rule weights: 30 and up is a strong signal.
 */
function signal_tone(int $weight): string
{
    return match (true) {
        $weight >= 30 => 'high',
        $weight >= 20 => 'mid',
        default       => 'low',
    };
}


/**
 * Signals in reading order: the one nearest the start of the message first,
 * so the evidence panel walks down the message the way the reader does.
 * Signals without a position (sender and reputation rules) go last.
 *
 * @param  list<array<string,mixed>> $signals
 * @return list<array<string,mixed>>
 */
function order_signals(array $signals): array
{
    usort($signals, static function (array $a, array $b): int {
        $sa = isset($a['start']) ? (int) $a['start'] : PHP_INT_MAX;
        $sb = isset($b['start']) ? (int) $b['start'] : PHP_INT_MAX;
        return $sa <=> $sb ?: ((int) ($b['weight'] ?? 0) <=> (int) ($a['weight'] ?? 0));
    });
    return array_values($signals);
}


/**
 * Cut the message into plain and highlighted pieces for the evidence panel.
 *
 * Each signal from the engine carries 'start' and 'length' as CHARACTER
 * offsets (see engine/Engine.php). Two signals can overlap ("verify your
 * MoMo PIN" can be an account update and a PIN request at once), and HTML
 * cannot nest highlights cleanly, so every character goes to the heaviest
 * signal that covers it. Neighbouring characters with the same owner are
 * then joined into one piece.
 *
 * The pieces hold RAW text. The page escapes each piece with e() as it
 * prints it, so a message containing <script> stays text.
 *
 * @param  list<array<string,mixed>> $signals  already in order_signals() order
 * @return list<array{text:string,sig:?int}>   sig is the index into $signals
 */
function evidence_segments(string $text, array $signals): array
{
    $chars = mb_str_split($text, 1, 'UTF-8');
    $count = count($chars);
    $owner = array_fill(0, $count, null);

    foreach ($signals as $index => $signal) {
        if (!isset($signal['start'], $signal['length'])) {
            continue;
        }
        $start  = max(0, (int) $signal['start']);
        $end    = min($count, $start + max(0, (int) $signal['length']));
        $weight = (int) ($signal['weight'] ?? 0);

        for ($i = $start; $i < $end; $i++) {
            $current = $owner[$i];
            if ($current === null || $weight > (int) ($signals[$current]['weight'] ?? 0)) {
                $owner[$i] = $index;
            }
        }
    }

    $segments = [];
    foreach ($chars as $i => $char) {
        $last = array_key_last($segments);
        if ($last !== null && $segments[$last]['sig'] === $owner[$i]) {
            $segments[$last]['text'] .= $char;
        } else {
            $segments[] = ['text' => $char, 'sig' => $owner[$i]];
        }
    }

    return $segments;
}


/** "3 hours ago" for the scam wall. Older than a week shows the date. */
function time_ago(string $datetime, ?int $now = null): string
{
    $then = strtotime($datetime);
    if ($then === false) {
        return '';
    }
    $seconds = max(0, ($now ?? time()) - $then);

    return match (true) {
        $seconds < 60     => 'just now',
        $seconds < 3600   => plural((int) floor($seconds / 60), 'minute') . ' ago',
        $seconds < 86400  => plural((int) floor($seconds / 3600), 'hour') . ' ago',
        $seconds < 604800 => plural((int) floor($seconds / 86400), 'day') . ' ago',
        default           => date('j M Y', $then),
    };
}

function plural(int $n, string $word): string
{
    return $n . ' ' . $word . ($n === 1 ? '' : 's');
}

/**
 * Hides phone numbers and email addresses before a message is shown to the
 * public on the scam wall (team decision, 2 Dec). A Ghana number keeps its
 * first three digits, so "024 XXX XXXX" still shows which network it was;
 * an email becomes "[email hidden]". Short codes such as *170# are left
 * alone because they are part of the evidence, not anyone's contact.
 */
function mask_contact_details(string $text): string
{
    $text = preg_replace(
        '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/iu',
        '[email hidden]',
        $text
    ) ?? $text;

    // +233 24 123 4567, 233241234567, 024-123-4567, 0241234567
    return preg_replace_callback(
        '/(?<![\w*#+])(?:\+?233[\s-]?|0)(\d{2})(?:[\s-]?\d){7}(?![\w#])/u',
        static fn(array $m): string => '0' . $m[1] . ' XXX XXXX',
        $text
    ) ?? $text;
}

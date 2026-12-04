-- SafeCedi seed data
--
-- OWNER: M2 (Data & Backend Core). The 25 starter rules and the allowlist.
-- The labelled corpus is NOT here: it lives in database/corpus.csv.
--
-- Every statement is INSERT IGNORE, so this file is safe to run more than
-- once. Re-running adds nothing new and changes nothing that is already
-- there. NOTE: that also means an edited weight is NOT picked up by a
-- re-run. Change a weight with an UPDATE, or delete the row first.
--
-- Load after the schema:  mysql -u USER -p DBNAME < database/seed.sql
SET NAMES utf8mb4;
-- The ten language rules.
--
-- Copied verbatim from engine/Rules.php: same codes, same weights, same
-- patterns. The engine writes verdict_signals rows that reference these by
-- rule_code, so a code that does not exist here means its results cannot be
-- saved at all.
--
-- The patterns are complete delimited PCRE including the ~ delimiters and
-- the iu flags, exactly as M3 wrote them. Every backslash is doubled in the
-- SQL literal because MySQL treats a backslash as an escape character, so
-- an undoubled \b would be stored as a backspace rather than a word
-- boundary and the rule would silently never match.
--
-- exclude_pattern is tested against the text just before a hit, and the hit
-- is dropped if it matches. That is how "never share your PIN", which is a
-- legitimate warning, does not fire LANG_PIN_REQUEST.
INSERT IGNORE INTO rules(
        rule_code,
        family,
        pattern,
        exclude_pattern,
        pattern_type,
        weight,
        description
    )
VALUES (
        'LANG_URGENCY',
        'language',
        '~\\b(?:within\\s+\\d+\\s*(?:hours?|hrs?|minutes?|mins?)|immediately|right\\s+now|urgent(?:ly)?|last\\s+warning|expires?\\s+(?:today|soon)|act\\s+now)\\b~iu',
        NULL,
        'regex',
        15.00,
        'Urgency window pressuring a fast decision'
    ),
    (
        'LANG_SIM_BLOCK',
        'language',
        '~\\b(?:sim|line|number|account|wallet|momo)\\b[^.]{0,40}?\\b(?:will\\s+be|has\\s+been|have\\s+been|been)\\s+(?:blocked|suspended|deactivated|barred|closed|frozen|locked)\\b~iu',
        NULL,
        'regex',
        25.00,
        'Threat that the SIM, line or wallet is being blocked'
    ),
    (
        'LANG_PIN_REQUEST',
        'language',
        '~\\b(?:send|share|give|provide|reply\\s+with|tell|confirm|verify)\\b[^.]{0,30}?\\b(?:pin|password|otp|passcode|one[- ]time\\s+(?:code|password)|verification\\s+code|secret\\s+code)\\b~iu',
        '~\\b(?:never|do\\s+not|don[\\x27\\x{2019}]t|won[\\x27\\x{2019}]t|will\\s+not|should\\s+not|shouldn[\\x27\\x{2019}]t)\\b~iu',
        'regex',
        35.00,
        'Asking for a PIN, OTP or password'
    ),
    (
        'LANG_DIAL_CODE',
        'language',
        '~\\*\\d{2,4}[*\\d]*#|\\bdial\\s+(?:this\\s+|the\\s+)?code\\b~iu',
        NULL,
        'regex',
        15.00,
        'Pushing the reader to dial a USSD code'
    ),
    (
        'LANG_MISTAKEN_TRANSFER',
        'language',
        '~\\b(?:mistakenly|wrongly|accidentally)\\s+(?:sent|transferred|credited|paid)\\b|\\b(?:sent|transferred|credited)\\b[^.]{0,30}?\\b(?:by\\s+mistake|in\\s+error|wrongly)\\b|\\bplease\\s+(?:send|return|refund|reverse)\\b[^.]{0,25}?\\bback\\b~iu',
        NULL,
        'regex',
        30.00,
        'The mistaken transfer reversal story'
    ),
    (
        'LANG_PRIZE',
        'language',
        '~\\b(?:you[\\x27\\x{2019}]?(?:ve|\\s+have)\\s+(?:won|been\\s+(?:selected|chosen))|congratulations|lucky\\s+(?:draw|winner)|claim\\s+(?:your\\s+)?(?:prize|reward|gift)|jackpot|promo\\s+winner)\\b~iu',
        NULL,
        'regex',
        25.00,
        'Prize framing'
    ),
    (
        'LANG_AUTHORITY',
        'language',
        '~\\b(?:official|officer|agent|representative|department|headquarters)\\b[^.]{0,30}?\\b(?:mtn|telecel|vodafone|airteltigo|momo|mobile\\s+money|bank\\s+of\\s+ghana|gra|police|cid)\\b|\\b(?:mtn|telecel|vodafone|airteltigo|momo|mobile\\s+money)\\b[^.]{0,30}?\\b(?:official|officer|agent|representative|department|headquarters)\\b~iu',
        NULL,
        'regex',
        15.00,
        'Impersonating a network, bank or state body'
    ),
    (
        'LANG_ACCOUNT_UPDATE',
        'language',
        '~\\b(?:update|verify|re-?register|upgrade|validate|confirm)\\b[^.]{0,25}?\\b(?:kyc|momo|account|wallet|sim|registration|ghana\\s+card)\\b~iu',
        NULL,
        'regex',
        15.00,
        'Demand to update or re-register an account'
    ),
    (
        'LANG_CLICK_CTA',
        'language',
        '~\\b(?:click|tap|follow|open|visit)\\b[^.]{0,20}?\\b(?:link|here|below|url)\\b~iu',
        NULL,
        'regex',
        10.00,
        'Pushing the reader onto a link'
    ),
    (
        'LANG_ADVANCE_FEE',
        'language',
        '~\\b(?:processing|registration|clearance|activation|release|customs)\\s+fee\\b|\\bpay\\s+(?:a\\s+)?(?:small\\s+)?fee\\b~iu',
        NULL,
        'regex',
        25.00,
        'Advance fee demanded before a payout'
    );
-- Sender, four rules.
INSERT IGNORE INTO rules(
        rule_code,
        family,
        pattern,
        pattern_type,
        weight,
        description
    )
VALUES (
        'SEND_PERSONAL',
        'sender',
        '^(\\+?233|0)[0-9]{9}$',
        'regex',
        18.00,
        'A personal number presenting itself as a shortcode'
    ),
    (
        'SEND_REPORTED',
        'sender',
        'in_reports',
        'flag',
        22.00,
        'The number already appears in the reports table'
    ),
    (
        'SEND_FOREIGN',
        'sender',
        '^\\+(?!233)[0-9]{6,15}$',
        'regex',
        12.00,
        'International number for a supposedly local service'
    ),
    (
        'SEND_SHORTCODE_CLAIM',
        'sender',
        'short ?code|official number',
        'regex',
        10.00,
        'Claiming to be an official shortcode'
    );
-- Link, seven rules.
INSERT IGNORE INTO rules(
        rule_code,
        family,
        pattern,
        pattern_type,
        weight,
        description
    )
VALUES (
        'LINK_SHORTENER',
        'link',
        'bit\\.ly|tinyurl|t\\.co|cutt\\.ly|rb\\.gy|is\\.gd',
        'regex',
        14.00,
        'URL shortener hiding the real destination'
    ),
    (
        'LINK_IP_HOST',
        'link',
        '^https?://[0-9]{1,3}(\\.[0-9]{1,3}){3}',
        'regex',
        28.00,
        'Host is a bare IP address rather than a name'
    ),
    (
        'LINK_PUNYCODE',
        'link',
        'xn--',
        'keyword',
        26.00,
        'Punycode host, often a lookalike of a real brand'
    ),
    (
        'LINK_SUBDOMAINS',
        'link',
        'excessive_subdomains',
        'flag',
        12.00,
        'More subdomain levels than a real service would use'
    ),
    (
        'LINK_RISKY_TLD',
        'link',
        '\\.(tk|ml|ga|cf|gq|xyz|top|click)$',
        'regex',
        16.00,
        'Top level domain commonly used for throwaway hosts'
    ),
    (
        'LINK_CRED_PATH',
        'link',
        '/(login|signin|verify|secure|account|update)',
        'regex',
        15.00,
        'Path shaped like a credential capture page'
    ),
    (
        'LINK_LOOKALIKE',
        'link',
        'lookalike_host',
        'flag',
        30.00,
        'Host within a short edit distance of a known brand'
    );
-- Reputation, four rules.
INSERT IGNORE INTO rules(
        rule_code,
        family,
        pattern,
        pattern_type,
        weight,
        description
    )
VALUES (
        'REP_SAFEBROWSING',
        'reputation',
        'safe_browsing_flagged',
        'flag',
        35.00,
        'Google Safe Browsing flagged this host'
    ),
    (
        'REP_CROWD',
        'reputation',
        'crowd_reports',
        'flag',
        20.00,
        'Reported by more than one trusted reporter'
    ),
    (
        'REP_UNREACHABLE',
        'reputation',
        'host_unreachable',
        'flag',
        5.00,
        'The host could not be reached, so it is unclear not safe'
    ),
    (
        'REP_ALLOWLIST',
        'reputation',
        'on_allowlist',
        'flag',
        -40.00,
        'Host is on the allowlist with a written reason'
    );
-- Allowlist.
--
-- Every entry needs a written reason. These are the hosts our own corpus
-- of legitimate messages points at.
INSERT IGNORE INTO allowlist(host, reason)
VALUES (
        'mtn.com.gh',
        'MTN Ghana official domain, verified against their published site'
    ),
    ('telecel.com.gh', 'Telecel Ghana official domain'),
    (
        'ecg.com.gh',
        'Electricity Company of Ghana official domain'
    ),
    ('gcb.com.gh', 'GCB Bank official domain'),
    ('ghanapost.com.gh', 'Ghana Post official domain');
-- The 60 labelled messages are in database/corpus.csv, so the team can add
-- real ones without editing SQL. M5's harness reads the CSV directly.
--
-- WARNING: those 60 rows are placeholders written from the scam patterns in
-- the build plan. The plan requires real messages collected from the team's
-- own phones. Replace them before any precision or recall figure is quoted.
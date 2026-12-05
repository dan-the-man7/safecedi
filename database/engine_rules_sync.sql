-- SafeCedi engine -> database rule sync
-- GENERATED FILE: do not edit by hand. Re-run: php tools/export_rules_sql.php
-- Give this file to M2 whenever rule codes, patterns, or weights change.

SET NAMES utf8mb4;

INSERT INTO rules (rule_code, family, pattern, exclude_pattern, pattern_type, weight, active, description)
VALUES
    ('LANG_URGENCY', 'language', '~\\b(?:within\\s+\\d+\\s*(?:hours?|hrs?|minutes?|mins?)|immediately|right\\s+now|urgent(?:ly)?|last\\s+warning|last\\s+chance|today\\s+only|limited\\s+time|expires?\\s+(?:today|soon)|act\\s+now)\\b~iu', NULL, 'regex', 15.00, 1, 'Language/action rule LANG_URGENCY'),
    ('LANG_SIM_BLOCK', 'language', '~\\b(?:sim|line|number|account|wallet|momo)\\b[^.]{0,40}?\\b(?:will\\s+be|has\\s+been|have\\s+been|been)\\s+(?:blocked|suspended|deactivated|barred|closed|frozen|locked|restricted)\\b~iu', NULL, 'regex', 25.00, 1, 'Language/action rule LANG_SIM_BLOCK'),
    ('LANG_THREAT_DEADLINE', 'language', '~\\bor\\s+(?:your\\s+\\w+|it|you|i)\\s+(?:will|would)\\s+(?:be\\s+)?(?:cancell?ed|returned|suspended|blocked|frozen|barred|reported|report)\\b~iu', NULL, 'regex', 15.00, 1, 'Language/action rule LANG_THREAT_DEADLINE'),
    ('LANG_OFFICIAL_FINE', 'language', '~\\b(?:(?:unpaid|outstanding|overdue)\\s+(?:\\w+\\s+)?(?:fine|offence|offense|penalty|ticket)|court\\s+action|licen[cs]e\\s+(?:being\\s+|will\\s+be\\s+)?suspended|avoid\\s+(?:court|arrest|prosecution|legal))\\b~iu', NULL, 'regex', 20.00, 1, 'Language/action rule LANG_OFFICIAL_FINE'),
    ('LANG_AUTHORITY', 'language', '~\\b(?:official|officer|agent|representative|department|headquarters)\\b[^.]{0,30}?\\b(?:mtn|telecel|vodafone|airteltigo|momo|mobile\\s+money|bank\\s+of\\s+ghana|gra|police|cid)\\b|\\b(?:mtn|telecel|vodafone|airteltigo|momo|mobile\\s+money)\\b[^.]{0,30}?\\b(?:official|officer|agent|representative|department|headquarters)\\b~iu', NULL, 'regex', 15.00, 1, 'Language/action rule LANG_AUTHORITY'),
    ('LANG_PIN_REQUEST', 'language', '~\\b(?:send|share|give|provide|reply\\s+with|tell|confirm|verify)\\b[^.]{0,30}?\\b(?:pin|password|otp|passcode|one[- ]time\\s+(?:code|password)|verification\\s+code|secret\\s+code|\\d\\s*-?\\s*digits?\\s+code)\\b~iu', '~\\b(?:never|do\\s+not|don[\\x27\\x{2019}]t|won[\\x27\\x{2019}]t|will\\s+not|should\\s+not|shouldn[\\x27\\x{2019}]t)\\b~iu', 'regex', 35.00, 1, 'Language/action rule LANG_PIN_REQUEST'),
    ('LANG_PIN_ENTRY', 'language', '~\\benter\\b[^.]{0,30}?\\bpin\\b~iu', '~\\b(?:never|do\\s+not|don[\\x27\\x{2019}]t|won[\\x27\\x{2019}]t|will\\s+not|should\\s+not|shouldn[\\x27\\x{2019}]t)\\b~iu', 'regex', 25.00, 1, 'Language/action rule LANG_PIN_ENTRY'),
    ('LANG_CODE_RELAY', 'language', '~\\b(?:tell|send|give|read\\s+out|forward|share)\\b[^.]{0,40}?\\bcode\\b[^.]{0,30}?\\b(?:(?:you|we)\\s+(?:receive|get|got|received)|(?:we|i)\\s+(?:just\\s+)?(?:sent|texted))\\b|\\bcode\\b[^.]{0,40}?\\bby\\s+mistake\\b~iu', '~\\b(?:never|do\\s+not|don[\\x27\\x{2019}]t|won[\\x27\\x{2019}]t|will\\s+not|should\\s+not|shouldn[\\x27\\x{2019}]t)\\b~iu', 'regex', 30.00, 1, 'Language/action rule LANG_CODE_RELAY'),
    ('LANG_DIAL_CODE', 'language', '~\\*\\d{2,4}(?:\\*[\\w\\[\\] ]{1,20})*#~iu', NULL, 'regex', 5.00, 1, 'Language/action rule LANG_DIAL_CODE'),
    ('LANG_DIAL_INSTRUCTION', 'language', '~\\bdial\\s+(?:this|the|that)\\s+code\\b|\\b(?:dial|enter|type)\\s+\\*\\d{2,4}[*\\d]*#[^.]{0,30}?\\b(?:approve|accept|authori[sz]e)\\b~iu', '~\\b(?:never|do\\s+not|don[\\x27\\x{2019}]t|won[\\x27\\x{2019}]t|will\\s+not|should\\s+not|shouldn[\\x27\\x{2019}]t)\\b~iu', 'regex', 20.00, 1, 'Language/action rule LANG_DIAL_INSTRUCTION'),
    ('LANG_PAY_TO_PERSON', 'language', '~\\b(?:send|sending|pay|transfer|deposit)\\s+(?:me\\s+|us\\s+)?(?:ghs|gh\\x{20B5}|\\x{20B5}|cedis?)\\s?[\\d,]+(?:\\.\\d+)?\\b[^.]{0,50}?\\b(?:to|via)\\b[^.]{0,30}?(?:\\[number\\]|\\bnumber\\b|\\bmomo\\b|\\b0\\d{9}\\b)~iu', '~\\b(?:never|do\\s+not|don[\\x27\\x{2019}]t|won[\\x27\\x{2019}]t|will\\s+not|should\\s+not|shouldn[\\x27\\x{2019}]t)\\b~iu', 'regex', 25.00, 1, 'Language/action rule LANG_PAY_TO_PERSON'),
    ('LANG_ADVANCE_FEE', 'language', '~\\b(?:processing|registration|clearance|activation|release|customs)\\s+fee\\b|\\bpay\\s+(?:a\\s+)?(?:small\\s+)?fee\\b~iu', NULL, 'regex', 25.00, 1, 'Language/action rule LANG_ADVANCE_FEE'),
    ('LANG_MISTAKEN_TRANSFER', 'language', '~\\b(?:mistakenly|wrongly|accidentally)\\s+(?:sent|transferred|credited|paid)\\b|\\b(?:sent|transferred|credited)\\b[^.]{0,30}?\\b(?:by\\s+mistake|in\\s+error|wrongly)\\b|\\bplease\\s+(?:send|return|refund|reverse)\\b[^.]{0,25}?\\bback\\b~iu', '~\\b(?:never|do\\s+not|don[\\x27\\x{2019}]t|won[\\x27\\x{2019}]t|will\\s+not|beware|scams?|fraud(?:sters?|ulent)?|warning)\\b~iu', 'regex', 30.00, 1, 'Language/action rule LANG_MISTAKEN_TRANSFER'),
    ('LANG_FAMILY_EMERGENCY', 'language', '~\\b(?:it[\\x27\\x{2019}]?s\\s+me|i\\s+changed\\s+(?:my\\s+)?(?:phone|number|line)|new\\s+number|stranded|in\\s+an?\\s+accident|hospital\\s+(?:wants|needs|demands|is\\s+asking)|(?:my\\s+)?phone\\s+is\\s+dying|don[\\x27\\x{2019}]t\\s+tell\\s+(?:daddy|mummy|mum|mom|dad|anyone|anybody)|will\\s+explain\\s+later)\\b~iu', NULL, 'regex', 20.00, 1, 'Language/action rule LANG_FAMILY_EMERGENCY'),
    ('LANG_PRIZE', 'language', '~\\b(?:you[\\x27\\x{2019}]?(?:ve|\\s+have)\\s+(?:won|been\\s+(?:selected|chosen))|congratulations\\b[^.]{0,40}?\\b(?:won|winner|selected|chosen|prize|reward|shortlisted|lucky)|lucky\\s+(?:draw|winner)|claim\\s+(?:your\\s+)?(?:prize|reward|gift)|jackpot|promo\\s+winner)\\b~iu', NULL, 'regex', 25.00, 1, 'Language/action rule LANG_PRIZE'),
    ('LANG_INVESTMENT', 'language', '~\\b(?:double\\s+your\\s+(?:money|investment)|guaranteed\\s+(?:returns?|profits?|income)|risk[- ]free|(?:daily|weekly|monthly)\\s+(?:returns?|profits?|interest)|\\d+\\s*%\\s*(?:returns?|profit|interest)\\s+(?:in|per|every|within))\\b~iu', NULL, 'regex', 25.00, 1, 'Language/action rule LANG_INVESTMENT'),
    ('LANG_JOB_OFFER', 'language', '~\\b(?:shortlisted|job\\s+(?:offer|vacancy|opportunity)|you\\s+have\\s+been\\s+(?:hired|recruited|employed)|work\\s+from\\s+home)\\b~iu', NULL, 'regex', 10.00, 1, 'Language/action rule LANG_JOB_OFFER'),
    ('LANG_LOAN_OFFER', 'language', '~\\b(?:pre-?approved|no\\s+collateral|instant\\s+loan|quick\\s+loan|loan\\b[^.]{0,25}?\\b(?:is\\s+)?(?:approved|ready)\\b|loan\\s+will\\s+be\\s+credited)\\b~iu', NULL, 'regex', 15.00, 1, 'Language/action rule LANG_LOAN_OFFER'),
    ('LANG_ACCOUNT_UPDATE', 'language', '~\\b(?:update|verify|re-?register|upgrade|validate|confirm|complete|link)\\b[^.]{0,25}?\\b(?:kyc|momo|account|wallet|sim|registration|ghana\\s+card)\\b~iu', NULL, 'regex', 15.00, 1, 'Language/action rule LANG_ACCOUNT_UPDATE'),
    ('LANG_CLICK_CTA', 'language', '~\\b(?:click|tap|follow|open|visit)\\b[^.]{0,20}?\\b(?:link|here|below|url)\\b~iu', NULL, 'regex', 10.00, 1, 'Language/action rule LANG_CLICK_CTA'),
    ('LINK_ACTION', 'link', '~\\b(?:pay|verify|update|restore|complete|confirm|claim|buy|track|log\\s*in|sign\\s*in)\\b[^\\n]{0,60}?\\b(?:at|here|via|on)\\b\\s*:?\\s*(?:https?://|www\\.|bit\\.ly|tinyurl)~iu', NULL, 'regex', 15.00, 1, 'Language/action rule LINK_ACTION'),
    ('LINK_IP_HOST', 'link', 'link_ip_host', NULL, 'flag', 28.00, 1, 'Host is a bare or numeric-encoded IP address rather than a domain name'),
    ('LINK_PUNYCODE', 'link', 'link_punycode', NULL, 'flag', 26.00, 1, 'Internationalised (punycode or Unicode) host, often used for homoglyph lookalikes'),
    ('LINK_LOOKALIKE', 'link', 'link_lookalike', NULL, 'flag', 30.00, 1, 'Host mimics a known Ghanaian or financial brand'),
    ('LINK_USERINFO', 'link', 'link_userinfo', NULL, 'flag', 25.00, 1, 'URL embeds userinfo (@) to disguise the true destination host'),
    ('LINK_OBFUSCATED', 'link', 'link_obfuscated', NULL, 'flag', 18.00, 1, 'URL uses obfuscated dots or scheme (e.g. [.], (dot), hxxp)'),
    ('LINK_NON_STD_PORT', 'link', 'link_non_std_port', NULL, 'flag', 15.00, 1, 'URL uses a non-standard port instead of 80 or 443'),
    ('LINK_SHORTENER', 'link', 'link_shortener', NULL, 'flag', 14.00, 1, 'URL shortener hiding the real destination host'),
    ('LINK_RISKY_TLD', 'link', 'link_risky_tld', NULL, 'flag', 18.00, 1, 'Top-level domain commonly used for throwaway phishing sites'),
    ('LINK_SUBDOMAINS', 'link', 'link_subdomains', NULL, 'flag', 12.00, 1, 'Excessive subdomains disguising the actual registrable domain'),
    ('LINK_CRED_PATH', 'link', 'link_cred_path', NULL, 'flag', 15.00, 1, 'Path or query looks like a login, KYC, or credential-capture page'),
    ('LINK_BRAND_PATH', 'link', 'link_brand_path', NULL, 'flag', 15.00, 1, 'Known Ghanaian brand name appears in the path of an unrelated domain'),
    ('LINK_HYPHEN_HOST', 'link', 'link_hyphen_host', NULL, 'flag', 10.00, 1, 'Domain label contains multiple hyphens, typical of generated scam hosts'),
    ('LINK_INSECURE_HTTP', 'link', 'link_insecure_http', NULL, 'flag', 5.00, 1, 'Explicit unencrypted http:// link rather than https://'),
    ('LINK_REDIRECT_CHAIN', 'link', 'link_redirect_chain', NULL, 'flag', 12.00, 1, 'Link bounces through multiple redirects, loops, or hits the hop cap'),
    ('LINK_REDIRECT_CROSS_DOMAIN', 'link', 'link_redirect_cross_domain', NULL, 'flag', 14.00, 1, 'Redirect chain lands on a different domain than the visible link'),
    ('LINK_REDIRECT_REFUSED', 'link', 'link_redirect_refused', NULL, 'flag', 25.00, 1, 'Redirect chain pointed at an internal, private, or disallowed address'),
    ('REP_UNREACHABLE', 'reputation', 'rep_unreachable', NULL, 'flag', 15.00, 1, 'Destination host could not be reached, so the verdict stays Unclear not Safe')
ON DUPLICATE KEY UPDATE
    family = VALUES(family),
    pattern = VALUES(pattern),
    exclude_pattern = VALUES(exclude_pattern),
    pattern_type = VALUES(pattern_type),
    weight = VALUES(weight),
    active = VALUES(active),
    description = VALUES(description);

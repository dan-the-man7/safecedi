<?php
declare(strict_types=1);

namespace SafeCedi;

/**
 * Starter rules (language + interim link rules).
 *
 * Each rule has the same shape as a row in the `rules` table
 * (code, category, pattern, weight, active) plus one optional extra:
 *
 *   exclude  - a regex tested against the text BEFORE a match, within the same
 *              sentence. If it matches, that hit is ignored. This is how
 *              "Never share your PIN" (a legitimate warning) does not fire
 *              the PIN rule. Needs a nullable `exclude_pattern` column in `rules`.
 *
 * Rules are written for scam FAMILIES (what the message asks the victim to do),
 * not for individual messages, so they do not just memorise the tune set.
 *
 * LINK_* rules are interim regex rules. The Phase 2 URL extractor and link
 * heuristics (punycode, lookalikes, ...) supersede them.
 *
 * Apostrophes are written [\x27\x{2019}] so both ' and the curly ’ match.
 */
final class Rules
{
    public static function starter(): array
    {
        // "never", "do not", "we won't" ... earlier in the same sentence.
        $neg = '~\b(?:never|do\s+not|don[\x27\x{2019}]t|won[\x27\x{2019}]t|will\s+not|should\s+not|shouldn[\x27\x{2019}]t)\b~iu';
        // Same, plus words an operator uses when WARNING about a scam.
        $warn = '~\b(?:never|do\s+not|don[\x27\x{2019}]t|won[\x27\x{2019}]t|will\s+not|beware|scams?|fraud(?:sters?|ulent)?|warning)\b~iu';

        return [
            // ---------- Pressure and threats ----------
            [
                'code' => 'LANG_URGENCY', 'category' => 'language', 'weight' => 15, 'active' => true,
                'pattern' => '~\b(?:within\s+\d+\s*(?:hours?|hrs?|minutes?|mins?)|immediately|right\s+now|urgent(?:ly)?|last\s+warning|last\s+chance|today\s+only|limited\s+time|expires?\s+(?:today|soon)|act\s+now)\b~iu',
            ],
            [
                'code' => 'LANG_SIM_BLOCK', 'category' => 'language', 'weight' => 25, 'active' => true,
                'pattern' => '~\b(?:sim|line|number|account|wallet|momo)\b[^.]{0,40}?\b(?:will\s+be|has\s+been|have\s+been|been)\s+(?:blocked|suspended|deactivated|barred|closed|frozen|locked|restricted)\b~iu',
            ],
            [
                'code' => 'LANG_THREAT_DEADLINE', 'category' => 'language', 'weight' => 15, 'active' => true,
                'pattern' => '~\bor\s+(?:your\s+\w+|it|you|i)\s+(?:will|would)\s+(?:be\s+)?(?:cancell?ed|returned|suspended|blocked|frozen|barred|reported|report)\b~iu',
            ],
            [
                'code' => 'LANG_OFFICIAL_FINE', 'category' => 'language', 'weight' => 20, 'active' => true,
                'pattern' => '~\b(?:(?:unpaid|outstanding|overdue)\s+(?:\w+\s+)?(?:fine|offence|offense|penalty|ticket)|court\s+action|licen[cs]e\s+(?:being\s+|will\s+be\s+)?suspended|avoid\s+(?:court|arrest|prosecution|legal))\b~iu',
            ],
            [
                'code' => 'LANG_AUTHORITY', 'category' => 'language', 'weight' => 15, 'active' => true,
                'pattern' => '~\b(?:official|officer|agent|representative|department|headquarters)\b[^.]{0,30}?\b(?:mtn|telecel|vodafone|airteltigo|momo|mobile\s+money|bank\s+of\s+ghana|gra|police|cid)\b|\b(?:mtn|telecel|vodafone|airteltigo|momo|mobile\s+money)\b[^.]{0,30}?\b(?:official|officer|agent|representative|department|headquarters)\b~iu',
            ],

            // ---------- Asking for secrets ----------
            [
                'code' => 'LANG_PIN_REQUEST', 'category' => 'language', 'weight' => 35, 'active' => true,
                'pattern' => '~\b(?:send|share|give|provide|reply\s+with|tell|confirm|verify)\b[^.]{0,30}?\b(?:pin|password|otp|passcode|one[- ]time\s+(?:code|password)|verification\s+code|secret\s+code)\b~iu',
                'exclude' => $neg,
            ],
            [
                'code' => 'LANG_PIN_ENTRY', 'category' => 'language', 'weight' => 25, 'active' => true,
                'pattern' => '~\benter\b[^.]{0,30}?\bpin\b~iu',
                'exclude' => $neg,
            ],
            [
                'code' => 'LANG_CODE_RELAY', 'category' => 'language', 'weight' => 30, 'active' => true,
                'pattern' => '~\b(?:tell|send|give|read\s+out|forward|share)\b[^.]{0,40}?\bcode\b[^.]{0,30}?\b(?:you|we)\s+(?:receive|get|got|received)\b|\bcode\b[^.]{0,40}?\bby\s+mistake\b~iu',
                'exclude' => $neg,
            ],
            [
                'code' => 'LANG_DIAL_CODE', 'category' => 'language', 'weight' => 5, 'active' => true,
                // Weak on purpose: real operators say "Dial *170#" constantly.
                'pattern' => '~\*\d{2,4}[*\d]*#~iu',
            ],
            [
                'code' => 'LANG_DIAL_INSTRUCTION', 'category' => 'language', 'weight' => 20, 'active' => true,
                // "dial this code", or dial a USSD code and then "approve" a prompt.
                'pattern' => '~\bdial\s+(?:this|the|that)\s+code\b|\b(?:dial|enter|type)\s+\*\d{2,4}[*\d]*#[^.]{0,30}?\b(?:approve|accept|authori[sz]e)\b~iu',
                'exclude' => $neg,
            ],

            // ---------- Asking for money ----------
            [
                'code' => 'LANG_PAY_TO_PERSON', 'category' => 'language', 'weight' => 25, 'active' => true,
                'pattern' => '~\b(?:send|sending|pay|transfer|deposit)\s+(?:me\s+|us\s+)?(?:ghs|gh\x{20B5}|\x{20B5}|cedis?)\s?[\d,]+(?:\.\d+)?\b[^.]{0,50}?\b(?:to|via)\b[^.]{0,30}?(?:\[number\]|\bnumber\b|\bmomo\b|\b0\d{9}\b)~iu',
                'exclude' => $neg,
            ],
            [
                'code' => 'LANG_ADVANCE_FEE', 'category' => 'language', 'weight' => 25, 'active' => true,
                'pattern' => '~\b(?:processing|registration|clearance|activation|release|customs)\s+fee\b|\bpay\s+(?:a\s+)?(?:small\s+)?fee\b~iu',
            ],
            [
                'code' => 'LANG_MISTAKEN_TRANSFER', 'category' => 'language', 'weight' => 30, 'active' => true,
                'pattern' => '~\b(?:mistakenly|wrongly|accidentally)\s+(?:sent|transferred|credited|paid)\b|\b(?:sent|transferred|credited)\b[^.]{0,30}?\b(?:by\s+mistake|in\s+error|wrongly)\b|\bplease\s+(?:send|return|refund|reverse)\b[^.]{0,25}?\bback\b~iu',
                'exclude' => $warn, // an operator warning DESCRIBES this scam
            ],
            [
                'code' => 'LANG_FAMILY_EMERGENCY', 'category' => 'language', 'weight' => 20, 'active' => true,
                'pattern' => '~\b(?:it[\x27\x{2019}]?s\s+me|i\s+changed\s+(?:my\s+)?(?:phone|number|line)|new\s+number|stranded|in\s+an?\s+accident|hospital\s+(?:wants|needs|demands|is\s+asking)|(?:my\s+)?phone\s+is\s+dying|don[\x27\x{2019}]t\s+tell\s+(?:daddy|mummy|mum|mom|dad|anyone|anybody)|will\s+explain\s+later)\b~iu',
            ],

            // ---------- Too-good-to-be-true offers ----------
            [
                'code' => 'LANG_PRIZE', 'category' => 'language', 'weight' => 25, 'active' => true,
                // Bare "congratulations" is NOT enough: real bonus-data messages say it.
                'pattern' => '~\b(?:you[\x27\x{2019}]?(?:ve|\s+have)\s+(?:won|been\s+(?:selected|chosen))|congratulations\b[^.]{0,40}?\b(?:won|winner|selected|chosen|prize|reward|shortlisted|lucky)|lucky\s+(?:draw|winner)|claim\s+(?:your\s+)?(?:prize|reward|gift)|jackpot|promo\s+winner)\b~iu',
            ],
            [
                'code' => 'LANG_INVESTMENT', 'category' => 'language', 'weight' => 25, 'active' => true,
                'pattern' => '~\b(?:double\s+your\s+(?:money|investment)|guaranteed\s+(?:returns?|profits?|income)|risk[- ]free|(?:daily|weekly|monthly)\s+(?:returns?|profits?|interest)|\d+\s*%\s*(?:returns?|profit|interest)\s+(?:in|per|every|within))\b~iu',
            ],
            [
                'code' => 'LANG_JOB_OFFER', 'category' => 'language', 'weight' => 10, 'active' => true,
                'pattern' => '~\b(?:shortlisted|job\s+(?:offer|vacancy|opportunity)|you\s+have\s+been\s+(?:hired|recruited|employed)|work\s+from\s+home)\b~iu',
            ],
            [
                'code' => 'LANG_LOAN_OFFER', 'category' => 'language', 'weight' => 15, 'active' => true,
                'pattern' => '~\b(?:pre-?approved|no\s+collateral|instant\s+loan|quick\s+loan|loan\s+(?:is\s+)?(?:approved|ready)|loan\s+will\s+be\s+credited)\b~iu',
            ],

            // ---------- Account / KYC pretexts ----------
            [
                'code' => 'LANG_ACCOUNT_UPDATE', 'category' => 'language', 'weight' => 15, 'active' => true,
                'pattern' => '~\b(?:update|verify|re-?register|upgrade|validate|confirm|complete|link)\b[^.]{0,25}?\b(?:kyc|momo|account|wallet|sim|registration|ghana\s+card)\b~iu',
            ],
            [
                'code' => 'LANG_CLICK_CTA', 'category' => 'language', 'weight' => 10, 'active' => true,
                'pattern' => '~\b(?:click|tap|follow|open|visit)\b[^.]{0,20}?\b(?:link|here|below|url)\b~iu',
            ],

            // ---------- Interim link rules (replaced by Phase 2 heuristics) ----------
            [
                'code' => 'LINK_RISKY_TLD', 'category' => 'link', 'weight' => 25, 'active' => true,
                'pattern' => '~\b[a-z0-9][a-z0-9-]*(?:\.[a-z0-9-]+)*\.(?:top|xyz|click|icu|buzz|cfd|sbs|gq|tk|ml)\b(?:/\S*)?~iu',
            ],
            [
                'code' => 'LINK_SHORTENER', 'category' => 'link', 'weight' => 15, 'active' => true,
                // Low on purpose: a shortener alone is not proof. Phase 3 follows it to the real destination.
                'pattern' => '~\b(?:bit\.ly|tinyurl\.com|t\.co|is\.gd|cutt\.ly|rb\.gy|shorturl\.at|tiny\.cc|goo\.gl|ow\.ly)/\S+~iu',
            ],
            [
                'code' => 'LINK_ACTION', 'category' => 'link', 'weight' => 15, 'active' => true,
                'pattern' => '~\b(?:pay|verify|update|restore|complete|confirm|claim|buy|track|log\s*in|sign\s*in)\b[^\n]{0,60}?\b(?:at|here|via|on)\b\s*:?\s*(?:https?://|www\.|bit\.ly|tinyurl)~iu',
            ],
        ];
    }
}

<?php
declare(strict_types=1);

namespace SafeCedi;

/**
 * URL extraction and normalisation (Phase 2).
 *
 * UrlExtractor::extract($text) is a PURE function: text in, list of links out.
 * No network, no database, no clock. The link heuristics and the lookalike
 * detector take these results as input.
 *
 * What it finds
 *   - links with a scheme:      https://x.com/a   hxxp://evil[.]com/login
 *   - links starting with www:  www.example.com/x
 *   - bare domains:             bit.ly/abc   mtn-bonus.top   mtn.com.gh/promo
 *   - obfuscated dots:          example[.]com   evil (dot) com/login   example(.)com
 *
 * What it must NOT find (false-match guards)
 *   - "Ref: 12345.67", "Mr.Mensah", "e.g.", "GHS 20.00"  (not a real TLD)
 *   - email addresses (kwame@gmail.com is not a link)
 *   - weak, word-like TLDs (.to, .me, .in ...) unless followed by a path
 *
 * Each result:
 *   raw          text as written in the message (trailing punctuation removed)
 *   url          canonical form: scheme://[userinfo@]host[:port]path
 *                (http:// is assumed when the message gave no scheme)
 *   scheme       scheme as written (lowercase), or null if there was none
 *   host         lowercase ASCII host (punycode if it was Unicode)
 *   host_unicode Unicode form of the host when it is an IDN, else null
 *   is_idn       true if the host is punycode (xn--) or was written in Unicode
 *   ip_like      true if the host is an IP or a number-style host (2130706433, 0x7f.1)
 *   port         int or null (default ports 80/443 are dropped)
 *   userinfo     the "user:pass" before "@", or null
 *   path         path + query + fragment exactly as written
 *   obfuscated   true if [.] / (dot) / hxxp style tricks were used
 *   start,length CHARACTER offsets into the (truncated) original text,
 *                so M4 can highlight the link in the evidence panel
 *
 * Unicode hosts need PHP's intl extension (idn_to_ascii). Without it, Unicode
 * hosts are kept as written and is_idn is still set.
 */
final class UrlExtractor
{
    public const MAX_INPUT_CHARS = 5000; // keep equal to Engine::MAX_INPUT_CHARS
    public const MAX_URLS = 20;

    /** TLDs accepted for a bare domain written with no scheme and no www. */
    private const STRONG_TLDS = [
        'com', 'net', 'org', 'edu', 'gov', 'info', 'biz', 'gh', 'io', 'app', 'dev',
        'uk', 'ng', 'za', 'ly',
        // cheap TLDs scammers favour
        'top', 'xyz', 'click', 'icu', 'buzz', 'cfd', 'sbs', 'online', 'site', 'live',
        'shop', 'store', 'link', 'website', 'work', 'vip', 'club', 'fun', 'pw', 'page',
        'cloud', 'tech', 'support', 'help', 'finance', 'money', 'bank', 'pay', 'loan', 'cash',
    ];

    /** Word-like TLDs: only accepted when a /path follows ("t.co/abc", not "send.to"). */
    private const WEAK_TLDS = [
        'co', 'me', 'in', 'to', 'us', 'ai', 'ws', 'cc', 'tv', 'ga', 'cf', 'ml', 'gq', 'tk',
        'gl', 'de', 'ru', 'cn',
    ];

    private static ?string $pattern = null;

    /** @return array<int,array<string,mixed>> */
    public static function extract(string $text): array
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        $text = mb_substr($text, 0, self::MAX_INPUT_CHARS, 'UTF-8');

        $n = @preg_match_all(self::pattern(), $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        if ($n === false || $n === 0) {
            return [];
        }

        $results = [];
        $seen = [];
        foreach ($matches as $m) {
            [$candidate, $byteOffset] = $m[0];

            $raw = self::trimTrailing($candidate);
            $parsed = self::parse($raw);
            if ($parsed === null || isset($seen[$parsed['url']])) {
                continue;
            }
            $seen[$parsed['url']] = true;

            $parsed['raw'] = $raw;
            $parsed['start'] = mb_strlen(substr($text, 0, $byteOffset), 'UTF-8');
            $parsed['length'] = mb_strlen($raw, 'UTF-8');
            $results[] = $parsed;

            if (count($results) >= self::MAX_URLS) {
                break;
            }
        }
        return $results;
    }

    // ------------------------------------------------------------------
    // Finding candidates
    // ------------------------------------------------------------------

    private static function pattern(): string
    {
        if (self::$pattern !== null) {
            return self::$pattern;
        }

        // A dot, or a way of hiding one: [.] (.) {.} [dot] (dot) {dot}, or a fullwidth dot.
        $dot = '(?:\[\.\]|\(\.\)|\{\.\}|\s?[\[\(\{]\s?dot\s?[\]\)\}]\s?|[.\x{FF0E}\x{3002}])';
        $label = '[\p{L}\p{N}](?:[\p{L}\p{N}\-]*[\p{L}\p{N}])?';
        $stop = '\s<>"\x27\x{201C}\x{201D}\x{2018}\x{2019}';
        $path = '(?:[/?#][^' . $stop . ']*)?';
        $before = '(?<![\p{L}\p{N}@.\-])'; // not mid-word, not an email's domain part

        $scheme = '(?:h(?:tt|xx)ps?|ftp)(?:://|\[:\]//|\[://\])[^' . $stop . ']+';
        $www = $before . 'www\d?' . $dot . $label . '(?:' . $dot . $label . ')*' . $path;
        $strong = implode('|', self::STRONG_TLDS);
        $weak = implode('|', self::WEAK_TLDS);
        $bareStrong = $before . '(?:' . $label . $dot . ')+(?:' . $strong . ')'
            . '(?![\p{L}\p{N}\-]|\.[\p{L}\p{N}])' . $path;
        $bareWeak = $before . '(?:' . $label . $dot . ')+(?:' . $weak . ')'
            . '(?![\p{L}\p{N}\-])/[^' . $stop . ']*';

        return self::$pattern = '~' . $scheme . '|' . $www . '|' . $bareStrong . '|' . $bareWeak . '~iu';
    }

    /** Remove sentence punctuation stuck to the end: "link.com/x)." -> "link.com/x". */
    private static function trimTrailing(string $s): string
    {
        $closers = [')' => '(', ']' => '[', '}' => '{', '>' => '<'];
        while ($s !== '') {
            $last = mb_substr($s, -1, 1, 'UTF-8');
            if (str_contains(".,;:!?'\"\u{2019}\u{201D}\u{2026}\u{3002}", $last)) {
                $s = mb_substr($s, 0, -1, 'UTF-8');
                continue;
            }
            // Drop a closing bracket only if it has no opener in the link
            // (keeps https://en.wikipedia.org/wiki/Foo_(bar) intact).
            if (isset($closers[$last]) && substr_count($s, $last) > substr_count($s, $closers[$last])) {
                $s = mb_substr($s, 0, -1, 'UTF-8');
                continue;
            }
            break;
        }
        return $s;
    }

    // ------------------------------------------------------------------
    // Normalising one candidate
    // ------------------------------------------------------------------

    /** @return array<string,mixed>|null null if it is not a valid link after all */
    private static function parse(string $raw): ?array
    {
        // 1. Undo obfuscation tricks.
        $clean = $raw;
        $clean = preg_replace('~\[://\]~', '://', $clean);
        $clean = preg_replace('~\[:\]~', ':', $clean);
        $clean = preg_replace('~^hxxp(s?)~i', 'http$1', $clean);
        $clean = preg_replace('~\s?[\[\(\{]\s?dot\s?[\]\)\}]\s?~i', '.', $clean);
        $clean = preg_replace('~[\[\(\{]\.[\]\)\}]~', '.', $clean);
        if ($clean === null) {
            return null;
        }
        $obfuscated = $clean !== $raw;

        // 2. Scheme.
        $scheme = null;
        $rest = $clean;
        if (preg_match('~^([a-z][a-z0-9+.\-]*)://(.*)$~is', $clean, $m)) {
            $scheme = strtolower($m[1]);
            $rest = $m[2];
        }
        if ($rest === '') {
            return null;
        }

        // 3. Authority vs path.
        $cut = strcspn($rest, '/?#');
        $authority = substr($rest, 0, $cut);
        $path = substr($rest, $cut);

        // 4. userinfo@host:port
        $userinfo = null;
        $at = strrpos($authority, '@');
        if ($at !== false) {
            $userinfo = substr($authority, 0, $at);
            $authority = substr($authority, $at + 1);
        }

        $port = null;
        if (str_starts_with($authority, '[')) {                        // [IPv6]:port
            $close = strpos($authority, ']');
            if ($close === false) {
                return null;
            }
            $host = substr($authority, 1, $close - 1);
            if (preg_match('~^:(\d{1,5})$~', substr($authority, $close + 1), $pm)) {
                $port = (int) $pm[1];
            }
        } elseif (preg_match('~^(.*):(\d{1,5})$~s', $authority, $pm)) {
            $host = $pm[1];
            $port = (int) $pm[2];
        } else {
            $host = $authority;
        }

        // 5. Host.
        $host = str_replace(["\u{FF0E}", "\u{3002}", "\u{FF61}"], '.', $host);
        $host = mb_strtolower(rtrim(trim($host), '.'), 'UTF-8');
        if ($host === '' || strlen($host) > 253) {
            return null;
        }

        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $numberStyle = !$isIp && preg_match('~^(?:(?:0x[0-9a-f]+|\d+)\.?)+$~i', $host) === 1;
        $ipLike = $isIp || $numberStyle;

        $isIdn = false;
        $hostUnicode = null;
        if (!$ipLike) {
            if (preg_match('/[^\x00-\x7F]/', $host)) {
                $isIdn = true;
                if (function_exists('idn_to_ascii')) {
                    $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
                    if ($ascii === false) {
                        return null;
                    }
                    $hostUnicode = $host;
                    $host = $ascii;
                }
            } elseif (str_contains($host, 'xn--')) {
                $isIdn = true;
                if (function_exists('idn_to_utf8')) {
                    $uni = idn_to_utf8($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
                    $hostUnicode = ($uni === false || $uni === $host) ? null : $uni;
                }
            }

            // A real hostname has valid labels and (unless IP-like) at least one dot.
            if (!str_contains($host, '.')) {
                return null;
            }
            foreach (explode('.', $host) as $label) {
                if (!preg_match('~^[\p{L}\p{N}](?:[\p{L}\p{N}\-]{0,61}[\p{L}\p{N}])?$~u', $label)) {
                    return null;
                }
            }
        }

        // 6. Canonical URL.
        $defaultPort = ($scheme === 'https') ? 443 : 80;
        $urlPort = ($port !== null && $port !== $defaultPort) ? $port : null;
        $hostPart = str_contains($host, ':') ? '[' . $host . ']' : $host; // IPv6 literal
        $url = ($scheme ?? 'http') . '://'
            . ($userinfo !== null ? $userinfo . '@' : '')
            . $hostPart
            . ($urlPort !== null ? ':' . $urlPort : '')
            . $path;

        return [
            'url' => $url,
            'scheme' => $scheme,
            'host' => $host,
            'host_unicode' => $hostUnicode,
            'is_idn' => $isIdn,
            'ip_like' => $ipLike,
            'port' => $urlPort,
            'userinfo' => $userinfo,
            'path' => $path,
            'obfuscated' => $obfuscated,
        ];
    }
}

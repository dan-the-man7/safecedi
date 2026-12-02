<?php
declare(strict_types=1);

namespace SafeCedi;

require_once __DIR__ . '/brands.php';

/**
 * Brand lookalike detector (Phase 2).
 *
 * Pure function: host in, match details (or null) out.
 * Catches three phishing tricks against Ghanaian brands:
 *   1. Homoglyphs / IDN spoofing  (mtп.com.gh with Cyrillic п, m7n-promo.top)
 *   2. Brand-combo domains        (mtn-kyc.top, verify-gcb.xyz)
 *   3. Typosquatting              (te1ecel.com.gh, ghanap0st.top, ecobnak.com)
 *
 * Short 3-letter brands (mtn, ecg, gcb, gra) only match on exact token or
 * homoglyph-folded exact match — never edit distance 1 — so normal English
 * words like "man.com" or "cab.com" do not false-positive.
 */
final class Lookalike
{
    /** Common Cyrillic/Greek/accented confusables + digit/digraph tricks. */
    private const CONFUSABLES = [
        // Cyrillic lowercase lookalikes
        "\u{0430}" => 'a', "\u{0435}" => 'e', "\u{043E}" => 'o',
        "\u{0440}" => 'p', "\u{0441}" => 'c', "\u{0445}" => 'x',
        "\u{0443}" => 'y', "\u{0456}" => 'i', "\u{0458}" => 'j',
        "\u{043A}" => 'k', "\u{043C}" => 'm', "\u{043D}" => 'h',
        "\u{043F}" => 'n', "\u{0442}" => 't', "\u{0455}" => 's',
        "\u{0432}" => 'b',
        // Latin lookalikes
        "\u{0261}" => 'g', "\u{0131}" => 'i', "\u{0142}" => 'l',
        // Digits used in place of letters
        '0' => 'o',
        '1' => 'l',
        '3' => 'e',
        '4' => 'a',
        '5' => 's',
        '7' => 't',
        '8' => 'b',
    ];

    /** Two-part public suffixes common in Ghana and phishing redirects. */
    private const TWO_PART_SUFFIXES = [
        'com.gh', 'gov.gh', 'edu.gh', 'org.gh', 'net.gh', 'mil.gh',
        'co.uk', 'org.uk', 'com.ng', 'co.za', 'com.au',
    ];

    /**
     * Fold Unicode confusables, digit substitutions, and common digraphs
     * ("rn" -> "m", "vv" -> "w") into plain lowercase ASCII.
     */
    public static function fold(string $input): string
    {
        $s = mb_strtolower($input, 'UTF-8');
        $s = strtr($s, self::CONFUSABLES);
        $s = str_replace(['rn', 'vv'], ['m', 'w'], $s);
        return $s;
    }

    /**
     * @return array{brand:string,official:list<string>,reason:string,distance:int}|null
     */
    public static function check(string $host): ?array
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        if (Brands::isOfficialHost($host)) {
            return null;
        }

        // If the host is punycode, decode it to Unicode so Cyrillic/Latin
        // homoglyphs are visible to fold().
        $inspectHost = $host;
        if (str_contains($host, 'xn--') && function_exists('idn_to_utf8')) {
            $decoded = idn_to_utf8($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($decoded !== false && $decoded !== '') {
                $inspectHost = $decoded;
            }
        }

        $labels = self::nonSuffixLabels($inspectHost);
        if ($labels === []) {
            return null;
        }

        foreach (Brands::LIST as $brand => $official) {
            foreach ($labels as $label) {
                $hit = self::matchLabel($label, $brand, $official);
                if ($hit !== null) {
                    return $hit;
                }
            }
        }

        return null;
    }

    /** @param list<string> $official */
    private static function matchLabel(string $label, string $brand, array $official): ?array
    {
        $tokens = array_values(array_filter(explode('-', $label), static fn(string $t): bool => $t !== ''));
        $brandLen = strlen($brand);

        // 1. Check hyphen-separated tokens (brand-combo or homoglyph-spoofed token).
        foreach ($tokens as $tok) {
            foreach (self::foldForms($tok) as $folded) {
                if ($folded === $brand) {
                    $reason = (mb_strtolower($tok, 'UTF-8') === $brand)
                        ? 'brand_combo'
                        : 'homoglyph';
                    return [
                        'brand' => $brand,
                        'official' => $official,
                        'reason' => $reason,
                        'distance' => 0,
                    ];
                }
            }
        }

        // 2. Long brand embedded inside a joined label (e.g. myghanapost.top).
        $joined = str_replace('-', '', $label);
        foreach (self::foldForms($joined) as $foldedJoined) {
            if ($brandLen >= 5 && str_contains($foldedJoined, $brand)) {
                return [
                    'brand' => $brand,
                    'official' => $official,
                    'reason' => 'brand_substring',
                    'distance' => 0,
                ];
            }
        }

        // 3. Edit distance against each token (only for brands >= 4 chars so
        // 3-letter words like "man.com" or "cab.com" do not false-positive).
        if ($brandLen < 4) {
            return null;
        }
        $maxDist = $brandLen >= 7 ? 2 : 1;

        foreach ($tokens as $tok) {
            foreach (self::foldForms($tok) as $folded) {
                if (strlen($folded) < 4 || abs(strlen($folded) - $brandLen) > $maxDist) {
                    continue;
                }
                $dist = levenshtein($folded, $brand);
                if ($dist > 0 && $dist <= $maxDist) {
                    return [
                        'brand' => $brand,
                        'official' => $official,
                        'reason' => 'typosquat',
                        'distance' => $dist,
                    ];
                }
            }
        }

        return null;
    }

    /** Return primary fold ('1' -> 'l') and secondary fold ('1' -> 'i'). */
    private static function foldForms(string $s): array
    {
        $primary = self::fold($s);
        $alt = str_replace('1', 'i', mb_strtolower($s, 'UTF-8'));
        $alt = self::fold($alt);
        return $primary === $alt ? [$primary] : [$primary, $alt];
    }

    /** Strip TLD/public suffix and "www" so only brand-bearing labels are checked. */
    private static function nonSuffixLabels(string $host): array
    {
        foreach (self::TWO_PART_SUFFIXES as $suffix) {
            if (str_ends_with($host, '.' . $suffix)) {
                $stem = substr($host, 0, -(strlen($suffix) + 1));
                $parts = $stem === '' ? [] : explode('.', $stem);
                return self::dropWww($parts);
            }
        }

        $parts = explode('.', $host);
        if (count($parts) >= 2) {
            array_pop($parts); // drop single-label TLD (.com, .top, etc.)
        }
        return self::dropWww($parts);
    }

    /** @param list<string> $labels */
    private static function dropWww(array $labels): array
    {
        if (isset($labels[0]) && preg_match('/^www\d*$/i', $labels[0]) === 1) {
            array_shift($labels);
        }
        return array_values(array_filter($labels, static fn(string $l): bool => $l !== ''));
    }
}

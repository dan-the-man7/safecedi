<?php
declare(strict_types=1);

namespace SafeCedi;

require_once __DIR__ . '/lookalike.php';

/**
 * Link heuristics (Phase 2).
 *
 * Pure function: takes one parsed link array from UrlExtractor::extract()
 * (or a minimal ['url','host','path'] array for a resolved final hop) and
 * returns signal rows using LinkRules::CATALOG as the single source of truth
 * for rule codes, default weights, and descriptions.
 */
final class LinkRules
{
    /**
     * Single source of truth for all link heuristic codes, default weights,
     * and human-readable descriptions (exported to SQL by tools/export_rules_sql.php).
     */
    public const CATALOG = [
        'LINK_IP_HOST' => [
            'category'    => 'link',
            'weight'      => 28,
            'description' => 'Host is a bare or numeric-encoded IP address rather than a domain name',
        ],
        'LINK_PUNYCODE' => [
            'category'    => 'link',
            'weight'      => 26,
            'description' => 'Internationalised (punycode or Unicode) host, often used for homoglyph lookalikes',
        ],
        'LINK_LOOKALIKE' => [
            'category'    => 'link',
            'weight'      => 30,
            'description' => 'Host mimics a known Ghanaian or financial brand',
        ],
        'LINK_USERINFO' => [
            'category'    => 'link',
            'weight'      => 25,
            'description' => 'URL embeds userinfo (@) to disguise the true destination host',
        ],
        'LINK_OBFUSCATED' => [
            'category'    => 'link',
            'weight'      => 18,
            'description' => 'URL uses obfuscated dots or scheme (e.g. [.], (dot), hxxp)',
        ],
        'LINK_NON_STD_PORT' => [
            'category'    => 'link',
            'weight'      => 15,
            'description' => 'URL uses a non-standard port instead of 80 or 443',
        ],
        'LINK_SHORTENER' => [
            'category'    => 'link',
            'weight'      => 14,
            'description' => 'URL shortener hiding the real destination host',
        ],
        'LINK_RISKY_TLD' => [
            'category'    => 'link',
            'weight'      => 18,
            'description' => 'Top-level domain commonly used for throwaway phishing sites',
        ],
        'LINK_SUBDOMAINS' => [
            'category'    => 'link',
            'weight'      => 12,
            'description' => 'Excessive subdomains disguising the actual registrable domain',
        ],
        'LINK_CRED_PATH' => [
            'category'    => 'link',
            'weight'      => 15,
            'description' => 'Path or query looks like a login, KYC, or credential-capture page',
        ],
        'LINK_BRAND_PATH' => [
            'category'    => 'link',
            'weight'      => 15,
            'description' => 'Known Ghanaian brand name appears in the path of an unrelated domain',
        ],
        'LINK_HYPHEN_HOST' => [
            'category'    => 'link',
            'weight'      => 10,
            'description' => 'Domain label contains multiple hyphens, typical of generated scam hosts',
        ],
        'LINK_INSECURE_HTTP' => [
            'category'    => 'link',
            'weight'      => 5,
            'description' => 'Explicit unencrypted http:// link rather than https://',
        ],
        // Phase 3 redirect-chain and reachability signals
        'LINK_REDIRECT_CHAIN' => [
            'category'    => 'link',
            'weight'      => 12,
            'description' => 'Link bounces through multiple redirects, loops, or hits the hop cap',
        ],
        'LINK_REDIRECT_CROSS_DOMAIN' => [
            'category'    => 'link',
            'weight'      => 14,
            'description' => 'Redirect chain lands on a different domain than the visible link',
        ],
        'LINK_REDIRECT_REFUSED' => [
            'category'    => 'link',
            'weight'      => 25,
            'description' => 'Redirect chain pointed at an internal, private, or disallowed address',
        ],
        'REP_UNREACHABLE' => [
            'category'    => 'reputation',
            'weight'      => 15,
            'description' => 'Destination host could not be reached, so the verdict stays Unclear not Safe',
        ],
    ];

    private const SHORTENERS = [
        'bit.ly', 'tinyurl.com', 't.co', 'cutt.ly', 'rb.gy', 'is.gd',
        'shorturl.at', 'tiny.cc', 'goo.gl', 'ow.ly', 's.id', 'rebrand.ly',
        'buff.ly', 'lnkd.in', 'v.gd', 'cli.re',
    ];

    private const RISKY_TLDS = [
        'top', 'xyz', 'click', 'icu', 'buzz', 'cfd', 'sbs',
        'tk', 'ml', 'ga', 'cf', 'gq', 'pw', 'work', 'fun', 'vip', 'loan',
    ];

    private const TWO_PART_SUFFIXES = [
        'com.gh', 'gov.gh', 'edu.gh', 'org.gh', 'net.gh', 'mil.gh',
        'co.uk', 'org.uk', 'com.ng', 'co.za', 'com.au',
    ];

    /**
     * Split a lowercase host into subdomains, registrable domain label, and TLD.
     *
     * @return array{subdomains:list<string>,domain:string,tld:string,registrable:string}
     */
    public static function splitHost(string $host): array
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [
                'subdomains'  => [],
                'domain'      => $host,
                'tld'         => '',
                'registrable' => $host,
            ];
        }

        foreach (self::TWO_PART_SUFFIXES as $suffix) {
            if ($host === $suffix) {
                return ['subdomains' => [], 'domain' => '', 'tld' => $suffix, 'registrable' => $suffix];
            }
            if (str_ends_with($host, '.' . $suffix)) {
                $stem = substr($host, 0, -(strlen($suffix) + 1));
                $parts = explode('.', $stem);
                $domain = array_pop($parts);
                return [
                    'subdomains'  => $parts,
                    'domain'      => $domain,
                    'tld'         => $suffix,
                    'registrable' => $domain . '.' . $suffix,
                ];
            }
        }

        $parts = explode('.', $host);
        if (count($parts) === 1) {
            return ['subdomains' => [], 'domain' => $host, 'tld' => '', 'registrable' => $host];
        }

        $tld = array_pop($parts);
        $domain = array_pop($parts);
        return [
            'subdomains'  => $parts,
            'domain'      => $domain,
            'tld'         => $tld,
            'registrable' => $domain . '.' . $tld,
        ];
    }

    public static function isShortener(string $host): bool
    {
        $host = strtolower(rtrim($host, '.'));
        $parts = self::splitHost($host);
        return in_array($host, self::SHORTENERS, true)
            || in_array($parts['registrable'], self::SHORTENERS, true);
    }

    /**
     * Analyse one parsed link and return emitted signals.
     *
     * @param array<string,mixed> $link
     * @param array<string,array<string,mixed>> $catalog
     * @return list<array<string,mixed>>
     */
    public static function analyse(array $link, array $catalog = self::CATALOG): array
    {
        $host = strtolower(rtrim((string) ($link['host'] ?? ''), '.'));
        if ($host === '') {
            return [];
        }

        $path       = (string) ($link['path'] ?? '');
        $scheme     = $link['scheme'] ?? null;
        $port       = $link['port'] ?? null;
        $userinfo   = $link['userinfo'] ?? null;
        $isIdn      = !empty($link['is_idn']) || str_contains($host, 'xn--');
        $ipLike     = !empty($link['ip_like']) || filter_var($host, FILTER_VALIDATE_IP) !== false;
        $obfuscated = !empty($link['obfuscated']);

        $parts   = self::splitHost($host);
        $signals = [];

        $emit = static function (string $code, string $detail) use (&$signals, $link, $catalog): void {
            if (!isset($catalog[$code])) {
                return;
            }
            $signals[] = [
                'code'     => $code,
                'category' => (string) ($catalog[$code]['category'] ?? 'link'),
                'weight'   => (int) $catalog[$code]['weight'],
                'snippet'  => (string) ($link['raw'] ?? $link['url'] ?? ''),
                'start'    => (int) ($link['start'] ?? 0),
                'length'   => (int) ($link['length'] ?? 0),
                'detail'   => $detail,
            ];
        };

        if ($ipLike) {
            $emit('LINK_IP_HOST', "Host '{$host}' is an IP or numeric host");
        }
        if ($isIdn) {
            $emit('LINK_PUNYCODE', "Host '{$host}' uses internationalised characters");
        }

        $lookalike = Lookalike::check($host);
        if ($lookalike !== null) {
            $emit(
                'LINK_LOOKALIKE',
                "Host '{$host}' resembles '{$lookalike['brand']}' ({$lookalike['reason']})"
            );
        }

        if ($userinfo !== null && $userinfo !== '') {
            $emit('LINK_USERINFO', "URL embeds userinfo before '{$host}'");
        }
        if ($obfuscated) {
            $emit('LINK_OBFUSCATED', 'Link uses obfuscated dots or scheme');
        }
        if ($port !== null && !in_array((int) $port, [80, 443], true)) {
            $emit('LINK_NON_STD_PORT', "Non-standard port {$port}");
        }
        if (self::isShortener($host)) {
            $emit('LINK_SHORTENER', "Shortener '{$parts['registrable']}' hides destination");
        }
        if ($parts['tld'] !== '' && in_array($parts['tld'], self::RISKY_TLDS, true)) {
            $emit('LINK_RISKY_TLD', "Throwaway/high-risk TLD '.{$parts['tld']}'");
        }

        // Ignore a leading 'www' when counting subdomain depth.
        $subs = $parts['subdomains'];
        if (isset($subs[0]) && preg_match('/^www\d*$/i', $subs[0]) === 1) {
            array_shift($subs);
        }
        if (count($subs) >= 2) {
            $emit('LINK_SUBDOMAINS', 'Excessive subdomains (' . count($subs) . ' levels)');
        }

        if ($path !== '' && preg_match(
            '~(?:^|/|[?&=_\-])(?:login|signin|sign-in|verify|verification|secure|account|update|kyc|confirm|wallet|pin|otp|passcode|password|claim|restore|activate)\b~i',
            $path
        ) === 1) {
            $emit('LINK_CRED_PATH', 'Path resembles a login/verification page');
        }

        if ($lookalike === null && !Brands::isOfficialHost($host) && $path !== '') {
            $brandAlternation = implode('|', array_map(
                static fn(string $b): string => preg_quote($b, '~'),
                array_keys(Brands::LIST)
            ));
            if (preg_match('~\b(' . $brandAlternation . ')\b~i', $path, $bm) === 1) {
                $emit('LINK_BRAND_PATH', "Brand '{$bm[1]}' in path of unrelated host '{$host}'");
            }
        }

        if ($parts['domain'] !== '' && substr_count($parts['domain'], '-') >= 2) {
            $emit('LINK_HYPHEN_HOST', "Multi-hyphen domain '{$parts['registrable']}'");
        }

        if ($scheme === 'http') {
            $emit('LINK_INSECURE_HTTP', 'Explicit unencrypted http:// link');
        }

        return $signals;
    }

    /**
     * Score a RedirectResolver::resolve() result (Phase 3).
     *
     * Runs LinkRules::analyse() (and Lookalike::check()) on the final
     * destination host so a harmless-looking shortener that lands on a
     * lookalike/risky domain receives those destination signals.
     *
     * @param array<string,mixed> $resolution
     * @param array<string,mixed> $originalLink
     * @param array<string,array<string,mixed>> $catalog
     * @return list<array<string,mixed>>
     */
    public static function analyseResolution(
        array $resolution,
        array $originalLink = [],
        array $catalog = self::CATALOG
    ): array {
        $signals = [];
        $snippet = (string) ($originalLink['raw'] ?? $originalLink['url'] ?? $resolution['initial_url'] ?? '');
        $start   = (int) ($originalLink['start'] ?? 0);
        $length  = (int) ($originalLink['length'] ?? 0);

        $emit = static function (string $code, string $detail) use (&$signals, $snippet, $start, $length, $catalog): void {
            if (!isset($catalog[$code])) {
                return;
            }
            $signals[] = [
                'code'     => $code,
                'category' => (string) ($catalog[$code]['category'] ?? 'link'),
                'weight'   => (int) $catalog[$code]['weight'],
                'snippet'  => $snippet,
                'start'    => $start,
                'length'   => $length,
                'detail'   => $detail,
            ];
        };

        $hops = $resolution['hops'] ?? [];
        if (!empty($resolution['loop']) || !empty($resolution['truncated']) || count($hops) >= 3) {
            $reason = !empty($resolution['loop'])
                ? 'redirect loop detected'
                : (!empty($resolution['truncated']) ? 'exceeded max hop cap' : count($hops) . ' hops');
            $emit('LINK_REDIRECT_CHAIN', "Redirect chain ({$reason})");
        }

        $initialHost = strtolower(rtrim((string) ($resolution['initial_host'] ?? $originalLink['host'] ?? ''), '.'));
        $finalHost   = strtolower(rtrim((string) ($resolution['final_host'] ?? ''), '.'));
        if ($initialHost !== '' && $finalHost !== '') {
            $initReg  = self::splitHost($initialHost)['registrable'];
            $finalReg = self::splitHost($finalHost)['registrable'];
            if ($initReg !== '' && $finalReg !== '' && $initReg !== $finalReg) {
                $emit('LINK_REDIRECT_CROSS_DOMAIN', "Redirected from '{$initReg}' to '{$finalReg}'");
            }
        }

        if (!empty($resolution['refused'])) {
            $why = (string) ($resolution['error'] ?? 'ssrf_refused');
            $emit('LINK_REDIRECT_REFUSED', "SSRF guard refused redirect target ({$why})");
            $emit('REP_UNREACHABLE', "Redirect target refused ({$why})");
            return $signals;
        }

        if (!empty($resolution['unreachable'])) {
            $why = (string) ($resolution['error'] ?? 'unreachable');
            $emit('REP_UNREACHABLE', "Link could not be reached ({$why})");
        }

        $finalUrl   = (string) ($resolution['final_url'] ?? '');
        $initialUrl = (string) ($resolution['initial_url'] ?? $originalLink['url'] ?? '');
        if ($finalHost !== '' && $finalUrl !== '' && strtolower($finalUrl) !== strtolower($initialUrl)) {
            $parts = parse_url($finalUrl);
            if ($parts !== false) {
                $path = (string) ($parts['path'] ?? '');
                if (isset($parts['query']) && $parts['query'] !== '') {
                    $path .= '?' . $parts['query'];
                }
                if (isset($parts['fragment']) && $parts['fragment'] !== '') {
                    $path .= '#' . $parts['fragment'];
                }
                $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : null;
                $port   = isset($parts['port']) ? (int) $parts['port'] : null;
                $defaultPort = $scheme === 'https' ? 443 : 80;

                $finalLink = [
                    'raw'        => $snippet,
                    'url'        => $finalUrl,
                    'scheme'     => $scheme,
                    'host'       => $finalHost,
                    'is_idn'     => str_contains($finalHost, 'xn--'),
                    'ip_like'    => filter_var($finalHost, FILTER_VALIDATE_IP) !== false,
                    'port'       => ($port !== null && $port !== $defaultPort) ? $port : null,
                    'userinfo'   => $parts['user'] ?? null,
                    'path'       => $path,
                    'obfuscated' => false,
                    'start'      => $start,
                    'length'     => $length,
                ];

                foreach (self::analyse($finalLink, $catalog) as $destSig) {
                    $destSig['detail'] = "Final destination '{$finalHost}': " . $destSig['detail'];
                    $signals[] = $destSig;
                }
            }
        }

        return $signals;
    }
}

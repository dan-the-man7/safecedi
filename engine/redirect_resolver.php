<?php
declare(strict_types=1);

namespace SafeCedi;

require_once __DIR__ . '/ssrf_guard.php';

/**
 * Guarded redirect-chain resolver (Phase 3 signature feature).
 *
 * Follows HTTP 301/302/303/307/308 redirects MANUALLY up to SsrfGuard::MAX_HOPS:
 *   - Calls SsrfGuard::check() BEFORE every hop (never only the first).
 *   - Pins the validated IP via CURLOPT_RESOLVE so DNS cannot change between
 *     the guard check and the TCP connection (prevents DNS rebinding).
 *   - Enforces 5s timeout, 256 KB body cap, http/https only, SSL verify ON,
 *     no cookies, and HEAD-first with ranged-GET fallback.
 *   - Logs every SSRF refusal as one line via error_log().
 *
 * Both the HTTP client and DNS resolver are injectable so unit tests run
 * deterministically offline against fake redirect graphs.
 */
final class RedirectResolver
{
    public const USER_AGENT = 'SafeCedi-LinkResolver/1.0';
    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];
    private const MAX_HEADER_BYTES = 32768;

    /**
     * Resolve a URL's redirect chain safely.
     *
     * @param callable|null $http    fn(string $url, array $check): array{status_code?:?int,headers?:array<string,string>,error?:?string,oversized?:bool,timeout?:bool}
     * @param callable|null $dns     fn(string $host): string[]
     * @param array<string,mixed> $context Optional submission/url context for refusal logs
     * @return array{
     *   initial_url:string,
     *   initial_host:string,
     *   final_url:string,
     *   final_host:string,
     *   hops:list<array{hop_number:int,url:string,host:string,resolved_ip:?string,status_code:?int,refused:bool,refused_reason:?string}>,
     *   loop:bool,
     *   truncated:bool,
     *   refused:bool,
     *   unreachable:bool,
     *   error:?string
     * }
     */
    public static function resolve(
        string $url,
        ?callable $http = null,
        ?callable $dns = null,
        array $context = []
    ): array {
        $http ??= [self::class, 'defaultHttp'];
        $currentUrl = trim($url);
        $initialHost = self::extractHost($currentUrl);

        $hops = [];
        $visited = [];
        $loop = false;
        $truncated = false;
        $refused = false;
        $unreachable = false;
        $error = null;
        $finalUrl = $currentUrl;
        $finalHost = $initialHost;

        for ($hop = 1; $hop <= SsrfGuard::MAX_HOPS; $hop++) {
            $visited[$currentUrl] = true;

            // Re-run the SSRF guard on EVERY hop before opening a socket.
            $check = SsrfGuard::check($currentUrl, $dns);
            if ($check['ok'] !== true) {
                $hopHost = (string) ($check['host'] ?? self::extractHost($currentUrl));
                $resolvedIp = isset($check['ips'][0]) ? (string) $check['ips'][0] : null;
                $reason = self::clip((string) $check['reason'], 120);

                $hops[] = [
                    'hop_number'     => $hop,
                    'url'            => self::clip($currentUrl, 2048),
                    'host'           => self::clip($hopHost, 255),
                    'resolved_ip'    => $resolvedIp !== null ? self::clip($resolvedIp, 45) : null,
                    'status_code'    => null,
                    'refused'        => true,
                    'refused_reason' => $reason,
                ];

                self::logRefusal($hop, $currentUrl, $reason, $context);
                $refused = true;
                $finalUrl = $currentUrl;
                $finalHost = $hopHost;
                $error = $reason;
                break;
            }

            $hopHost = (string) $check['host'];
            $resolvedIp = (string) $check['ips'][0];
            $finalUrl = $currentUrl;
            $finalHost = $hopHost;

            $resp = $http($currentUrl, $check);
            $status = isset($resp['status_code']) ? (int) $resp['status_code'] : null;

            if (!empty($resp['oversized'])) {
                $hops[] = self::okHop($hop, $currentUrl, $hopHost, $resolvedIp, $status);
                $unreachable = true;
                $error = 'response_too_large';
                break;
            }
            if (!empty($resp['timeout'])) {
                $hops[] = self::okHop($hop, $currentUrl, $hopHost, $resolvedIp, $status);
                $unreachable = true;
                $error = 'timeout';
                break;
            }
            if (!empty($resp['error']) || $status === null) {
                $hops[] = self::okHop($hop, $currentUrl, $hopHost, $resolvedIp, $status);
                $unreachable = true;
                $error = (string) ($resp['error'] ?? 'fetch_failed');
                break;
            }

            $hops[] = self::okHop($hop, $currentUrl, $hopHost, $resolvedIp, $status);

            if (!in_array($status, self::REDIRECT_STATUSES, true)) {
                break;
            }

            $location = self::headerValue($resp['headers'] ?? [], 'location');
            if ($location === null || $location === '') {
                // Redirect status without Location cannot be followed further.
                break;
            }

            $nextUrl = self::resolveLocation($currentUrl, $location);
            if ($nextUrl === null) {
                $hops[] = [
                    'hop_number'     => $hop + 1,
                    'url'            => self::clip($location, 2048),
                    'host'           => '',
                    'resolved_ip'    => null,
                    'status_code'    => null,
                    'refused'        => true,
                    'refused_reason' => 'malformed_redirect',
                ];
                self::logRefusal($hop + 1, $location, 'malformed_redirect', $context);
                $refused = true;
                $error = 'malformed_redirect';
                break;
            }

            if (isset($visited[$nextUrl])) {
                $loop = true;
                $error = 'redirect_loop';
                break;
            }

            if ($hop === SsrfGuard::MAX_HOPS) {
                $truncated = true;
                break;
            }

            $currentUrl = $nextUrl;
        }

        return [
            'initial_url'  => $url,
            'initial_host' => $initialHost,
            'final_url'    => $finalUrl,
            'final_host'   => $finalHost,
            'hops'         => $hops,
            'loop'         => $loop,
            'truncated'    => $truncated,
            'refused'      => $refused,
            'unreachable'  => $unreachable,
            'error'        => $error,
        ];
    }

    /**
     * Default hardened cURL transport: HEAD first, ranged GET fallback if
     * HEAD is rejected (405/501) or yields no status.
     *
     * @param array<string,mixed> $check
     * @return array{status_code:?int,headers:array<string,string>,error:?string,oversized:bool,timeout:bool}
     */
    public static function defaultHttp(string $url, array $check): array
    {
        $res = self::curlOnce($url, $check, true);
        if ($res['oversized'] || $res['timeout']) {
            return $res;
        }
        if ($res['status_code'] === 405 || $res['status_code'] === 501 || $res['status_code'] === null) {
            $fallback = self::curlOnce($url, $check, false);
            if ($fallback['status_code'] !== null || $fallback['oversized'] || $fallback['timeout']) {
                return $fallback;
            }
        }
        return $res;
    }

    /**
     * Resolve a possibly relative Location header against the current URL.
     * Returns null only if the base URL cannot be parsed or header contains control chars.
     */
    public static function resolveLocation(string $baseUrl, string $location): ?string
    {
        $location = trim($location);
        if ($location === '') {
            return null;
        }

        // Reject ASCII control chars / newlines inside headers (header injection).
        if (preg_match('/[\x00-\x1F\x7F]/', $location) === 1) {
            return null;
        }

        // Explicit scheme (http:, https:, file:, javascript:, gopher:, ...):
        // return directly so SsrfGuard::check() inspects and refuses unsafe schemes.
        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $location) === 1) {
            return $location;
        }

        $base = parse_url($baseUrl);
        if ($base === false || !isset($base['scheme'], $base['host'])) {
            return null;
        }

        $scheme = strtolower($base['scheme']);
        $hostPart = $base['host'];
        $portPart = isset($base['port']) ? ':' . $base['port'] : '';
        $authority = $hostPart . $portPart;

        // Protocol-relative: //other.example/path
        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }

        // Fragment-only: #section
        if (str_starts_with($location, '#')) {
            $baseNoFrag = preg_replace('/#.*$/', '', $baseUrl) ?? $baseUrl;
            return $baseNoFrag . $location;
        }

        // Query-only: ?next=1
        if (str_starts_with($location, '?')) {
            $basePath = $base['path'] ?? '/';
            return $scheme . '://' . $authority . $basePath . $location;
        }

        // Split relative reference into path + optional ?query#fragment
        $qPos = strcspn($location, '?#');
        $relPath = substr($location, 0, $qPos);
        $suffix = substr($location, $qPos);

        if (str_starts_with($relPath, '/')) {
            $mergedPath = $relPath;
        } else {
            $basePath = $base['path'] ?? '/';
            $slashPos = strrpos($basePath, '/');
            $dir = $slashPos === false ? '/' : substr($basePath, 0, $slashPos + 1);
            $mergedPath = $dir . $relPath;
        }

        return $scheme . '://' . $authority . self::removeDotSegments($mergedPath) . $suffix;
    }

    private static function curlOnce(string $url, array $check, bool $headOnly): array
    {
        if (!function_exists('curl_init')) {
            return [
                'status_code' => null,
                'headers'     => [],
                'error'       => 'curl_unavailable',
                'oversized'   => false,
                'timeout'     => false,
            ];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return [
                'status_code' => null,
                'headers'     => [],
                'error'       => 'curl_init_failed',
                'oversized'   => false,
                'timeout'     => false,
            ];
        }

        $headers = [];
        $headerBytes = 0;
        $bodyBytes = 0;
        $oversized = false;

        $opts = [
            CURLOPT_FOLLOWLOCATION  => false, // NEVER auto-follow: SsrfGuard checks each hop
            CURLOPT_MAXREDIRS       => 0,
            CURLOPT_RESOLVE         => [SsrfGuard::pinnedResolveEntry($check)],
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => 0,
            CURLOPT_TIMEOUT         => SsrfGuard::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT  => SsrfGuard::TIMEOUT_SECONDS,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_USERAGENT       => self::USER_AGENT,
            CURLOPT_COOKIE          => '',
            CURLOPT_RETURNTRANSFER  => false,
            CURLOPT_NOBODY          => $headOnly,
            CURLOPT_HEADERFUNCTION  => static function ($curl, string $line) use (&$headers, &$headerBytes): int {
                $len = strlen($line);
                $headerBytes += $len;
                if ($headerBytes > self::MAX_HEADER_BYTES) {
                    return 0;
                }
                $trimmed = trim($line);
                if (str_starts_with(strtoupper($trimmed), 'HTTP/')) {
                    $headers = [];
                    return $len;
                }
                $colon = strpos($trimmed, ':');
                if ($colon !== false) {
                    $name = strtolower(trim(substr($trimmed, 0, $colon)));
                    $val = trim(substr($trimmed, $colon + 1));
                    $headers[$name] = $val;
                }
                return $len;
            },
            CURLOPT_WRITEFUNCTION   => static function ($curl, string $chunk) use (&$bodyBytes, &$oversized): int {
                $len = strlen($chunk);
                $bodyBytes += $len;
                if ($bodyBytes > SsrfGuard::MAX_BYTES) {
                    $oversized = true;
                    return 0; // aborts cURL transfer immediately
                }
                return $len;
            },
        ];

        if (!$headOnly) {
            $opts[CURLOPT_RANGE] = '0-1023';
        }

        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errMsg = curl_error($ch);
        curl_close($ch);

        $timeout = ($errno === CURLE_OPERATION_TIMEDOUT || $errno === CURLE_OPERATION_TIMEOUTED);

        return [
            'status_code' => $status > 0 ? $status : null,
            'headers'     => $headers,
            'error'       => $ok === false && !$oversized ? ($errMsg !== '' ? $errMsg : 'curl_error_' . $errno) : null,
            'oversized'   => $oversized,
            'timeout'     => $timeout,
        ];
    }

    /** @return array{hop_number:int,url:string,host:string,resolved_ip:?string,status_code:?int,refused:bool,refused_reason:?string} */
    private static function okHop(int $hop, string $url, string $host, string $ip, ?int $status): array
    {
        return [
            'hop_number'     => $hop,
            'url'            => self::clip($url, 2048),
            'host'           => self::clip($host, 255),
            'resolved_ip'    => self::clip($ip, 45),
            'status_code'    => $status,
            'refused'        => false,
            'refused_reason' => null,
        ];
    }

    private static function logRefusal(int $hop, string $url, string $reason, array $context): void
    {
        $ctxParts = [];
        if (isset($context['submission_id'])) {
            $ctxParts[] = 'submission_id=' . (int) $context['submission_id'];
        }
        if (isset($context['url_id'])) {
            $ctxParts[] = 'url_id=' . (int) $context['url_id'];
        }
        $ctx = $ctxParts === [] ? '' : ' ' . implode(' ', $ctxParts);
        $safeUrl = str_replace(["\r", "\n"], '', self::clip($url, 300));
        error_log("[SafeCedi][SSRF] Refused hop={$hop} reason={$reason}{$ctx} url={$safeUrl}");
    }

    private static function headerValue(array $headers, string $name): ?string
    {
        $target = strtolower($name);
        foreach ($headers as $k => $v) {
            if (strtolower((string) $k) === $target) {
                return is_array($v) ? (string) ($v[0] ?? '') : (string) $v;
            }
        }
        return null;
    }

    private static function removeDotSegments(string $path): string
    {
        $segments = explode('/', $path);
        $out = [];
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $seg;
        }
        $result = '/' . implode('/', $out);
        if (str_ends_with($path, '/') && !str_ends_with($result, '/')) {
            $result .= '/';
        }
        return $result;
    }

    private static function extractHost(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) ? strtolower(rtrim(trim($host, '[]'), '.')) : '';
    }

    private static function clip(string $s, int $max): string
    {
        return mb_substr($s, 0, $max, 'UTF-8');
    }
}

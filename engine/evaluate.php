<?php
declare(strict_types=1);

/** Owner: M3. The entry point the app calls (docs/integration-contract.md). */

require_once __DIR__ . '/rules.php';
require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/redirect_resolver.php';

use SafeCedi\Engine;
use SafeCedi\LinkRules;
use SafeCedi\RedirectResolver;
use SafeCedi\Rules;
use SafeCedi\UrlExtractor;

/**
 * Map a 0..100 risk score to one of the four user-facing bands.
 * Justified from the tune split in docs/m3-thresholds.md:
 *   - 0..14  Looks Safe  (routine balance / USSD notices sit at 0..5)
 *   - 15..29 Unclear     (single weak/ambiguous clue; max legit tune = 15)
 *   - 30..59 Suspicious  (multiple medium clues; min scam tune = 40)
 *   - 60+    Dangerous   (corroborated high-risk signals; 0 legit rows here)
 */
function score_band(int $score): string
{
    return match (true) {
        $score >= 60 => 'Dangerous',
        $score >= 30 => 'Suspicious',
        $score >= 15 => 'Unclear',
        default      => 'Looks Safe',
    };
}

/** Database ENUM slug matching verdicts.band. */
function band_slug(string $band): string
{
    return match ($band) {
        'Dangerous'  => 'dangerous',
        'Suspicious' => 'suspicious',
        'Unclear'    => 'unclear',
        default      => 'looks_safe',
    };
}

/**
 * @param array<string,array<string,mixed>> $resolutions RedirectResolver results keyed by link url
 */
function evaluate(string $text, array $resolutions = []): array
{
    $r = Engine::evaluate($text, Rules::starter(), true, LinkRules::CATALOG, $resolutions);
    $r['band'] = score_band($r['score']);
    $r['band_slug'] = band_slug($r['band']);
    foreach ($r['signals'] as &$s) {
        $s['rule']  = $s['code'];
        $s['match'] = $s['snippet'];
    }
    unset($s);
    return $r;
}

/** Links followed per message, so one paste cannot make the server fetch dozens. */
const LINK_FOLLOW_MAX = 3;
/** Seconds allowed for following all links in one message. */
const LINK_FOLLOW_BUDGET = 8;

/**
 * evaluate(), after following each link with M3's RedirectResolver.
 *
 * evaluate() itself never touches the network, so the tests and the corpus
 * can re-run it. This is what check.php calls. For the first LINK_FOLLOW_MAX
 * links it runs RedirectResolver::resolve() (SSRF guard on every hop), then
 * hands the chains to the engine, which scores them with
 * LinkRules::analyseResolution(). Each link keeps its chain under
 * ['resolution'] so save_check() can write url_resolutions.
 *
 * The resolver has a 5-second limit per request but no limit for a whole
 * chain, so the wrapper adds one: once LINK_FOLLOW_BUDGET has passed, any
 * further request is answered as a timeout without being sent.
 *
 * @param callable|null $resolve fn(string $url, callable $http): array  (tests inject this)
 */
function evaluate_with_links(string $text, ?callable $resolve = null): array
{
    $resolve ??= static fn(string $url, callable $http): array => RedirectResolver::resolve($url, $http);

    $deadline = microtime(true) + LINK_FOLLOW_BUDGET;
    $http = static function (string $url, array $check) use ($deadline): array {
        if (microtime(true) >= $deadline) {
            return ['status_code' => null, 'headers' => [], 'error' => 'time_budget', 'oversized' => false, 'timeout' => true];
        }
        return RedirectResolver::defaultHttp($url, $check);
    };

    $links = UrlExtractor::extract(mb_substr($text, 0, Engine::MAX_INPUT_CHARS, 'UTF-8'));
    $resolutions = [];
    foreach (array_slice($links, 0, LINK_FOLLOW_MAX) as $link) {
        if (microtime(true) >= $deadline) {
            break;
        }
        $res = $resolve((string) $link['url'], $http);
        $resolutions[$link['url']] = $res;

        foreach ($res['hops'] as $hop) {
            if (!empty($hop['refused']) && function_exists('app_log')) {
                // TC15: every refusal lands in the app log too (host and
                // reason only, never the message).
                app_log('warning', 'ssrf_refused', [
                    'hop' => $hop['hop_number'], 'host' => $hop['host'], 'reason' => $hop['refused_reason'],
                ]);
            }
        }
    }

    $r = evaluate($text, $resolutions);
    foreach ($r['urls'] as $i => $u) {
        if (isset($resolutions[$u['url']])) {
            $r['urls'][$i]['resolution'] = $resolutions[$u['url']];
        }
    }
    return $r;
}

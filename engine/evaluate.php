<?php
declare(strict_types=1);

/** Owner: M3. The entry point the app calls (docs/integration-contract.md). */

require_once __DIR__ . '/rules.php';
require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/redirect_resolver.php';
require_once __DIR__ . '/reputation.php';

use SafeCedi\Engine;
use SafeCedi\LinkRules;
use SafeCedi\RedirectResolver;
use SafeCedi\Reputation;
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
 * Each followed link's final site is then looked up in Google Safe
 * Browsing through M3's Reputation class (cached in reputation_cache), and
 * a match adds REP_SAFEBROWSING. With no SAFE_BROWSING_API_KEY, or if
 * Google does not answer, the link is scored on local rules alone and the
 * result page says the lookup was unavailable.
 *
 * @param callable|null $resolve    fn(string $url, callable $http): array  (tests inject this)
 * @param callable|null $reputation fn(string $host, array $link): array    (tests inject this)
 */
function evaluate_with_links(string $text, ?callable $resolve = null, ?callable $reputation = null): array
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

    return add_reputation($r, $reputation);
}

/**
 * Look up each followed link's final site in Google Safe Browsing and add
 * REP_SAFEBROWSING (once per message) when Google has flagged it. A site
 * the SSRF guard refused is not looked up: there is no public site to ask
 * about. Each link keeps the answer under ['reputation'] for the result page.
 *
 * @param callable|null $reputation fn(string $host, array $link): array  (Reputation::checkHost() shape)
 */
function add_reputation(array $r, ?callable $reputation = null): array
{
    if ($reputation === null) {
        $checker = new Reputation();
        $reputation = static fn(string $host, array $link): array => $checker->checkHost($host, $link);
    }

    $seen = array_fill_keys(array_column($r['signals'], 'code'), true);
    $asked = [];
    foreach ($r['urls'] as $i => $u) {
        $res = $u['resolution'] ?? null;
        if (!is_array($res) || !empty($res['refused'])) {
            continue;
        }
        $host = strtolower((string) ($res['final_host'] ?: ($u['host'] ?? '')));
        if ($host === '') {
            continue;
        }
        try {
            $asked[$host] ??= $reputation($host, $u);
        } catch (Throwable $e) {
            // A database or network fault here must never cost the visitor
            // their verdict.
            if (function_exists('app_log')) {
                app_log('warning', 'safe_browsing_failed', ['host' => $host, 'error' => $e->getMessage()]);
            }
            $asked[$host] = ['host' => $host, 'flagged' => false, 'available' => false, 'status' => 'unavailable', 'signal' => null];
        }
        $rep = $asked[$host];
        $r['urls'][$i]['reputation'] = $rep;

        $sig = $rep['signal'] ?? null;
        if (!empty($rep['flagged']) && is_array($sig) && !isset($seen[$sig['code']])) {
            $seen[$sig['code']] = true;
            $sig['rule']  = $sig['code'];
            $sig['match'] = $sig['snippet'];
            $r['signals'][] = $sig;
            $r['raw_score'] += (int) $sig['weight'];
        }
    }

    $r['score'] = max(0, min(Engine::MAX_SCORE, (int) $r['raw_score']));
    $r['band'] = score_band($r['score']);
    $r['band_slug'] = band_slug($r['band']);
    return $r;
}

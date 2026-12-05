<?php
declare(strict_types=1);

namespace SafeCedi;

require_once __DIR__ . '/url_extractor.php';
require_once __DIR__ . '/link_rules.php';

/**
 * The rule engine.
 *
 * evaluate() is a PURE function: same text + same rules => same result.
 * No database, no clock, no network, no globals. That is what makes it
 * testable against the corpus and re-runnable on old submissions (Phase 3).
 *
 * Result shape (this is what M4's evidence panel and M2's verdict_signals use):
 *   [
 *     'score'          => int 0..100,
 *     'raw_score'      => int (sum of weights before the cap),
 *     'signals'        => [ ['code','category','weight','snippet','start','length'], ... ],
 *     'urls'           => [ ['raw','url','normalised','host',...], ... ],
 *     'engine_version' => string,
 *   ]
 *
 * 'start' and 'length' are CHARACTER offsets into the (truncated) original
 * text, so M4 can highlight the matched snippet inline.
 *
 * Each rule/heuristic fires at most once per message, so repeating a trigger
 * or pasting the same risky link twice cannot inflate the score.
 */
final class Engine
{
    public const VERSION = '0.3.0-phase3';
    public const MAX_INPUT_CHARS = 5000;   // bounds regex work on hostile input
    public const MAX_SCORE = 100;

    /**
     * @param array<int,array<string,mixed>> $rules
     * @param array<string,array<string,mixed>> $linkCatalog
     * @param array<string,array<string,mixed>> $resolutions Keyed by link url or raw text
     */
    public static function evaluate(
        string $text,
        array $rules,
        bool $includeLinkAnalysis = true,
        array $linkCatalog = LinkRules::CATALOG,
        array $resolutions = []
    ): array {
        // Scrub invalid UTF-8 so the /u regexes never silently fail.
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        $text = mb_substr($text, 0, self::MAX_INPUT_CHARS, 'UTF-8');

        $signals = [];
        $seenCodes = [];
        $disabledCodes = [];
        $raw = 0;

        foreach ($rules as $rule) {
            $code = (string) ($rule['code'] ?? '');
            if (empty($rule['active'])) {
                if ($code !== '') {
                    $disabledCodes[$code] = true;
                }
                continue;
            }
            $hit = self::applyRule($text, $rule);
            if ($hit === null || isset($seenCodes[$hit['code']])) {
                continue;
            }
            $seenCodes[$hit['code']] = true;
            $signals[] = $hit;
            $raw += $hit['weight'];
        }

        $urls = [];
        if ($includeLinkAnalysis) {
            $extracted = UrlExtractor::extract($text);
            foreach ($extracted as $link) {
                $link['normalised'] = $link['url']; // matches M2's save_check() expectation
                $urls[] = $link;
                foreach (LinkRules::analyse($link, $linkCatalog) as $sig) {
                    $code = $sig['code'];
                    if (isset($disabledCodes[$code]) || isset($seenCodes[$code])) {
                        continue;
                    }
                    $seenCodes[$code] = true;
                    $signals[] = $sig;
                    $raw += $sig['weight'];
                }

                $res = $resolutions[$link['url']] ?? $resolutions[$link['raw']] ?? null;
                if (is_array($res)) {
                    foreach (LinkRules::analyseResolution($res, $link, $linkCatalog) as $sig) {
                        $code = $sig['code'];
                        if (isset($disabledCodes[$code]) || isset($seenCodes[$code])) {
                            continue;
                        }
                        $seenCodes[$code] = true;
                        $signals[] = $sig;
                        $raw += $sig['weight'];
                    }
                }
            }
        }

        return [
            'score'          => max(0, min(self::MAX_SCORE, $raw)),
            'raw_score'      => $raw,
            'signals'        => $signals,
            'urls'           => $urls,
            'engine_version' => self::VERSION,
        ];
    }

    /** @return array<string,mixed>|null */
    private static function applyRule(string $text, array $rule): ?array
    {
        $n = @preg_match_all($rule['pattern'], $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        if ($n === false || $n === 0) {
            return null; // bad pattern or no match: fail quiet, never crash the page
        }

        foreach ($matches as $m) {
            [$snippet, $byteOffset] = $m[0];

            // Context check: ignore hits preceded by a negation like "never".
            if (!empty($rule['exclude'])) {
                $before = mb_strcut($text, max(0, $byteOffset - 50), min(50, $byteOffset), 'UTF-8');
                // Only the current sentence counts: a "never" in an earlier
                // sentence must not cancel a real ask in this one.
                if (preg_match('~[^.!?\n]*$~u', $before, $tail) === 1) {
                    $before = $tail[0];
                }
                if (@preg_match($rule['exclude'], $before) === 1) {
                    continue;
                }
            }

            return [
                'code'     => (string) $rule['code'],
                'category' => (string) $rule['category'],
                'weight'   => (int) $rule['weight'],
                'snippet'  => $snippet,
                'start'    => mb_strlen(substr($text, 0, $byteOffset), 'UTF-8'),
                'length'   => mb_strlen($snippet, 'UTF-8'),
            ];
        }

        return null;
    }
}

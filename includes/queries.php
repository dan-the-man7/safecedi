<?php
/**
 * Queries  (owner: M2, Data & Backend Core)
 *
 * Everything that reads or writes the detector's own tables lives here, so
 * there is one place to look when a query is slow or wrong.
 *
 * Uses the helpers in db.php. No SQL is built by joining strings: every
 * value reaches MySQL through a placeholder.
 */
declare(strict_types=1);

require_once __DIR__ . '/db.php';


/**
 * The engine reports a band as a display string ('Looks Safe'), while the
 * verdicts column is an ENUM ('looks_safe'). Display text does not belong
 * in a database column, so the mapping happens here rather than widening
 * the ENUM.
 *
 * The integration contract says band may be null in Phase 01, so an
 * unknown or missing band falls back to 'unclear' rather than throwing.
 * Saying "unclear" honestly is better than refusing to save the check.
 */
function band_to_column(?string $band): string
{
    return match ($band) {
        'Looks Safe' => 'looks_safe',
        'Unclear'    => 'unclear',
        'Suspicious' => 'suspicious',
        'Dangerous'  => 'dangerous',
        default      => 'unclear',
    };
}


/**
 * Rule codes to rule ids, read once per request.
 *
 * Signals arrive from the engine carrying a code, not an id, because
 * evaluate() is a pure function and never touches the database.
 */
function rule_id_map(): array
{
    static $map = null;

    if ($map === null) {
        $map = [];
        foreach (db_all('SELECT id, rule_code FROM rules') as $row) {
            $map[$row['rule_code']] = (int) $row['id'];
        }
    }

    return $map;
}


/**
 * Save one complete check.
 *
 * $result is exactly what engine/evaluate.php returned.
 * $urls is whatever M3's extractor found, each entry
 *   ['raw' => ..., 'normalised' => ..., 'host' => ...].
 *
 * Returns the new submission id.
 *
 * ALL OF IT OR NONE OF IT. The submission, its URLs, the verdict and every
 * signal are written inside one transaction. Without that, a failure part
 * way through would leave a verdict in the database with no signals
 * attached, and the evidence panel would show a score with nothing behind
 * it. That is the one thing this product promises never to do.
 */
function save_check(
    string $text,
    array $result,
    array $urls = [],
    ?int $userId = null,
    ?string $senderNumber = null,
    string $ipHash = ''
): int {
    $ruleIds = rule_id_map();
    $missing = [];

    db_begin();

    try {
        db_run(
            'INSERT INTO submissions (user_id, raw_text, sender_number, ip_hash)
             VALUES (?, ?, ?, ?)',
            [$userId, $text, $senderNumber, $ipHash]
        );

        $submissionId = (int) db_insert_id();

        foreach ($urls as $url) {
            db_run(
                'INSERT INTO extracted_urls (submission_id, raw_url, normalised_url, host)
                 VALUES (?, ?, ?, ?)',
                [
                    $submissionId,
                    $url['raw'],
                    $url['normalised'] ?? $url['raw'],
                    $url['host'] ?? '',
                ]
            );

            // One url_resolutions row per redirect hop (M3's RedirectResolver
            // shape): the audit trail that shows the SSRF guard checked every
            // hop. Written here rather than through ResolutionStore::save(),
            // whose own commit would end this transaction early.
            $urlId = (int) db_insert_id();
            foreach ($url['resolution']['hops'] ?? [] as $hop) {
                db_run(
                    'INSERT INTO url_resolutions
                       (url_id, hop_number, hop_url, hop_host, resolved_ip, status_code, refused, refused_reason)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $urlId,
                        (int) $hop['hop_number'],
                        mb_substr((string) $hop['url'], 0, 2048),
                        mb_substr((string) $hop['host'], 0, 255),
                        $hop['resolved_ip'],
                        $hop['status_code'],
                        !empty($hop['refused']) ? 1 : 0,
                        $hop['refused_reason'],
                    ]
                );
            }
        }

        db_run(
            'INSERT INTO verdicts (submission_id, score, band, engine_version)
             VALUES (?, ?, ?, ?)',
            [
                $submissionId,
                (float) ($result['score'] ?? 0),
                band_to_column($result['band'] ?? null),
                // The engine names its own version. Reading it from config
                // would let the two drift, and then a stored verdict would
                // claim to come from an engine that never scored it.
                \SafeCedi\Engine::VERSION,
            ]
        );

        $verdictId = (int) db_insert_id();

        foreach ($result['signals'] ?? [] as $signal) {
            $code = $signal['rule'] ?? $signal['code'] ?? null;

            /*
              A code the rules table has never heard of. The verdict is
              still correct, because the engine worked the score out on its
              own, so the check is saved and this one piece of evidence is
              skipped and logged rather than losing the whole submission.

              It means the seed and the engine have drifted apart, which is
              a job for the 9 PM merge, not an error for the visitor.
            */
            if (!isset($ruleIds[$code])) {
                $missing[] = $code;
                continue;
            }

            db_run(
                'INSERT INTO verdict_signals
                   (verdict_id, rule_id, weight_contributed, matched_text, match_start, match_length)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [
                    $verdictId,
                    $ruleIds[$code],
                    (float) ($signal['weight'] ?? 0),
                    $signal['match'] ?? $signal['snippet'] ?? null,
                    // The contract does not promise these two, so they are
                    // stored when the engine supplies them and left null
                    // when it does not.
                    isset($signal['start'])  ? (int) $signal['start']  : null,
                    isset($signal['length']) ? (int) $signal['length'] : null,
                ]
            );
        }

        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }

    if ($missing !== []) {
        app_log('error', 'Signals skipped: rule codes not in the rules table', [
            'codes' => array_values(array_unique($missing)),
        ]);
    }

    return $submissionId;
}


/**
 * Every rule code the engine can emit that the rules table does not have.
 *
 * M5 can call this in the harness so the drift is caught before a gate
 * rather than during one.
 */
function rule_codes_missing(array $engineCodes): array
{
    return array_values(array_diff($engineCodes, array_keys(rule_id_map())));
}


/* ----------------------------------------------------------------------
   Reports and votes
   ---------------------------------------------------------------------- */

/**
 * File a report against a number or a host.
 *
 * It lands as 'pending'. A report only counts towards the crowd signal
 * once a moderator approves it, so one malicious reporter cannot move a
 * score on their own.
 */
function add_report(string $type, string $value, ?string $note = null, ?int $userId = null): int
{
    db_run(
        'INSERT INTO reports (user_id, report_type, reported_value, note)
         VALUES (?, ?, ?, ?)',
        [$userId, $type, $value, $note]
    );

    return (int) db_insert_id();
}


/**
 * Agree or disagree with a report.
 *
 * The unique key on (report_id, user_id) is what stops one person voting
 * twice, including when two clicks land at the same moment. Rather than
 * letting that throw, the second vote updates the first.
 */
function vote_on_report(int $reportId, int $userId, bool $agrees): void
{
    db_run(
        'INSERT INTO report_votes (report_id, user_id, agrees)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE agrees = VALUES(agrees)',
        [$reportId, $userId, $agrees ? 1 : 0]
    );
}


/**
 * Moderate a report. Only a pending report can be ruled on, so when two
 * moderators act on the same one the first decision stands.
 *
 * @return bool true if this call made the decision
 */
function review_report(int $reportId, int $moderatorId, string $decision): bool
{
    $stmt = db_run(
        "UPDATE reports
            SET status = ?, reviewed_by = ?, reviewed_at = NOW()
          WHERE id = ? AND status = 'pending'",
        [$decision, $moderatorId, $reportId]
    );
    return $stmt->rowCount() === 1;
}


/**
 * The moderation queue: reports nobody has ruled on yet, oldest first.
 *
 * Oldest first because a queue that shows the newest first leaves the
 * oldest report waiting forever.
 *
 * The vote tallies come back with the row instead of one query per report.
 * A queue of fifty reports would otherwise be fifty one round trips, and
 * that is the shape that quietly makes a page slow.
 *
 * idx_reports_status (status, created_at) carries this, so it reads down
 * the index rather than sorting the table.
 */
function pending_reports(int $limit = 50): array
{
    $limit = max(1, min(200, $limit));

    return db_all(
        "SELECT r.id,
                r.report_type,
                r.reported_value,
                r.note,
                r.created_at,
                r.user_id,
                u.display_name,
                COUNT(v.id)                                   AS votes,
                SUM(CASE WHEN v.agrees = 1 THEN 1 ELSE 0 END) AS agree_votes,
                -- How often this same value has already been approved. A
                -- moderator wants to know whether this is the first
                -- complaint or the fifth, and asking per row would turn a
                -- queue of fifty into fifty extra queries.
                (SELECT COUNT(*)
                   FROM reports prior
                  WHERE prior.report_type    = r.report_type
                    AND prior.reported_value = r.reported_value
                    AND prior.status         = 'approved')     AS approved_before
           FROM reports r
           LEFT JOIN users        u ON u.id = r.user_id
           LEFT JOIN report_votes v ON v.report_id = r.id
          WHERE r.status = 'pending'
          GROUP BY r.id, r.report_type, r.reported_value, r.note,
                   r.created_at, r.user_id, u.display_name
          ORDER BY r.created_at ASC
          LIMIT $limit"
    );
}


/**
 * How many reports are still waiting, for the queue heading.
 */
function pending_report_count(): int
{
    return (int) db_value("SELECT COUNT(*) FROM reports WHERE status = 'pending'");
}


/**
 * The verdict a submission received (the newest, if it was re-scored).
 */
function verdict_id_for_submission(int $submissionId): ?int
{
    $id = db_value(
        'SELECT id FROM verdicts WHERE submission_id = ? ORDER BY id DESC LIMIT 1',
        [$submissionId]
    );
    return $id === null || $id === false ? null : (int) $id;
}


/**
 * "Was this right?" from the result page. was_wrong = 1 is what the
 * rule-health dashboard counts against every rule that fired on the verdict.
 */
function add_feedback(int $verdictId, bool $wasWrong, ?string $comment = null, ?int $userId = null): int
{
    db_run(
        'INSERT INTO feedback (verdict_id, user_id, was_wrong, comment) VALUES (?, ?, ?, ?)',
        [$verdictId, $userId, $wasWrong ? 1 : 0, $comment]
    );
    return (int) db_insert_id();
}


/**
 * A signed-in person's own reports, newest first, for their account page.
 */
function reports_by_user(int $userId, int $limit = 20): array
{
    $limit = max(1, min(100, $limit));
    return db_all(
        "SELECT id, report_type, reported_value, note, status, created_at
           FROM reports
          WHERE user_id = ?
          ORDER BY created_at DESC, id DESC
          LIMIT $limit",
        [$userId]
    );
}


/**
 * How many verdicts a signed-in person has said were right or wrong.
 *
 * @return array{right:int,wrong:int}
 */
function feedback_counts_by_user(int $userId): array
{
    $row = db_one(
        'SELECT SUM(was_wrong = 0) AS right_count, SUM(was_wrong = 1) AS wrong_count
           FROM feedback WHERE user_id = ?',
        [$userId]
    ) ?? [];
    return ['right' => (int) ($row['right_count'] ?? 0), 'wrong' => (int) ($row['wrong_count'] ?? 0)];
}


/**
 * A reporter's trust score, derived from corroboration.
 *
 * Not stored and recalculated on the fly, so it cannot go stale after a
 * vote. It is the share of their reports that other people agreed with,
 * which means a reporter earns trust from the crowd rather than from
 * volume.
 *
 * Someone with no votes yet sits at the neutral 1.00 the users table
 * defaults to, because no evidence is not the same as bad evidence.
 */
function reporter_trust(int $userId): float
{
    $row = db_one(
        'SELECT COUNT(*)                                    AS votes,
                SUM(CASE WHEN v.agrees = 1 THEN 1 ELSE 0 END) AS agreed
           FROM report_votes v
           JOIN reports r ON r.id = v.report_id
          WHERE r.user_id = ?
            AND v.user_id <> r.user_id',
        [$userId]
    );

    $votes = (int) ($row['votes'] ?? 0);

    if ($votes === 0) {
        return 1.00;
    }

    // 0.00 to 2.00, so a well-corroborated reporter can count double and a
    // discredited one counts for nothing.
    return round(((int) $row['agreed'] / $votes) * 2, 2);
}


/* ----------------------------------------------------------------------
   The scam wall
   ---------------------------------------------------------------------- */

/**
 * One page of the public wall, newest first.
 *
 * $filters accepts 'band' and 'days'.
 *
 * LIMIT and OFFSET are cast to int rather than bound, because MySQL will
 * not accept a placeholder there when prepares are not emulated. Casting
 * is what makes that safe: a value that is not a number becomes 0, so
 * nothing a visitor types can reach the SQL.
 *
 * STRAIGHT_JOIN and FORCE INDEX are here because the optimiser gets this
 * one wrong, and EXPLAIN says why. The filter sits on verdicts while the
 * sort sits on submissions, so it leads with verdicts, collects every
 * flagged row and sorts the lot to find twenty. Walking the date index
 * newest first and stopping after twenty matches is the plan that suits
 * the page. Measured against 52,000 submissions: 59 ms down to 1 ms.
 *
 * The bet in the hint is that a decent share of submissions end up on the
 * wall, which holds while the site is scored the way it is now. If the
 * flagged share ever drops very low, re-measure, because then there would
 * be a long walk down the index to find twenty rows.
 */
function scam_wall(array $filters = [], int $page = 1, int $perPage = 20): array
{
    [$where, $params] = scam_wall_where($filters);

    $perPage = max(1, min(100, $perPage));
    $offset  = max(0, ($page - 1) * $perPage);

    return db_all(
        "SELECT STRAIGHT_JOIN
                s.id,
                s.raw_text,
                s.submitted_at,
                v.score,
                v.band
           FROM submissions s FORCE INDEX (idx_submissions_submitted_at)
           JOIN verdicts    v ON v.submission_id = s.id
          $where
          ORDER BY s.submitted_at DESC
          LIMIT $perPage OFFSET $offset",
        $params
    );
}


/**
 * How many rows the same filters match, for the pager.
 *
 * With no date filter nothing is being asked of submissions, and every
 * verdict has one, so the join would add 52,000 row lookups and no
 * information. Counting verdicts alone is answered straight out of the
 * band index: 27 ms down to 4 ms.
 */
function scam_wall_count(array $filters = []): int
{
    [$where, $params] = scam_wall_where($filters);

    if (empty($filters['days'])) {
        return (int) db_value("SELECT COUNT(*) FROM verdicts v $where", $params);
    }

    return (int) db_value(
        "SELECT COUNT(*)
           FROM submissions s
           JOIN verdicts    v ON v.submission_id = s.id
          $where",
        $params
    );
}


/**
 * Builds the WHERE clause both wall queries share, so the list and its
 * count can never drift apart and disagree about the page total.
 */
function scam_wall_where(array $filters): array
{
    $where  = [];
    $params = [];

    // Only ever show what the engine was actually worried about.
    $where[] = "v.band IN ('suspicious', 'dangerous')";

    if (!empty($filters['band'])) {
        $where[]  = 'v.band = ?';
        $params[] = $filters['band'];
    }

    if (!empty($filters['days'])) {
        $where[]  = 's.submitted_at >= DATE_SUB(NOW(), INTERVAL ? DAY)';
        $params[] = (int) $filters['days'];
    }

    return ['WHERE ' . implode(' AND ', $where), $params];
}


/* ----------------------------------------------------------------------
   Rule health, the dashboard
   ---------------------------------------------------------------------- */

/**
 * One row per rule: how often it fired and how often it fired on a verdict
 * a person afterwards said was wrong.
 *
 * This is the system grading itself, which is the part of the project that
 * must never be cut, so it covers every rule including the ones that have
 * never fired. A rule sitting at zero fires is a finding too.
 *
 * COUNT(DISTINCT ...) on both sides because a verdict can collect more than
 * one piece of feedback. A plain COUNT would multiply the fires by the
 * number of comments and quietly overstate everything.
 *
 * The rate is worked out in PHP rather than SQL, so a rule with no fires
 * reports "no data" instead of dividing by zero and reporting a confident
 * zero per cent.
 */
function rule_health(): array
{
    $rows = db_all(
        'SELECT r.id,
                r.rule_code,
                r.family,
                r.weight,
                r.active,
                COUNT(DISTINCT vs.verdict_id) AS fires,
                COUNT(DISTINCT CASE WHEN f.was_wrong = 1 THEN vs.verdict_id END) AS wrong
           FROM rules r
           LEFT JOIN verdict_signals vs ON vs.rule_id    = r.id
           LEFT JOIN feedback        f  ON f.verdict_id  = vs.verdict_id
          GROUP BY r.id, r.rule_code, r.family, r.weight, r.active
          ORDER BY fires DESC, r.rule_code ASC'
    );

    foreach ($rows as $index => $row) {
        $fires = (int) $row['fires'];
        $wrong = (int) $row['wrong'];

        $rows[$index]['fires'] = $fires;
        $rows[$index]['wrong'] = $wrong;

        // NULL, not 0.0, because never having fired is not the same as
        // having fired and never been wrong.
        $rows[$index]['false_positive_rate'] =
            $fires === 0 ? null : round(($wrong / $fires) * 100, 1);
    }

    return $rows;
}


/**
 * Hosts and numbers reported most often in the last week.
 *
 * Only approved reports count. A pending one has not been looked at by
 * anyone yet, so counting it would let a single person push a number to the
 * top of a public list just by reporting it over and over. The moderator is
 * the thing standing between a grudge and someone's number on a wall.
 */
function most_reported(int $days = 7, int $limit = 20): array
{
    $limit = max(1, min(100, $limit));

    return db_all(
        "SELECT report_type,
                reported_value,
                COUNT(*)        AS reports,
                MAX(created_at) AS last_reported
           FROM reports
          WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
            AND status = 'approved'
          GROUP BY report_type, reported_value
          ORDER BY reports DESC, last_reported DESC
          LIMIT $limit",
        [$days]
    );
}


/**
 * Checks per day for the last week, split by band.
 *
 * One row per day and band. A day with nothing in it has no row at all,
 * because the database can only report days it has rows for, so whatever
 * draws this has to fill the gaps itself.
 */
function band_trend(int $days = 7): array
{
    return db_all(
        'SELECT DATE(s.submitted_at) AS day,
                v.band,
                COUNT(*)             AS checks
           FROM submissions s
           JOIN verdicts    v ON v.submission_id = s.id
          WHERE s.submitted_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
          GROUP BY DATE(s.submitted_at), v.band
          ORDER BY day ASC, v.band ASC',
        [$days]
    );
}
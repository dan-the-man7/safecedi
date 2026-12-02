<?php
/**
 * Demo seed  (owner: M2, Data & Backend Core)
 *
 * Fills an empty database with a scam wall that looks alive and a week of
 * trend data, so the video is recorded against a site with history rather
 * than one empty form.
 *
 * It does not invent messages. It reads database/corpus.csv, runs each one
 * through the real engine and saves the result through the real write path,
 * so every verdict on the wall is one the live site would actually produce.
 * That also means running this is a working test of save_check().
 *
 * Run from the repo root:
 *   php database/demo-seed.php
 *
 * Only ever against the demo or test database. It adds rows and never
 * clears any, so run it once on a freshly rebuilt schema.
 */
declare(strict_types=1);

// bootstrap.php first, because db.php reads its settings through config()
// and expects the application to already be booted. Running it any other way
// would mean this script loads its own settings, and a demo seed that
// configures itself differently from the live site is worth nothing.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/queries.php';
require_once __DIR__ . '/../engine/evaluate.php';


$corpusPath = __DIR__ . '/corpus.csv';

$handle = fopen($corpusPath, 'r');
if ($handle === false) {
    exit("Could not open $corpusPath\n");
}

// First line is the header. fgetcsv gives the columns in file order, so the
// header is read into a map and the columns are reached by name. That way
// adding a column to the corpus does not shift everything along by one.
// The last argument is the escape character. PHP 8.4 refuses to assume one,
// and an empty string turns escaping off, which is what a CSV written by a
// spreadsheet expects.
$header  = fgetcsv($handle, 0, ',', '"', '');
$columns = array_flip($header);

if (!isset($columns['label'], $columns['text'])) {
    exit("corpus.csv needs at least a label and a text column\n");
}

$rows = [];
while (($line = fgetcsv($handle, 0, ',', '"', '')) !== false) {
    if (count($line) < 2) {
        continue;
    }
    $rows[] = $line;
}
fclose($handle);

$total = count($rows);
if ($total === 0) {
    exit("corpus.csv has no messages in it\n");
}

echo "Read $total messages from the corpus.\n";


/*
  Spread the messages back over seven days.

  Submitted_at is set afterwards with an UPDATE rather than passed into
  save_check(), because the real write path has no business accepting a
  made up timestamp. A demo convenience must not loosen the production
  code it is demonstrating.
*/
$saved   = 0;
$skipped = 0;

foreach ($rows as $index => $row) {
    $text = $row[$columns['text']];

    if (trim($text) === '') {
        $skipped = $skipped + 1;
        continue;
    }

    try {
        $result = evaluate($text);
    } catch (Throwable $e) {
        echo "Engine refused message $index: " . $e->getMessage() . "\n";
        $skipped = $skipped + 1;
        continue;
    }

    $submissionId = save_check(
        $text,
        $result,
        [],
        null,
        null,
        hash('sha256', 'demo-seed-' . ($index % 12))
    );

    // Walk backwards from now, a little under seven days spread evenly,
    // with the minutes varied so the wall is not a column of identical
    // timestamps.
    $minutesAgo = (int) round(($index / $total) * 7 * 24 * 60);
    $minutesAgo = $minutesAgo + (($index * 37) % 180);

    db_run(
        'UPDATE submissions SET submitted_at = DATE_SUB(NOW(), INTERVAL ? MINUTE) WHERE id = ?',
        [$minutesAgo, $submissionId]
    );

    db_run(
        'UPDATE verdicts SET created_at = DATE_SUB(NOW(), INTERVAL ? MINUTE) WHERE submission_id = ?',
        [$minutesAgo, $submissionId]
    );

    $saved = $saved + 1;
}

echo "Saved $saved checks, skipped $skipped.\n";


/*
  A few reports, so the most-reported table and the moderation queue have
  something in them.

  They are anonymous, which the schema allows, so the demo seed does not
  have to create fake accounts to make a screen look busy.

  Nothing here can belong to a real person. The hosts sit under .example and
  .test, which are reserved and can never be registered. The numbers use the
  021 prefix, which Ghana has not allocated to any mobile network, so they
  look like numbers without being anyone's. A demo must not put a real
  stranger on a public most-reported list.
*/
$reports = [
    ['number', '0219000111', 'Kept sending the same MoMo reversal story'],
    ['number', '0219000111', 'Same number, different wording'],
    ['number', '0219000333', 'Said they were from the network and asked for my PIN'],
    ['host',   'momo-verify.example', 'Page copied a network login screen'],
    ['host',   'momo-verify.example', 'Still up, still asking for a PIN'],
    ['host',   'short-link.test', 'Link hid where it was really going'],
];

$reportIds = [];
foreach ($reports as $report) {
    $reportIds[] = add_report($report[0], $report[1], $report[2]);
}

/*
  Approve all but the last one.

  most_reported() only counts approved reports, so without this the demo
  wall would show an empty table. The approval is written straight to the
  row rather than through review_report(), because there is no moderator
  here and inventing an account just to sign a demo row would be a lie in
  the audit trail. Leaving one pending gives the moderation queue something
  to show.
*/
$approved = array_slice($reportIds, 0, -1);
foreach ($approved as $reportId) {
    db_run("UPDATE reports SET status = 'approved' WHERE id = ?", [$reportId]);
}

echo "Added " . count($reports) . " reports, " . count($approved) . " approved.\n";


/*
  A little feedback, so the rule-health dashboard has a false-positive rate
  to show rather than a column of "no data".

  It marks the three highest scoring verdicts that came from messages the
  corpus labels legit. Those are exactly the calls that were wrong, so the
  dashboard is reporting a real mistake, not a planted one.
*/
$legitLabels = [];
foreach ($rows as $row) {
    if (strtolower(trim($row[$columns['label']])) === 'legit') {
        $legitLabels[] = $row[$columns['text']];
    }
}

$flagged = 0;
foreach ($legitLabels as $text) {
    $verdict = db_one(
        "SELECT v.id
           FROM verdicts   v
           JOIN submissions s ON s.id = v.submission_id
          WHERE s.raw_text = ?
            AND v.band IN ('suspicious', 'dangerous')
          LIMIT 1",
        [$text]
    );

    if ($verdict === null) {
        continue;
    }

    db_run(
        'INSERT INTO feedback (verdict_id, was_wrong, comment) VALUES (?, 1, ?)',
        [(int) $verdict['id'], 'This one was a real message from my network']
    );

    $flagged = $flagged + 1;
    if ($flagged >= 3) {
        break;
    }
}

echo "Marked $flagged verdicts as wrong for the rule-health figures.\n";
echo "Demo seed finished.\n";
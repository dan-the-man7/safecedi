<?php
/**
 * Rule health: the system grading itself, in public.  (owner: M4, UI)
 *
 * Open to everyone on purpose (build plan: "the system grades itself in
 * public"). It only reads: every figure comes from M2's queries in
 * includes/queries.php, and nothing here is invented or estimated.
 *
 *   rule_health()   - per rule: how often it fired and how often a person
 *                     said that verdict was wrong
 *   band_trend(7)   - checks per day for the last week, split by band
 *   most_reported() - approved reports from the last week
 */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_once APP_ROOT . '/includes/ui.php';

$loaded = true;
try {
    require_once APP_ROOT . '/includes/queries.php';
    $rules    = rule_health();
    $trendRaw = band_trend(7);
    $reported = most_reported(7, 10);
} catch (Throwable $e) {
    app_log('error', 'Rule health page could not load', ['error' => $e->getMessage()]);
    $loaded = false;
    $rules = $trendRaw = $reported = [];
}

/* --- The seven-day trend ---------------------------------------------------
   band_trend() only returns days that had checks, so the gaps are filled
   here: every one of the last seven days gets a row, even an empty one. */
$bands = ['looks_safe', 'unclear', 'suspicious', 'dangerous'];
$days  = [];
for ($i = 6; $i >= 0; $i--) {
    $day = date('Y-m-d', strtotime("-$i days"));
    $days[$day] = array_fill_keys($bands, 0);
}
foreach ($trendRaw as $row) {
    if (isset($days[$row['day']][$row['band']])) {
        $days[$row['day']][$row['band']] = (int) $row['checks'];
    }
}

$weekTotal   = 0;
$weekFlagged = 0;
$busiestDay  = 0;
foreach ($days as $counts) {
    $total = array_sum($counts);
    $weekTotal   += $total;
    $weekFlagged += $counts['suspicious'] + $counts['dangerous'];
    $busiestDay   = max($busiestDay, $total);
}

/* --- Rule figures ----------------------------------------------------------- */
$activeRules = array_filter($rules, static fn (array $r): bool => (int) $r['active'] === 1);
$firedRules  = array_filter($activeRules, static fn (array $r): bool => $r['fires'] > 0);
$wrongRules  = array_filter($rules, static fn (array $r): bool => $r['wrong'] > 0);
$mostFires   = $rules ? max(array_column($rules, 'fires')) : 0;

// A rule whose alerts are marked wrong this often is shown in red, so a
// moderator can see which one to demote first.
const FALSE_POSITIVE_WARN = 20.0;

/** "15.00" from a DECIMAL column, shown as "15". */
$weight = static fn ($w): string => rtrim(rtrim(number_format((float) $w, 2, '.', ''), '0'), '.');

$title = 'Rule health';
$description = 'How often each SafeCedi rule fires, and how often people say it was wrong.';
require APP_ROOT . '/templates/header.php';
?>
<header class="page-head">
  <h1 class="js-blur-in">Rule health</h1>
  <p>Which rules fire most, and how often people said the verdict was wrong. The detector grading itself, in public.</p>
</header>

<?php if (!$loaded): ?>
  <div class="empty-state" role="alert">
    <p><strong>The figures could not be loaded right now.</strong></p>
    <p>The database did not answer. Try again in a minute.</p>
  </div>
<?php else: ?>

<section class="stat-row glow-field" aria-label="This week in figures">
  <figure class="stat stat--lead">
    <figcaption class="stat__label">Checks, last 7 days</figcaption>
    <span class="stat__value"><?= number_format($weekTotal) ?></span>
  </figure>
  <figure class="stat">
    <figcaption class="stat__label">Flagged as scams</figcaption>
    <span class="stat__value"><?= $weekTotal > 0 ? e((string) round($weekFlagged / $weekTotal * 100)) . '%' : '–' ?></span>
    <p class="stat__note">Suspicious or dangerous: <?= number_format($weekFlagged) ?> of <?= number_format($weekTotal) ?> checks</p>
  </figure>
  <figure class="stat">
    <figcaption class="stat__label">Rules that fired</figcaption>
    <span class="stat__value"><?= count($firedRules) ?></span>
    <p class="stat__note">Out of <?= count($activeRules) ?> active rules. One that never fires is a finding too</p>
  </figure>
  <figure class="stat">
    <figcaption class="stat__label">Rules marked wrong</figcaption>
    <span class="stat__value"><?= count($wrongRules) ?></span>
    <p class="stat__note">At least once, from feedback on verdicts</p>
  </figure>
</section>

<div class="dash-grid glow-field">
  <section class="card" aria-labelledby="trend-title">
    <h2 id="trend-title">Checks per day</h2>
    <?php if ($weekTotal === 0): ?>
      <p class="hint">No checks in the last seven days yet. <a href="index.php">Check a message</a> to start the chart.</p>
    <?php else: ?>
      <ol class="trend">
        <?php foreach ($days as $day => $counts): $total = array_sum($counts); ?>
          <li class="trend__row">
            <span class="trend__day"><?= e(date('D j', strtotime($day))) ?></span>
            <span class="trend__bar" role="img"
                  aria-label="<?= e(date('l j F', strtotime($day))) ?>: <?= $total ?> checks, <?= $counts['looks_safe'] ?> looks safe, <?= $counts['unclear'] ?> unclear, <?= $counts['suspicious'] ?> suspicious, <?= $counts['dangerous'] ?> dangerous">
              <span class="trend__fill" style="--share: <?= $total ?>">
                <?php foreach ($counts as $band => $n): if ($n === 0) continue; ?>
                  <span class="trend__seg trend__seg--<?= e(band_ui($band)['slug']) ?>" style="--share: <?= $n ?>"></span>
                <?php endforeach; ?>
              </span>
              <span class="trend__pad" style="--rest: <?= $busiestDay - $total ?>"></span>
            </span>
            <span class="trend__total"><?= $total ?></span>
          </li>
        <?php endforeach; ?>
      </ol>
      <ul class="legend">
        <?php foreach ($bands as $band): $b = band_ui($band); ?>
          <li><span class="legend__swatch risk-band--<?= e($b['slug']) ?>"></span><?= e($b['label']) ?></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <section class="card" aria-labelledby="reported-title">
    <h2 id="reported-title">Most reported this week</h2>
    <?php if (!$reported): ?>
      <p class="hint">No approved reports in the last seven days. Reports only count here after a moderator approves them.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr><th scope="col">Reported</th><th scope="col">Type</th><th scope="col" class="num">Reports</th></tr>
          </thead>
          <tbody>
            <?php foreach ($reported as $row): ?>
              <tr>
                <td class="rule-name"><?= e($row['reported_value']) ?></td>
                <td><?= $row['report_type'] === 'host' ? 'Website' : 'Phone number' ?></td>
                <td class="num"><?= (int) $row['reports'] ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</div>

<section aria-labelledby="rules-title">
  <div class="section-head">
    <h2 id="rules-title">Every rule</h2>
    <p class="hint">False-positive rate is the share of a rule’s alerts that people marked wrong.</p>
  </div>
  <div class="table-wrap">
    <table class="data-table data-table--stack">
      <thead>
        <tr>
          <th scope="col">Rule</th>
          <th scope="col">Family</th>
          <th scope="col" class="num">Weight</th>
          <th scope="col" class="num">Fired</th>
          <th scope="col" class="num">Marked wrong</th>
          <th scope="col" class="num">False-positive rate</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rules as $rule):
          $rate = $rule['false_positive_rate'];
          $share = $mostFires > 0 ? round($rule['fires'] / $mostFires, 3) : 0;
        ?>
          <tr class="<?= (int) $rule['active'] === 1 ? '' : 'is-inactive' ?>">
            <td>
              <span class="rule-name"><?= e(rule_explanation($rule['rule_code'])['label']) ?></span>
              <code class="rule-code"><?= e($rule['rule_code']) ?></code><span class="rule-code-note"><?= (int) $rule['active'] === 1 ? '' : ' (switched off)' ?></span>
            </td>
            <td data-label="Family"><span class="family"><?= e($rule['family']) ?></span></td>
            <td class="num" data-label="Weight"><?= e($weight($rule['weight'])) ?></td>
            <td class="num" data-label="Fired">
              <span class="fires">
                <span class="fires__track" aria-hidden="true"><span class="fires__fill" style="--v: <?= $share ?>"></span></span>
                <?= (int) $rule['fires'] ?>
              </span>
            </td>
            <td class="num" data-label="Marked wrong"><?= (int) $rule['wrong'] ?></td>
            <td class="num" data-label="False-positive rate">
              <?php if ($rate === null): ?>
                <span class="rate--none">No data</span>
              <?php else: ?>
                <span class="<?= $rate >= FALSE_POSITIVE_WARN ? 'rate--bad' : '' ?>"><?= e((string) $rate) ?>%</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<?php endif; ?>
<?php require APP_ROOT . '/templates/footer.php'; ?>

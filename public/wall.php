<?php
/**
 * The scam wall: recent messages the engine flagged.  (owner: M4, UI)
 *
 * Open to everyone (docs/auth.md: anonymous visitors "browse the scam
 * wall"). It only reads, through M2's scam_wall() and scam_wall_count(),
 * which already limit the wall to suspicious and dangerous verdicts.
 *
 * Filters come from the query string, so a filtered view can be shared as
 * a link. Every value is checked against a fixed list before it gets near
 * the query; anything else is ignored rather than trusted.
 */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_once APP_ROOT . '/includes/ui.php';

const WALL_PER_PAGE = 18;

$bandOptions = ['' => 'All flagged', 'dangerous' => 'Dangerous only', 'suspicious' => 'Suspicious only'];
$dayOptions  = ['' => 'Any time', '1' => 'Last 24 hours', '7' => 'Last 7 days', '30' => 'Last 30 days'];

$band = is_string($_GET['band'] ?? null) && isset($bandOptions[$_GET['band']]) ? $_GET['band'] : '';
$days = is_string($_GET['days'] ?? null) && isset($dayOptions[$_GET['days']]) ? $_GET['days'] : '';
$page = max(1, (int) ($_GET['page'] ?? 1));

$filters = array_filter(['band' => $band, 'days' => $days === '' ? null : (int) $days]);

$loaded = true;
try {
    require_once APP_ROOT . '/includes/queries.php';
    $total = scam_wall_count($filters);
    $pages = max(1, (int) ceil($total / WALL_PER_PAGE));
    $page  = min($page, $pages);
    $rows  = scam_wall($filters, $page, WALL_PER_PAGE);
} catch (Throwable $e) {
    app_log('error', 'Scam wall could not load', ['error' => $e->getMessage()]);
    $loaded = false;
    $rows = [];
    $total = 0;
    $pages = 1;
}

/** Link to another page of the wall, keeping the current filters. */
$pageLink = static function (int $to) use ($band, $days): string {
    return 'wall.php?' . http_build_query(array_filter(['band' => $band, 'days' => $days, 'page' => $to > 1 ? $to : null]));
};

$title = 'Scam wall';
$description = 'Recent messages SafeCedi flagged as suspicious or dangerous, so you can spot the same scam before it reaches you.';
require APP_ROOT . '/templates/header.php';
?>
<header class="page-head">
  <h1>Scam wall</h1>
  <p>Messages people checked that SafeCedi flagged. If one of these lands on your phone, you have already seen how it ends.</p>
</header>

<form class="wall-filters" method="get" action="wall.php">
  <div>
    <label for="band">Band</label>
    <select id="band" name="band">
      <?php foreach ($bandOptions as $value => $label): ?>
        <option value="<?= e($value) ?>"<?= $value === $band ? ' selected' : '' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div>
    <label for="days">When</label>
    <select id="days" name="days">
      <?php foreach ($dayOptions as $value => $label): ?>
        <option value="<?= e($value) ?>"<?= (string) $value === $days ? ' selected' : '' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <button type="submit" class="button-secondary js-apply">Apply</button>
</form>

<?php if (!$loaded): ?>
  <div class="empty-state" role="alert">
    <p><strong>The wall could not be loaded right now.</strong></p>
    <p>The database did not answer. Try again in a minute, or <a href="index.php">check a message</a> in the meantime.</p>
  </div>
<?php elseif (!$rows): ?>
  <div class="empty-state">
    <p><strong>Nothing flagged<?= $band || $days ? ' with these filters' : ' yet' ?>.</strong></p>
    <p><?= $band || $days ? '<a href="wall.php">Show everything flagged</a>, or ' : '' ?><a href="index.php">check a message</a>: anything SafeCedi finds suspicious shows up here.</p>
  </div>
<?php else: ?>
  <p class="wall-count"><?= e(plural($total, 'flagged message')) ?><?= $pages > 1 ? ', page ' . $page . ' of ' . $pages : '' ?></p>

  <div class="wall-grid">
    <?php foreach ($rows as $row): $b = band_ui($row['band']); ?>
      <article class="wall-card">
        <p class="wall-card__meta">
          <span class="risk-band risk-band--<?= e($b['slug']) ?>"><?= e($b['label']) ?></span>
          <span class="wall-card__score">Score <?= (int) round((float) $row['score']) ?></span>
        </p>
        <p class="wall-card__text wall-card__text--clamp"><?= e($row['raw_text']) ?></p>
        <p class="wall-card__foot">
          <time datetime="<?= e(date('c', strtotime($row['submitted_at']))) ?>"><?= e(time_ago($row['submitted_at'])) ?></time>
        </p>
      </article>
    <?php endforeach; ?>
  </div>

  <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="Scam wall pages">
      <?php if ($page > 1): ?>
        <a class="button-secondary" href="<?= e($pageLink($page - 1)) ?>">Newer</a>
      <?php else: ?><span></span><?php endif; ?>
      <span>Page <?= $page ?> of <?= $pages ?></span>
      <?php if ($page < $pages): ?>
        <a class="button-secondary" href="<?= e($pageLink($page + 1)) ?>">Older</a>
      <?php else: ?><span></span><?php endif; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>
<?php require APP_ROOT . '/templates/footer.php'; ?>

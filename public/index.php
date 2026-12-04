<?php
/**
 * Home: paste a message. Open to EVERYONE — no require_login() here on
 * purpose. The person who most needs SafeCedi has just received a scary
 * SMS and will not stop to create an account first.
 */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_once APP_ROOT . '/includes/ui.php';

// The three newest flagged messages, as a taste of the scam wall. If the
// database is down the home page must still work, because the form above
// it is the whole product: so a failure here just hides the strip.
$recent = [];
try {
    require_once APP_ROOT . '/includes/queries.php';
    $recent = scam_wall([], 1, 3);
} catch (Throwable $e) {
    app_log('error', 'Home page could not load recent flagged messages', ['error' => $e->getMessage()]);
}

$title = 'Check a message';
$mainClass = 'container--home';
require APP_ROOT . '/templates/header.php';
?>
<section class="hero" aria-labelledby="hero-title">
  <h1 id="hero-title">Got a message you're not sure about?</h1>
  <p class="lede">Paste it below. SafeCedi shows which parts look like a scam, and why. No account needed.</p>
</section>

<form class="card scanner" method="post" action="check.php">
  <?= csrf_field() ?>
  <div class="scanner__head">
    <label for="message">Message text</label>
    <button type="button" class="link-button js-example" hidden>Paste an example scam</button>
  </div>
  <textarea id="message" name="message" required maxlength="<?= MESSAGE_MAX_LENGTH ?>"
    placeholder="e.g. Dear customer, your MoMo wallet will be blocked in 24 hours. Dial *170# and enter your PIN to verify."></textarea>
  <p class="hint">Up to <?= number_format(MESSAGE_MAX_LENGTH) ?> characters. Don't paste your own PIN or password.</p>
  <button class="primary" type="submit">Check message</button>
</form>

<?php if ($recent): ?>
<section class="recent" aria-labelledby="recent-title">
  <div class="section-head">
    <h2 id="recent-title">Recently flagged</h2>
    <a class="text-link" href="wall.php">See the whole scam wall</a>
  </div>
  <div class="recent__grid">
    <?php foreach ($recent as $row): $band = band_ui($row['band']); ?>
      <article class="wall-card wall-card--<?= e($band['slug']) ?>">
        <p class="wall-card__meta">
          <span class="risk-band risk-band--<?= e($band['slug']) ?>"><?= e($band['label']) ?></span>
          <span class="wall-card__time"><?= e(time_ago($row['submitted_at'])) ?></span>
        </p>
        <p class="wall-card__text wall-card__text--clamp"><?= e($row['raw_text']) ?></p>
      </article>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>
<?php require APP_ROOT . '/templates/footer.php'; ?>

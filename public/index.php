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
  <h1 id="hero-title" class="hero__title js-blur-in">
    <span class="hero__line">Check It First,</span>
    <span class="hero__line">Keep Your Cedis</span>
  </h1>
  <div class="hero__stage">
    <video class="hero__video" src="assets/img/hero-phone.mp4" width="600" height="784"
      muted playsinline preload="auto" aria-hidden="true" tabindex="-1" hidden></video>
    <img class="hero__phone" src="assets/img/hero-phone.webp" width="1000" height="1308" fetchpriority="high"
      alt="A hand holding a phone. On screen, a text from NCA says the SIM will be blocked within 24 hours unless you click http://nca-simverify.top/gh to update your details.">
  </div>
  <p class="lede">Got a text like this? Paste it below. SafeCedi marks the parts that look like a scam and tells you why. No account needed.</p>
</section>

<form class="card scanner" method="post" action="check.php">
  <?= csrf_field() ?>
  <div class="scanner__head">
    <label for="message">Message text</label>
    <button type="button" class="link-button js-example" hidden>Paste an example scam</button>
  </div>
  <textarea id="message" name="message" required maxlength="<?= MESSAGE_MAX_LENGTH ?>"
    placeholder="e.g. Dear customer, your MoMo wallet will be blocked in 24 hours. Dial *170# and enter your PIN to verify."></textarea>
  <p class="hint">Up to <?= number_format(MESSAGE_MAX_LENGTH) ?> characters. Don’t paste your own PIN or password.</p>
  <button class="primary" type="submit">Check message</button>
</form>

<?php if ($recent): ?>
<section class="recent" aria-labelledby="recent-title">
  <div class="section-head">
    <h2 id="recent-title" class="js-blur-in">Recently flagged</h2>
    <a class="text-link" href="wall.php">See the whole scam wall</a>
  </div>
  <div class="wall-grid wall-grid--three">
    <?php foreach ($recent as $row): ?>
      <?php require APP_ROOT . '/templates/wall-card.php'; ?>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>
<?php require APP_ROOT . '/templates/footer.php'; ?>

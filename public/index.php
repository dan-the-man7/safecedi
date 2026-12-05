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
    <video class="hero__video" width="1200" height="1568" muted playsinline preload="none"
      aria-hidden="true" tabindex="-1" hidden>
      <source src="<?= e(asset_url('assets/img/hero-phone.webm')) ?>" type="video/webm; codecs=vp9">
    </video>
    <img class="hero__phone" src="<?= e(asset_url('assets/img/hero-phone.webp')) ?>" width="1200" height="1568" fetchpriority="high"
      alt="A hand holding a phone. On screen, a text from NCA says the SIM will be blocked within 24 hours unless you click http://nca-simverify.top/gh to update your details.">
  </div>
  <p class="lede">Got a text like this? Paste it below. SafeCedi marks the parts that look like a scam and tells you why. No account needed.</p>
</section>

<div class="scanner-zone glow-field">
<form class="card scanner" method="post" action="check.php">
  <?= csrf_field() ?>
  <div class="scanner__head">
    <label for="message">Message text</label>
    <button type="button" class="link-button js-example" hidden>Paste an example scam</button>
  </div>
  <textarea id="message" name="message" required maxlength="<?= MESSAGE_MAX_LENGTH ?>"
    placeholder="e.g. Dear customer, your MoMo wallet will be blocked in 24 hours. Dial *170# and enter your PIN to verify."></textarea>
  <p class="hint">Up to <?= number_format(MESSAGE_MAX_LENGTH) ?> characters. Don’t paste your own PIN or password.</p>
  <button class="shiny" type="submit"><span>Check message</span></button>
</form>
</div>

<section class="statement" aria-label="Why check first">
  <p class="statement__text js-scroll-words">Scammers count on you acting fast. SafeCedi slows the message down, reads every line and points to the tricks hiding in it, so you can decide with a clear head.</p>
</section>

<?php
// "What SafeCedi looks for": each trick comes with a real message from
// database/corpus.csv, shown on the same hand-held phone as the hero.
// The phone stays put while the list scrolls, and its screen changes to
// the example for the trick nearest the middle of the screen.
$tricks = [
    ['Manufactured urgency', 'GH Customs', 'Your package is held at customs awaiting clearance. Pay GHS 85 clearance charge within 48 hours at http://gh-parcel-clear.xyz to avoid it being discarded.'],
    ['Threats to suspend your SIM or wallet', 'MoMo', 'Your MoMo wallet has been blocked for suspicious activity. Restore access here: https://momo-restore-gh.xyz/login'],
    ['Requests for your PIN or verification code', 'MoMo Support', 'Hello, this is MoMo support. Your account will be locked today. Kindly share the 6 digit code we just sent you so we can secure it.'],
    ['Instructions to dial a USSD code', 'Quick Cash', 'Your loan of GHS 2,000 is ready. Dial *713*55*055 XXX XXXX# and enter your PIN to receive it.'],
    ['The mistaken-transfer reversal', '055 XXX XXXX', "Please I mistakenly sent GHS 350 to you. It is my child's school fees. Kindly send it back, God bless you."],
    ['Unsolicited prize claims', 'MTN Promo', 'Ghana MTN urgent last chance, call now on 055 XXX XXXX to claim your prize of GHS 5,000 in the ongoing promotion.'],
    ['Impersonation of networks and authorities', 'MTTD Police', "Ghana Police MTTD: unpaid speeding offence on your vehicle. Settle now by sending GHS 250 to the officer's MoMo 055 XXX XXXX to stop your licence being suspended."],
    ['Fraudulent account-verification demands', 'AT Money', 'AT Money: your account update is pending. Verify your identity at http://atmoney-kyc.click/verify within 2 hours.'],
    ['Deceptive links to counterfeit sites', 'Ghana Post', 'Ghana Post: your parcel could not be delivered due to an incomplete address. Update delivery details at https://ghpost-redelivery.top/track or it will be returned.'],
    ['Advance-fee loan offers', 'QUICK LOAN', 'QUICK LOAN: you are pre-approved for GHS 5,000, no collateral. Pay GHS 120 activation fee to 055 XXX XXXX and the loan will be credited in 10 minutes.'],
];
?>
<section class="tricks" aria-labelledby="tricks-title">
  <div class="tricks__copy">
    <h2 id="tricks-title" class="tricks__kicker">What SafeCedi looks for</h2>
    <ol class="tricks__list js-tricks">
      <?php foreach ($tricks as $i => [$trick, $sender]): ?>
      <li data-shot="<?= $i ?>"<?= $i === 0 ? ' class="is-active"' : '' ?>>
        <span class="tricks__num"><?= sprintf('%02d', $i + 1) ?></span>
        <span class="tricks__name"><?= e($trick) ?></span>
        <span class="tricks__from">Real example: a text from <?= e($sender) ?></span>
      </li>
      <?php endforeach; ?>
    </ol>
    <p class="tricks__foot">Each one adds to the score, and the result shows you which ones it found and where.</p>
  </div>
  <div class="tricks__stage">
    <div class="tricks__phone">
      <?php foreach ($tricks as $i => [$trick, $sender, $text]): ?>
      <img class="tricks__shot<?= $i === 0 ? ' is-active' : '' ?>" data-shot="<?= $i ?>"
        src="assets/img/scenes/scene-<?= sprintf('%02d', $i) ?>.webp" width="1680" height="2520"
        loading="eager" decoding="async"<?= $i === 0 ? '' : ' fetchpriority="low"' ?>
        alt="<?= e('A hand holding a phone. On screen, a text from ' . $sender . ': “' . $text . '”') ?>">
      <?php endforeach; ?>
    </div>
  </div>
</section>

<?php if ($recent): ?>
<section class="recent" aria-labelledby="recent-title">
  <div class="section-head">
    <h2 id="recent-title" class="js-blur-in">Recently flagged</h2>
    <a class="text-link" href="wall.php">See the whole scam wall</a>
  </div>
  <div class="wall-grid wall-grid--three glow-field">
    <?php foreach ($recent as $row): ?>
      <?php require APP_ROOT . '/templates/wall-card.php'; ?>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>
<?php require APP_ROOT . '/templates/footer.php'; ?>

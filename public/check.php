<?php
/**
 * Score a pasted message. Anonymous submission is allowed: there is no
 * require_login() on this page, but CSRF and server-side validation still
 * apply to everyone.
 *
 * Integration point with M3's engine (see docs/integration-contract.md):
 *   engine/evaluate.php defines  evaluate(string $text): array
 *   returning ['score' => int, 'band' => ?string,
 *              'signals' => [['rule' => string, 'weight' => int, 'match' => string], ...]]
 */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

require_post();
csrf_verify();

$text = post_string('message');
$text = str_replace("\0", '', $text);

$error = null;
if ($text === '') {
    $error = 'Paste a message to check.';
} elseif (!mb_check_encoding($text, 'UTF-8')) {
    $error = 'That text could not be read. Try copying it again.';
} elseif (mb_strlen($text) > MESSAGE_MAX_LENGTH) {
    $error = 'That message is too long (maximum ' . number_format(MESSAGE_MAX_LENGTH) . ' characters).';
}

if ($error !== null) {
    flash('error', $error);
    redirect('index.php');
}

$enginePath = APP_ROOT . '/engine/evaluate.php';
if (is_file($enginePath)) {
    require_once $enginePath;
}
$result = function_exists('evaluate') ? evaluate($text) : null;
$viewer = current_user();

// Save the check: submission, verdict and every signal, in one transaction
// (M2's save_check(), includes/queries.php). This is what feeds the scam
// wall, the rule-health dashboard and moderation.
//
// If saving fails, the visitor still gets their verdict: the transaction
// rolls back completely, so nothing half-written is left behind, and the
// failure is logged for us to fix. Losing one row of statistics is better
// than refusing to tell someone whether a message is a scam.
if ($result !== null) {
    require_once APP_ROOT . '/includes/queries.php';
    try {
        save_check(
            $text,
            $result,
            [],                                   // URLs: M3's link extractor plugs in here (Phase 03)
            $viewer !== null ? (int) $viewer['id'] : null,
            null,                                 // sender number: no form field yet
            client_ip_hash()
        );
    } catch (Throwable $e) {
        app_log('error', 'Could not save check', [
            'error' => $e->getMessage(),
            'score' => $result['score'] ?? null,
        ]);
    }
}

require_once APP_ROOT . '/includes/ui.php';

$title = 'Result';
require APP_ROOT . '/templates/header.php';
?>
<?php if ($result === null): ?>
  <h1>Result</h1>
  <div class="card">
    <p><strong>The scoring engine is not connected yet.</strong></p>
    <p class="hint">Your message was received and validated. M3's <code>evaluate()</code> plugs in at <code>engine/evaluate.php</code>.</p>
  </div>
  <h2>Your message</h2>
  <p class="message"><?= e($text) ?></p>
<?php else: ?>
  <?php
    $score   = max(0, min(100, (int) ($result['score'] ?? 0)));
    $band    = band_ui($result['band'] ?? null);
    $signals = order_signals($result['signals'] ?? []);
    $pieces  = evidence_segments($text, $signals);
    $noted   = [];   // signals whose hand-written note has already been placed
  ?>
  <div class="result">

    <section class="card verdict verdict--<?= e($band['slug']) ?>" aria-labelledby="verdict-title">
      <?php require APP_ROOT . '/templates/gauge.php'; ?>
      <h1 id="verdict-title" class="verdict__band"><?= e($band['label']) ?></h1>
      <p class="verdict__advice"><?= e($band['advice']) ?></p>
      <p class="verdict__count">
        <?= $signals ? e(plural(count($signals), 'warning sign')) . ' found' : 'No warning signs matched' ?>
      </p>
    </section>

    <section class="card evidence" aria-labelledby="evidence-title">
      <h2 id="evidence-title">Your message, marked up</h2>

      <?php /* Each highlighted piece is printed through e(): the marks are
               built around escaped text, never from it. */ ?>
      <p class="message message--evidence"><?php foreach ($pieces as $piece):
          if ($piece['sig'] === null) { echo e($piece['text']); continue; }
          $i   = $piece['sig'];
          $sig = $signals[$i];
          $why = rule_explanation((string) ($sig['rule'] ?? $sig['code'] ?? ''));
        ?><mark class="ev ev--<?= e(signal_tone((int) ($sig['weight'] ?? 0))) ?>" data-sig="<?= $i ?>" data-weight="<?= (int) ($sig['weight'] ?? 0) ?>"><?php
          if (!isset($noted[$i])): $noted[$i] = true;
            ?><span class="ev-note" aria-hidden="true"><svg class="ev-note__svg" width="<?= 10 + 8 * mb_strlen($why['note']) ?>" height="26"><text x="2" y="19"><?= e($why['note']) ?></text></svg></span><?php
          endif; ?><?= e($piece['text']) ?></mark><?php
        endforeach; ?></p>

      <h2 class="evidence__why-title">Why</h2>
      <?php if ($signals): ?>
        <ol class="why-list">
          <?php foreach ($signals as $i => $sig):
            $code = (string) ($sig['rule'] ?? $sig['code'] ?? '');
            $why  = rule_explanation($code);
            $tone = signal_tone((int) ($sig['weight'] ?? 0));
          ?>
            <li class="why why--<?= e($tone) ?>" data-sig="<?= $i ?>" style="--i: <?= $i ?>" tabindex="0">
              <div class="why__head">
                <h3 class="why__label"><?= e($why['label']) ?></h3>
                <span class="why__weight">+<?= e((string) (int) ($sig['weight'] ?? 0)) ?></span>
              </div>
              <p class="why__text"><?= e($why['why']) ?></p>
              <?php if (($sig['match'] ?? '') !== ''): ?>
                <p class="why__quote">“<?= e($sig['match']) ?>”</p>
              <?php endif; ?>
              <p class="why__code"><code><?= e($code) ?></code></p>
            </li>
          <?php endforeach; ?>
        </ol>
      <?php else: ?>
        <p class="hint">No rule matched anything in this message.</p>
      <?php endif; ?>
    </section>

  </div>
<?php endif; ?>

<div class="result__after">
  <a class="button-secondary" href="index.php">Check another message</a>
  <p class="hint">Checked as <?= $viewer ? e($viewer['display_name']) : 'an anonymous visitor' ?>.</p>
</div>
<?php require APP_ROOT . '/templates/footer.php'; ?>

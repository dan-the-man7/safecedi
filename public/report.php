<?php
/**
 * Report a number or a host.  (owner: M2, data layer. Handed over by M1.)
 *
 * Reporters only, because docs/auth.md gives filing reports to the reporter
 * role. Anonymous visitors can still check a message and browse the wall.
 *
 * Nothing filed here counts towards anyone's score straight away. It lands
 * as pending and waits for a moderator, which is what stops one person
 * putting a stranger's number on a public list out of spite.
 */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_once APP_ROOT . '/includes/ui.php';
require_once APP_ROOT . '/includes/queries.php';

$viewer = require_login();

$types = ['number' => 'A phone number', 'host' => 'A website address'];

// What the form shows after a failed submit, so nobody retypes everything.
$type  = '';
$value = '';
$note  = '';

$errors = [];
$saved  = isset($_GET['sent']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $type  = is_string($_POST['report_type'] ?? null) ? $_POST['report_type'] : '';
    $value = is_string($_POST['reported_value'] ?? null) ? trim($_POST['reported_value']) : '';
    $note  = is_string($_POST['note'] ?? null) ? trim($_POST['note']) : '';

    /*
      Server side validation repeating every rule the form shows. The
      browser checks are a convenience; this is the gate. Someone posting
      straight at this file never sees the form at all.
    */
    if (!isset($types[$type])) {
        $errors['report_type'] = 'Choose whether you are reporting a number or a website.';
    }

    if ($value === '') {
        $errors['reported_value'] = 'Tell us what you are reporting.';
    } elseif (mb_strlen($value) > 255) {
        // The column is VARCHAR(255). Refusing is honest; silently cutting
        // it would store a different value from the one they reported.
        $errors['reported_value'] = 'That is too long. Keep it under 255 characters.';
    } elseif ($type === 'number' && !preg_match('/^\+?[0-9][0-9 ()-]{5,}$/', $value)) {
        $errors['reported_value'] = 'That does not look like a phone number.';
    } elseif ($type === 'number') {
        $value = normalise_reported_number($value);
    } elseif ($type === 'host') {
        $value = normalise_reported_host($value);
        if ($value === '') {
            $errors['reported_value'] = 'That does not look like a website address.';
        }
    }

    if (mb_strlen($note) > 255) {
        $errors['note'] = 'Keep the note under 255 characters.';
    }

    if (!$errors) {
        try {
            add_report($type, $value, $note === '' ? null : $note, (int) $viewer['id']);

            /*
              Redirect after a successful post, so a refresh does not file
              the same report twice. The queue is noisy enough without
              accidental duplicates.
            */
            header('Location: report.php?sent=1');
            exit;
        } catch (Throwable $e) {
            app_log('error', 'Could not save report', ['error' => $e->getMessage()]);
            $errors['form'] = 'We could not save that just now. Try again in a minute.';
        }
    }
}

/**
 * One spelling per phone number, so "024 412 3456", "0244123456" and
 * "+233 24 412 3456" are counted as the same number by the queue's
 * "approved before" count and by M3's crowd signal. Ghana numbers become
 * 0XXXXXXXXX; anything else keeps its digits and a leading +.
 */
function normalise_reported_number(string $input): string
{
    $plus   = str_starts_with(ltrim($input), '+');
    $digits = preg_replace('/\D+/', '', $input) ?? '';

    if (str_starts_with($digits, '233') && strlen($digits) === 12) {
        return '0' . substr($digits, 3);
    }
    return ($plus ? '+' : '') . $digits;
}


/**
 * Turns whatever someone pasted into a bare hostname.
 *
 * People paste a whole link far more often than they type a hostname, so
 * accepting a URL and keeping the host is the kinder thing to do. Returns
 * an empty string when there is no usable host in it.
 */
function normalise_reported_host(string $input): string
{
    $input = strtolower(trim($input));

    // parse_url only finds a host when there is a scheme in front of it.
    if (!preg_match('~^[a-z][a-z0-9+.-]*://~', $input)) {
        $input = 'http://' . $input;
    }

    $host = parse_url($input, PHP_URL_HOST);

    if (!is_string($host) || $host === '') {
        return '';
    }

    // A bare IP is allowed, because scam links really do use them. That is
    // the whole reason the engine has a LINK_IP_HOST rule, so refusing to
    // let anyone report one would be odd.
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return $host;
    }

    // Otherwise a hostname has at least one dot and no spaces. Anything
    // else is a typo or a paste that went wrong.
    return preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host) === 1 ? $host : '';
}

$title = 'Report a number or website';
$description = 'Report a number or website that sent you a scam, so other people get warned about it.';
require APP_ROOT . '/templates/header.php';
?>
<header class="page-head">
  <h1>Report a scam</h1>
  <p>Send us the number or the link. A moderator reads every report before it counts towards anything, so nothing you file goes public on its own.</p>
</header>

<?php if ($saved): ?>
  <div class="flash flash-success" role="status">
    <p><strong>Thanks, that is with the moderators.</strong></p>
    <p>It will not appear anywhere until one of them approves it. You can <a href="report.php">report something else</a> or <a href="wall.php">look at the wall</a>.</p>
  </div>
<?php else: ?>

  <?php if (isset($errors['form'])): ?>
    <div class="flash flash-error" role="alert"><?= e($errors['form']) ?></div>
  <?php endif; ?>

  <form method="post" action="report.php" class="card report-form" novalidate>
    <?= csrf_field() ?>

    <div>
      <label for="report_type">What are you reporting?</label>
      <select id="report_type" name="report_type" required>
        <option value="">Choose one</option>
        <?php foreach ($types as $key => $label): ?>
          <option value="<?= e($key) ?>"<?= $key === $type ? ' selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
      <?php if (isset($errors['report_type'])): ?>
        <p class="field-error"><?= e($errors['report_type']) ?></p>
      <?php endif; ?>
    </div>

    <div>
      <label for="reported_value">The number or address</label>
      <input id="reported_value" name="reported_value" type="text" maxlength="255" required
             value="<?= e($value) ?>" placeholder="0244123456 or momo-verify.example">
      <?php if (isset($errors['reported_value'])): ?>
        <p class="field-error"><?= e($errors['reported_value']) ?></p>
      <?php endif; ?>
    </div>

    <div>
      <label for="note">What happened? <span>(optional)</span></label>
      <input id="note" name="note" type="text" maxlength="255"
             value="<?= e($note) ?>" placeholder="Asked me to send my PIN to reverse a transfer">
      <?php if (isset($errors['note'])): ?>
        <p class="field-error"><?= e($errors['note']) ?></p>
      <?php endif; ?>
    </div>

    <button type="submit" class="primary">Send report</button>
  </form>

  <p class="hint">Do not include anyone's full name, ID number or bank details. We only need the number or the link.</p>

<?php endif; ?>
<?php require APP_ROOT . '/templates/footer.php'; ?>

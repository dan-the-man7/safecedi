<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_once APP_ROOT . '/includes/ui.php';
require_once APP_ROOT . '/includes/queries.php';

$user = require_login();   // any signed-in role

// The person's own reports and answers. If the database is down the page
// still shows their details, just without the lists.
$reports  = [];
$answered = ['right' => 0, 'wrong' => 0];
$loaded   = true;
try {
    $reports  = reports_by_user((int) $user['id']);
    $answered = feedback_counts_by_user((int) $user['id']);
} catch (Throwable $e) {
    app_log('error', 'Account page could not load reports', ['error' => $e->getMessage()]);
    $loaded = false;
}

$statusLabel = ['pending' => 'Waiting for a moderator', 'approved' => 'Approved', 'rejected' => 'Rejected'];

$title = 'Your account';
require APP_ROOT . '/templates/header.php';
?>
<h1>Your account</h1>
<div class="card">
  <p><strong>Name:</strong> <?= e($user['display_name']) ?></p>
  <p><strong>Email:</strong> <?= e($user['email']) ?></p>
  <p><strong>Role:</strong> <?= e(ucfirst($user['role'])) ?></p>
  <p><strong>Member since:</strong> <?= e(date('j M Y', strtotime($user['created_at']))) ?></p>
</div>

<section class="account-section" aria-labelledby="your-reports">
  <div class="section-head">
    <h2 id="your-reports">Your reports</h2>
    <a class="text-link" href="report.php">Report a number or website</a>
  </div>

  <?php if (!$loaded): ?>
    <p class="hint" role="alert">Your reports could not be loaded right now. Try again in a minute.</p>
  <?php elseif (!$reports): ?>
    <div class="empty-state">
      <p><strong>You have not reported anything yet.</strong></p>
      <p>If a number or website sent you a scam, <a href="report.php">report it</a> so others get warned once a moderator approves it.</p>
    </div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr><th scope="col">Reported</th><th scope="col">Type</th><th scope="col">Status</th><th scope="col">When</th></tr>
        </thead>
        <tbody>
          <?php foreach ($reports as $r): ?>
            <tr>
              <td><?= e($r['reported_value']) ?></td>
              <td><?= $r['report_type'] === 'number' ? 'Phone number' : 'Website' ?></td>
              <td><?= e($statusLabel[$r['status']] ?? ucfirst((string) $r['status'])) ?></td>
              <td><?= e(time_ago($r['created_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<?php if ($loaded): ?>
<section class="account-section" aria-labelledby="your-feedback">
  <h2 id="your-feedback">Your answers on results</h2>
  <?php if ($answered['right'] + $answered['wrong'] === 0): ?>
    <p class="hint">After you check a message, the result page asks whether it was right. Your answers are counted here.</p>
  <?php else: ?>
    <p><?= e(plural($answered['right'], 'result')) ?> confirmed right, <?= e(plural($answered['wrong'], 'result')) ?> marked wrong. Wrong answers show up against each rule on the <a href="rule-health.php">rule-health</a> page.</p>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php require APP_ROOT . '/templates/footer.php'; ?>

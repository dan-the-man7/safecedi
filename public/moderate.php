<?php
/**
 * The moderation queue.  (owner: M2, data layer. Handed over by M1.)
 *
 * Moderators only. This is the page that decides whether a report counts,
 * so the role check is on the page itself, not on the link that led here.
 *
 * Reads through M2's pending_reports(), rules through review_report().
 * Kept at moderate.php so the nav, docs/auth.md and the smoke tests (TC14)
 * still point at the right page.
 */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_once APP_ROOT . '/includes/ui.php';
require_once APP_ROOT . '/includes/queries.php';

$viewer = require_role(ROLE_MODERATOR);

$decisions = ['approved' => 'Approved', 'rejected' => 'Rejected'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $reportId = (int) ($_POST['report_id'] ?? 0);
    $decision = is_string($_POST['decision'] ?? null) ? $_POST['decision'] : '';

    // Checked against a fixed list, never trusted. The column is an ENUM,
    // so anything else would be rejected by MySQL anyway, but the page
    // should not be sending it in the first place.
    if ($reportId > 0 && isset($decisions[$decision])) {
        try {
            // false when someone else ruled on it first (two moderators,
            // or a stale tab): the first decision stands.
            if (review_report($reportId, (int) $viewer['id'], $decision)) {
                flash('success', 'Report ' . strtolower($decisions[$decision]) . '.');
            } else {
                flash('info', 'That report had already been ruled on, so nothing changed.');
            }
        } catch (Throwable $e) {
            app_log('error', 'Could not review report', [
                'error'  => $e->getMessage(),
                'report' => $reportId,
            ]);
            flash('error', 'That did not save. Try again.');
        }
    } else {
        flash('error', 'That decision was not understood, so nothing changed.');
    }

    // Post/Redirect/Get, so a refresh does not re-rule on a report. The
    // message rides in the session (flash), not the URL, so a crafted link
    // cannot put words on a moderator's screen.
    redirect('moderate.php');
}

$loaded = true;
try {
    $waiting = pending_report_count();
    $reports = pending_reports();
} catch (Throwable $e) {
    app_log('error', 'Moderation queue could not load', ['error' => $e->getMessage()]);
    $loaded  = false;
    $waiting = 0;
    $reports = [];
}

$title = 'Moderation queue';
$description = 'Reports waiting for a moderator to approve or reject before they count towards anything.';
require APP_ROOT . '/templates/header.php';
?>
<header class="page-head">
  <h1>Moderation queue</h1>
  <p>Nothing here counts towards a score yet. Approving a report is what lets it reach the most reported list, so read the note before you rule on it.</p>
</header>

<?php if (!$loaded): ?>
  <div class="empty-state" role="alert">
    <p><strong>The queue could not be loaded right now.</strong></p>
    <p>The database did not answer. Try again in a minute.</p>
  </div>
<?php elseif (!$reports): ?>
  <div class="empty-state">
    <p><strong>Nothing waiting.</strong></p>
    <p>Every report has been ruled on. <a href="wall.php">Back to the wall</a>.</p>
  </div>
<?php else: ?>
  <p class="wall-count"><?= e(plural($waiting, 'report')) ?> waiting, oldest first</p>

  <div class="queue-list">
    <?php foreach ($reports as $report): ?>
      <?php
        $votes  = (int) $report['votes'];
        $agreed = (int) $report['agree_votes'];
        $seen   = (int) $report['approved_before'];
      ?>
      <article class="card queue-item">
        <h2><?= e($report['reported_value']) ?></h2>

        <p class="queue-meta">
          <?= $report['report_type'] === 'number' ? 'Phone number' : 'Website' ?>,
          reported <?= e(time_ago($report['created_at'])) ?>
          by <?= e($report['display_name'] ?? 'someone with no account') ?>
        </p>

        <?php if ($report['note'] !== null && $report['note'] !== ''): ?>
          <blockquote class="queue-note"><?= e($report['note']) ?></blockquote>
        <?php else: ?>
          <p class="queue-note"><em>No note given.</em></p>
        <?php endif; ?>

        <p class="queue-meta">
          <?php if ($votes === 0): ?>
            Nobody has voted on this yet.
          <?php else: ?>
            <?= e(plural($votes, 'vote')) ?>, <?= $agreed ?> agreeing.
          <?php endif; ?>
          <?php if ($seen > 0): ?>
            Already approved <?= e(plural($seen, 'time')) ?> before.
          <?php else: ?>
            First approved report for this one.
          <?php endif; ?>
        </p>

        <form method="post" action="moderate.php" class="queue-actions">
          <?= csrf_field() ?>
          <input type="hidden" name="report_id" value="<?= (int) $report['id'] ?>">
          <button type="submit" name="decision" value="approved" class="primary">Approve</button>
          <button type="submit" name="decision" value="rejected" class="button-secondary">Reject</button>
        </form>
      </article>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php require APP_ROOT . '/templates/footer.php'; ?>

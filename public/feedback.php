<?php
/**
 * "Was this right?" on the result page.  (Feeds the rule-health dashboard.)
 *
 * Anyone who checked a message can answer, signed in or not, but only about
 * a verdict THIS session was shown, and only once. check.php puts each
 * verdict id it shows into $_SESSION['feedback_open']; this page takes it
 * out again. Without that, anyone could post made-up verdict ids and push
 * any rule's false-positive rate up or down.
 *
 * Works as a plain form (redirect with a flash message) and from main.js
 * (JSON, so the result page can thank the person without reloading).
 */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_once APP_ROOT . '/includes/queries.php';

require_post();
csrf_verify();

$wantsJson = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';

$reply = static function (int $status, string $type, string $message) use ($wantsJson): never {
    if ($wantsJson) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $status === 200, 'message' => $message]);
        exit;
    }
    flash($type, $message);
    redirect('index.php');
};

$verdictId = (int) post_string('verdict_id');
$answer    = post_string('was_wrong');
$comment   = post_string('comment');

$open = $_SESSION['feedback_open'] ?? [];
if ($verdictId <= 0 || !isset($open[$verdictId])) {
    $reply(409, 'info', 'Thanks, but that result has already been answered or has expired.');
}
if ($answer !== '0' && $answer !== '1') {
    $reply(422, 'error', 'That answer was not understood, so nothing was saved.');
}
if (mb_strlen($comment) > 255) {
    $reply(422, 'error', 'Keep the comment under 255 characters.');
}

$viewer = current_user();
try {
    add_feedback($verdictId, $answer === '1', $comment === '' ? null : $comment,
        $viewer !== null ? (int) $viewer['id'] : null);
} catch (Throwable $e) {
    app_log('error', 'Could not save feedback', ['error' => $e->getMessage(), 'verdict' => $verdictId]);
    $reply(500, 'error', 'That did not save. Try again in a minute.');
}

unset($_SESSION['feedback_open'][$verdictId]);

$reply(200, 'success', $answer === '1'
    ? 'Thanks. We have marked that result as wrong, and it counts against the rules that fired on the rule-health page.'
    : 'Thanks for confirming the result.');

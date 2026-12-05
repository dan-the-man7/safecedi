<?php
$viewer = current_user();

// Which nav link is the current page, so it can be marked for screen
// readers (aria-current) and shown in the brand blue.
$currentPage = basename($_SERVER['SCRIPT_NAME'] ?? '');
$navLink = static function (string $href, string $label) use ($currentPage): string {
    $current = $currentPage === $href ? ' aria-current="page"' : '';
    return '<a href="' . e($href) . '"' . $current . '>' . e($label) . '</a>';
};
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="<?= e($description ?? 'SafeCedi shows which parts of a MoMo SMS or WhatsApp message look like a scam, and why.') ?>">
    <meta name="color-scheme" content="dark">
    <title><?= e($title ?? 'SafeCedi') ?> · SafeCedi</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Caveat:wght@600&family=Outfit:wght@200..800&family=Poppins:wght@400;600&display=swap">
    <link rel="preload" href="assets/fonts/monda-regular.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/app.css')) ?>">
</head>
<body>

<a class="skip-link" href="#main">Skip to content</a>

<header class="site-header">
    <div class="site-header__inner">
        <a class="brand" href="index.php" aria-label="SafeCedi home">
            <span class="brand-name">SafeCedi</span>
        </a>

        <nav class="site-nav" aria-label="Main">
            <?= $navLink('index.php', 'Check a message') ?>
            <?= $navLink('wall.php', 'Scam wall') ?>
            <?= $navLink('rule-health.php', 'Rule health') ?>

            <?php if ($viewer === null): ?>
                <?= $navLink('login.php', 'Sign in') ?>
                <a href="register.php" class="nav-cta">Create account<svg viewBox="0 0 8 14" width="8" height="14" aria-hidden="true" focusable="false"><path d="M1 1l6 6-6 6"/></svg></a>
            <?php else: ?>
                <?= $navLink('report.php', 'Report a scam') ?>

                <?php if ($viewer['role'] === ROLE_MODERATOR): ?>
                    <?= $navLink('moderate.php', 'Moderate') ?>
                <?php endif; ?>

                <?= $navLink('account.php', $viewer['display_name']) ?>

                <form class="inline" method="post" action="logout.php">
                    <?= csrf_field() ?>
                    <button type="submit" class="link-button">Sign out</button>
                </form>
            <?php endif; ?>
        </nav>
    </div>
</header>

<main class="container<?= isset($mainClass) ? ' ' . e($mainClass) : '' ?>" id="main">

<?php foreach (take_flashes() as $f): ?>
    <div class="flash flash-<?= e($f['type']) ?>" role="status">
        <?= e($f['message']) ?>
    </div>
<?php endforeach; ?>

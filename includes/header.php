<?php
declare(strict_types=1);

$pageTitle = $pageTitle ?? APP_NAME . ' · ' . APP_SUBTITLE;
$pageDescription = $pageDescription ?? 'ScholarLocal — Web-based research repository with full-document TF-IDF and Cosine Similarity search for PUP Institute of Technology students and faculty.';
$activeNav = $activeNav ?? '';
$extraHead = $extraHead ?? '';
$user = current_user();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="description" content="<?= e($pageDescription) ?>">
    <meta name="theme-color" content="#800000">
    <title><?= e($pageTitle) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/images/favicon.svg')) ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Source+Sans+3:wght@400;500;600;700&family=Source+Serif+4:opsz,wght@8..60,600;8..60,700&display=swap" rel="stylesheet">
    <?= $extraHead ?>
    <link rel="stylesheet" href="<?= e(url('assets/css/style.css?v=' . APP_VERSION)) ?>">
</head>
<body class="has-mobile-bottom-nav">
<a class="skip-link" href="#main-content">Skip to main content</a>
<div class="app-shell">
    <header class="site-header">
        <div class="topline"></div>
        <div class="nav-shell">
            <a class="brand" href="<?= e(url('index.php')) ?>" aria-label="ScholarLocal home">
                <img class="seal" src="<?= e(url('assets/images/scholarlocal-logo.png')) ?>" alt="ScholarLocal research repository logo" width="48" height="48">
                <span class="brand-copy">
                    <strong>ScholarLocal</strong>
                    <small>PUP Institute of Technology</small>
                </span>
            </a>
            <nav class="desktop-nav" aria-label="Primary navigation">
                <a class="nav-link <?= $activeNav === 'home' ? 'active' : '' ?>" <?= $activeNav === 'home' ? 'aria-current="page"' : '' ?> href="<?= e(url('index.php')) ?>">Home</a>
                <a class="nav-link <?= $activeNav === 'browse' ? 'active' : '' ?>" <?= $activeNav === 'browse' ? 'aria-current="page"' : '' ?> href="<?= e(url('browse.php')) ?>">Browse All Studies</a>
                <a class="nav-link <?= $activeNav === 'about' ? 'active' : '' ?>" <?= $activeNav === 'about' ? 'aria-current="page"' : '' ?> href="<?= e(url('about.php')) ?>">About</a>
                <?php if ($user && is_admin($user)): ?>
                    <a class="nav-link <?= $activeNav === 'admin' ? 'active' : '' ?>" <?= $activeNav === 'admin' ? 'aria-current="page"' : '' ?> href="<?= e(url('admin/index.php')) ?>">Admin Panel</a>
                <?php endif; ?>
                <?php if ($user): ?>
                    <a class="login-nav <?= $activeNav === 'account' ? 'active' : '' ?>" <?= $activeNav === 'account' ? 'aria-current="page"' : '' ?> href="<?= e(url('account.php')) ?>" title="Account Settings &amp; Download Requests">
                        <svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
                        <?= e(explode(' ', trim($user['full_name']))[0] ?: 'Account') ?>
                    </a>
                <?php else: ?>
                    <a class="login-nav" href="<?= e(url('login.php')) ?>">
                        <svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
                        Login
                    </a>
                <?php endif; ?>
            </nav>
        </div>
    </header>
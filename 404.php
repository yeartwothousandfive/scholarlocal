<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

http_response_code(404);
$pageTitle = 'Document Not Found · ' . APP_NAME;
$activeNav = '';
require __DIR__ . '/includes/header.php';
?>
<main class="page-main" id="main-content">
    <section class="content-wrap error-state">
        <p class="eyebrow maroon">ERROR 404</p>
        <h1>Study or page not found</h1>
        <p>The research document you requested does not exist, has been removed, or is still awaiting administrator approval.</p>
        <div class="error-actions">
            <a class="btn-primary" href="<?= e(url('browse.php')) ?>">Browse all studies</a>
            <a class="outline-button" href="<?= e(url('index.php')) ?>">Return home</a>
        </div>
    </section>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>
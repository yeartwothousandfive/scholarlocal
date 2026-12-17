<?php
$extraScripts = $extraScripts ?? '';
$activeNav = $activeNav ?? '';
$footerUser = current_user();
?>
    <footer>
        <div class="content-wrap footer-inner">
            <div>
                <strong>ScholarLocal</strong>
                <span>PUP Institute of Technology Research Repository</span>
            </div>
            <p>&copy; <?= date('Y') ?> Polytechnic University of the Philippines &middot; The Country's 1st PolytechnicU</p>
        </div>
    </footer>
</div>

<!-- Native-app mobile bottom tab navigation -->
<nav class="mobile-bottom-nav" aria-label="Mobile navigation">
    <a class="<?= $activeNav === 'home' ? 'active' : '' ?>"<?= $activeNav === 'home' ? ' aria-current="page"' : '' ?> href="<?= e(url('index.php')) ?>">
        <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20h14V9.5"/></svg>
        <span>Home</span>
    </a>
    <a class="<?= $activeNav === 'browse' ? 'active' : '' ?>"<?= $activeNav === 'browse' ? ' aria-current="page"' : '' ?> href="<?= e(url('browse.php')) ?>">
        <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
        <span>Browse</span>
    </a>
    <?php if ($footerUser && is_admin($footerUser)): ?>
        <a class="<?= $activeNav === 'admin' ? 'active' : '' ?>"<?= $activeNav === 'admin' ? ' aria-current="page"' : '' ?> href="<?= e(url('admin/index.php')) ?>">
            <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
            <span>Admin</span>
        </a>
    <?php else: ?>
        <a class="<?= $activeNav === 'about' ? 'active' : '' ?>"<?= $activeNav === 'about' ? ' aria-current="page"' : '' ?> href="<?= e(url('about.php')) ?>">
            <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 16v-4M12 8h.01"/></svg>
            <span>About</span>
        </a>
    <?php endif; ?>
    <?php if ($footerUser): ?>
        <a class="<?= $activeNav === 'account' ? 'active' : '' ?>"<?= $activeNav === 'account' ? ' aria-current="page"' : '' ?> href="<?= e(url('account.php')) ?>">
            <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
            <span>Account</span>
        </a>
    <?php else: ?>
        <a href="<?= e(url('login.php')) ?>">
            <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
            <span>Login</span>
        </a>
    <?php endif; ?>
</nav>

<?= $extraScripts ?>
<script src="<?= e(url('assets/js/app.js?v=' . APP_VERSION)) ?>" defer></script>
</body>
</html>
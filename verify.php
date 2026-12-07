<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/verification.php';

scholarlocal_send_no_cache_headers();

$pdo = get_db();

$pendingId = (int) ($_SESSION['pending_verify_user'] ?? 0);
if ($pendingId === 0) {
    header('Location: ' . url('login.php'));
    exit;
}

function load_account(PDO $pdo, int $id): array|false
{
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    return $stmt->fetch();
}

function finish_verified_login(array $account): void
{
    $next = safe_redirect_path((string) ($_SESSION['verify_next'] ?? ''), 'index.php');
    session_regenerate_id(true);
    unset($_SESSION['pending_verify_user'], $_SESSION['verify_flash'], $_SESSION['verify_next']);
    $_SESSION['user_id'] = (int) $account['id'];
    $_SESSION['user_role'] = $account['role'];
    log_audit((int) $account['id'], 'USER_EMAIL_VERIFIED', 'user', (int) $account['id'], 'Verified email address');
    header('Location: ' . url($next));
    exit;
}

$account = load_account($pdo, $pendingId);
if (!$account) {
    unset($_SESSION['pending_verify_user'], $_SESSION['verify_flash'], $_SESSION['verify_next']);
    header('Location: ' . url('login.php'));
    exit;
}
if ((string) ($account['account_status'] ?? '') === 'suspended') {
    unset($_SESSION['pending_verify_user'], $_SESSION['verify_flash'], $_SESSION['verify_next']);
    header('Location: ' . url('login.php?notice=suspended'));
    exit;
}
if ((int) ($account['email_verified'] ?? 0) === 1 && $account['account_status'] === 'active') {
    finish_verified_login($account);
}

// Mask part of the email, e.g. so***@iskolarngbayan.pup.edu.ph
$emailParts = explode('@', (string) $account['email'], 2);
$local = $emailParts[0] ?? '';
$domain = $emailParts[1] ?? '';
$visiblePrefix = strlen($local) >= 2 ? substr($local, 0, 2) : substr($local, 0, 1);
$maskedEmail = $visiblePrefix . str_repeat('*', max(3, strlen($local) - strlen($visiblePrefix))) . '@' . $domain;

$message = '';
$messageType = 'error';
$hasError = false;

$flash = $_SESSION['verify_flash'] ?? null;
unset($_SESSION['verify_flash']);
if ($flash === 'sent') {
    $message = 'We sent a 6-digit code to ' . $maskedEmail . '.';
    $messageType = 'success';
} elseif ($flash === 'failed') {
    $message = 'We could not send the email. Press “Resend code” to try again.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_rate_limit('auth_verify', 20, 300, null, false);
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = 'Session expired. Please refresh and try again.';
        $hasError = true;
    } elseif (($_POST['action'] ?? '') === 'resend') {
        $wait = VERIFY_RESEND_COOLDOWN - (time() - (int) ($account['verify_sent_at'] ?? 0));
        if ($wait > 0) {
            $message = "Please wait {$wait} seconds before requesting a new code.";
        } elseif (!is_mailer_configured()) {
            $message = 'Email delivery is not configured on the server yet. Please contact the repository administrator.';
        } elseif (send_verification_code($pdo, $account)) {
            $message = 'A new code was sent to ' . $maskedEmail . '.';
            $messageType = 'success';
        } else {
            $message = 'We could not send the email. Please try again in a moment.';
        }
    } else {
        $code = preg_replace('/\D/', '', (string) ($_POST['code'] ?? '')) ?? '';

        if (strlen($code) !== 6) {<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/verification.php';

$pdo = get_db();

$pendingId = (int) ($_SESSION['pending_verify_user'] ?? 0);
if ($pendingId === 0) {
    header('Location: ' . url('login.php'));
    exit;
}

function load_account(PDO $pdo, int $id): array|false
{
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    return $stmt->fetch();
}

function finish_verified_login(array $account): void
{
    $next = safe_redirect_path((string) ($_SESSION['verify_next'] ?? ''), 'index.php');
    session_regenerate_id(true);
    unset($_SESSION['pending_verify_user'], $_SESSION['verify_flash'], $_SESSION['verify_next']);
    $_SESSION['user_id'] = (int) $account['id'];
    $_SESSION['user_role'] = $account['role'];
    log_audit((int) $account['id'], 'USER_EMAIL_VERIFIED', 'user', (int) $account['id'], 'Verified email address');
    header('Location: ' . url($next));
    exit;
}

$account = load_account($pdo, $pendingId);
if (!$account) {
    unset($_SESSION['pending_verify_user'], $_SESSION['verify_next']);
    header('Location: ' . url('login.php'));
    exit;
}
if ((int) ($account['email_verified'] ?? 0) === 1 && $account['account_status'] === 'active') {
    finish_verified_login($account);
}

// Mask part of the email, e.g. so***@iskolarngbayan.pup.edu.ph
$emailParts = explode('@', (string) $account['email'], 2);
$local = $emailParts[0] ?? '';
$domain = $emailParts[1] ?? '';
$visiblePrefix = strlen($local) >= 2 ? substr($local, 0, 2) : substr($local, 0, 1);
$maskedEmail = $visiblePrefix . str_repeat('*', max(3, strlen($local) - strlen($visiblePrefix))) . '@' . $domain;

$message = '';
$messageType = 'error';
$hasError = false;

$flash = $_SESSION['verify_flash'] ?? null;
unset($_SESSION['verify_flash']);
if ($flash === 'sent') {
    $message = 'We sent a 6-digit code to ' . $maskedEmail . '.';
    $messageType = 'success';
} elseif ($flash === 'failed') {
    $message = 'We could not send the email. Press “Resend code” to try again.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_rate_limit('auth_verify', 20, 300, null, false);
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = 'Session expired. Please refresh and try again.';
        $hasError = true;
    } elseif (($_POST['action'] ?? '') === 'resend') {
        $wait = VERIFY_RESEND_COOLDOWN - (time() - (int) ($account['verify_sent_at'] ?? 0));
        if ($wait > 0) {
            $message = "Please wait {$wait} seconds before requesting a new code.";
        } elseif (!is_mailer_configured()) {
            $message = 'Email delivery is not configured on the server yet. Please contact the repository administrator.';
        } elseif (send_verification_code($pdo, $account)) {
            $message = 'A new code was sent to ' . $maskedEmail . '.';
            $messageType = 'success';
        } else {
            $message = 'We could not send the email. Please try again in a moment.';
        }
    } else {
        $code = preg_replace('/\D/', '', (string) ($_POST['code'] ?? '')) ?? '';

        if (strlen($code) !== 6) {
            $message = 'Enter the 6-digit code from your email.';
            $hasError = true;
        } else {
            $result = check_verification_code($pdo, $pendingId, $code);
            if ($result === 'ok') {
                finish_verified_login($account);
            }
            $hasError = true;
            $message = match ($result) {
                'locked'  => 'Too many incorrect attempts. Press “Resend code” to get a new one.',
                'expired' => 'This code has expired. Press “Resend code” to get a new one.',
                default   => 'Incorrect code. Please check your email and try again.',
            };
        }
    }
    $account = load_account($pdo, $pendingId) ?: $account;
}

$expiresIn = max(0, (int) ($account['verify_expires_at'] ?? 0) - time());
$resendIn = max(0, VERIFY_RESEND_COOLDOWN - (time() - (int) ($account['verify_sent_at'] ?? 0)));
$triesLeft = max(0, VERIFY_MAX_ATTEMPTS - (int) ($account['verify_attempts'] ?? 0));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Verify your PUP institutional email address to activate your ScholarLocal account.">
    <meta name="theme-color" content="#800000">
    <title>Verify email · <?= e(APP_NAME) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/images/favicon.svg')) ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Source+Sans+3:wght@400;500;600;700&family=Source+Serif+4:opsz,wght@8..60,600;8..60,700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>">
</head>
<body>
<a class="skip-link" href="#main-content">Skip to main content</a>
<main class="auth-main" id="main-content">
    <div class="watermark">
        <img class="seal seal-large" src="<?= e(url('assets/images/scholarlocal-logo.png')) ?>" alt="" aria-hidden="true">
    </div>
    <section class="auth-card">
        <a class="auth-brand" href="<?= e(url('index.php')) ?>">
            <img class="seal" src="<?= e(url('assets/images/scholarlocal-logo.png')) ?>" alt="ScholarLocal logo" width="48" height="48">
            <span>
                <strong>ScholarLocal</strong>
                <small>PUP Research Repository</small>
            </span>
        </a>

        <div class="auth-heading">
            <p class="eyebrow maroon">EMAIL VERIFICATION</p>
            <h1>Check your email</h1>
            <p>Enter the 6-digit code we sent to <strong><?= e($maskedEmail) ?></strong>.</p>
        </div>

        <form method="post" action="<?= e(url('verify.php')) ?>" id="verify-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="verify">
            <input type="hidden" name="code" id="code">

            <span class="otp-label" id="otp-label">Verification code</span>
            <div class="otp<?= $hasError ? ' error' : '' ?>" id="otp" role="group" aria-labelledby="otp-label">
                <?php for ($i = 1; $i <= 6; $i++): ?>
                    <input inputmode="numeric" maxlength="1" aria-label="Digit <?= $i ?>"
                        <?= $i === 1 ? 'autocomplete="one-time-code" autofocus' : '' ?>>
                <?php endfor; ?>
            </div>

            <div class="otp-meta">
                <span id="expiry" data-seconds="<?= $expiresIn ?>" aria-live="polite"></span>
                <span><?= $triesLeft ?> attempt<?= $triesLeft === 1 ? '' : 's' ?> left</span>
            </div>

            <?php if ($message !== ''): ?>
                <p class="form-message <?= e($messageType) ?>" role="alert" aria-live="polite"><?= e($message) ?></p>
            <?php endif; ?>

            <button class="auth-submit" id="verify-btn" type="submit" disabled>Verify and continue</button>
        </form>

        <form method="post" action="<?= e(url('verify.php')) ?>" class="auth-links">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="resend">
            <button type="submit" id="resend" data-seconds="<?= $resendIn ?>" disabled>Resend code</button>
            <span>&middot;</span>
            <a href="<?= e(url('login.php')) ?>">Back to sign in</a>
        </form>

        <p class="security-note">Didn’t get it? Check your spam folder.</p>
    </section>
</main>

<script>
(function () {
    var boxes = Array.prototype.slice.call(document.querySelectorAll('#otp input'));
    var otp = document.getElementById('otp');
    var hidden = document.getElementById('code');
    var btn = document.getElementById('verify-btn');

    function value() { return boxes.map(function (b) { return b.value; }).join(''); }
    function sync() {
        boxes.forEach(function (b) { b.classList.toggle('filled', !!b.value); });
        hidden.value = value();
        btn.disabled = value().length !== 6;
    }

    boxes.forEach(function (b, i) {
        b.addEventListener('input', function () {
            b.value = b.value.replace(/\D/g, '').slice(-1);
            otp.classList.remove('error');
            if (b.value && i < 5) boxes[i + 1].focus();
            sync();
        });
        b.addEventListener('keydown', function (e) {
            if (e.key === 'Backspace' && !b.value && i > 0) { boxes[i - 1].value = ''; boxes[i - 1].focus(); sync(); }
            if (e.key === 'ArrowLeft' && i > 0) boxes[i - 1].focus();
            if (e.key === 'ArrowRight' && i < 5) boxes[i + 1].focus();
        });
        b.addEventListener('focus', function () { b.select(); });
        b.addEventListener('paste', function (e) {
            e.preventDefault();
            var d = ((e.clipboardData || window.clipboardData).getData('text') || '').replace(/\D/g, '').slice(0, 6);
            d.split('').forEach(function (c, k) { boxes[k].value = c; });
            if (d.length) boxes[Math.min(d.length, 5)].focus();
            sync();
        });
    });

    document.getElementById('verify-form').addEventListener('submit', sync);

    var expiry = document.getElementById('expiry');
    var resend = document.getElementById('resend');
    var expiresIn = parseInt(expiry.dataset.seconds, 10) || 0;
    var resendIn = parseInt(resend.dataset.seconds, 10) || 0;

    function fmt(s) { return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); }
    function paint() {
        expiry.textContent = expiresIn > 0 ? 'Code expires in ' + fmt(expiresIn) : 'Code expired';
        resend.disabled = resendIn > 0;
        resend.textContent = resendIn > 0 ? 'Resend code in ' + resendIn + 's' : 'Resend code';
    }
    paint();
    setInterval(function () {
        if (expiresIn > 0) expiresIn--;
        if (resendIn > 0) resendIn--;
        paint();
    }, 1000);
})();
</script>
</body>
</html>
            $message = 'Enter the 6-digit code from your email.';
            $hasError = true;
        } else {
            $result = check_verification_code($pdo, $pendingId, $code);
            if ($result === 'ok') {
                finish_verified_login($account);
            }
            if ($result === 'suspended') {
                unset($_SESSION['pending_verify_user'], $_SESSION['verify_flash'], $_SESSION['verify_next']);
                header('Location: ' . url('login.php?notice=suspended'));
                exit;
            }
            $hasError = true;
            $message = match ($result) {
                'locked'  => 'Too many incorrect attempts. Press “Resend code” to get a new one.',
                'expired' => 'This code has expired. Press “Resend code” to get a new one.',
                default   => 'Incorrect code. Please check your email and try again.',
            };
        }
    }
    $account = load_account($pdo, $pendingId) ?: $account;
}

$expiresIn = max(0, (int) ($account['verify_expires_at'] ?? 0) - time());
$resendIn = max(0, VERIFY_RESEND_COOLDOWN - (time() - (int) ($account['verify_sent_at'] ?? 0)));
$triesLeft = max(0, VERIFY_MAX_ATTEMPTS - (int) ($account['verify_attempts'] ?? 0));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Verify your PUP institutional email address to activate your ScholarLocal account.">
    <meta name="theme-color" content="#800000">
    <title>Verify email · <?= e(APP_NAME) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/images/favicon.svg')) ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Source+Sans+3:wght@400;500;600;700&family=Source+Serif+4:opsz,wght@8..60,600;8..60,700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(url('assets/css/style.css?v=' . APP_VERSION)) ?>">
</head>
<body>
<a class="skip-link" href="#main-content">Skip to main content</a>
<main class="auth-main" id="main-content">
    <div class="watermark">
        <img class="seal seal-large" src="<?= e(url('assets/images/scholarlocal-logo.png')) ?>" alt="" aria-hidden="true">
    </div>
    <section class="auth-card">
        <a class="auth-brand" href="<?= e(url('index.php')) ?>">
            <img class="seal" src="<?= e(url('assets/images/scholarlocal-logo.png')) ?>" alt="ScholarLocal logo" width="48" height="48">
            <span>
                <strong>ScholarLocal</strong>
                <small>PUP Research Repository</small>
            </span>
        </a>

        <div class="auth-heading">
            <p class="eyebrow maroon">EMAIL VERIFICATION</p>
            <h1>Check your email</h1>
            <p>Enter the 6-digit code we sent to <strong><?= e($maskedEmail) ?></strong>.</p>
        </div>

        <form method="post" action="<?= e(url('verify.php')) ?>" id="verify-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="verify">
            <input type="hidden" name="code" id="code">

            <span class="otp-label" id="otp-label">Verification code</span>
            <div class="otp<?= $hasError ? ' error' : '' ?>" id="otp" role="group" aria-labelledby="otp-label">
                <?php for ($i = 1; $i <= 6; $i++): ?>
                    <input inputmode="numeric" maxlength="1" aria-label="Digit <?= $i ?>"
                        <?= $i === 1 ? 'autocomplete="one-time-code" autofocus' : '' ?>>
                <?php endfor; ?>
            </div>

            <div class="otp-meta">
                <span id="expiry" data-seconds="<?= $expiresIn ?>" aria-live="polite"></span>
                <span><?= $triesLeft ?> attempt<?= $triesLeft === 1 ? '' : 's' ?> left</span>
            </div>

            <?php if ($message !== ''): ?>
                <p class="form-message <?= e($messageType) ?>" role="alert" aria-live="polite"><?= e($message) ?></p>
            <?php endif; ?>

            <button class="auth-submit" id="verify-btn" type="submit" disabled>Verify and continue</button>
        </form>

        <form method="post" action="<?= e(url('verify.php')) ?>" class="auth-links">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="resend">
            <button type="submit" id="resend" data-seconds="<?= $resendIn ?>" disabled>Resend code</button>
            <span>&middot;</span>
            <a href="<?= e(url('login.php')) ?>">Back to sign in</a>
        </form>

        <p class="security-note">Didn’t get it? Check your spam folder.</p>
    </section>
</main>

<script>
(function () {
    var boxes = Array.prototype.slice.call(document.querySelectorAll('#otp input'));
    var otp = document.getElementById('otp');
    var hidden = document.getElementById('code');
    var btn = document.getElementById('verify-btn');

    function value() { return boxes.map(function (b) { return b.value; }).join(''); }
    function sync() {
        boxes.forEach(function (b) { b.classList.toggle('filled', !!b.value); });
        hidden.value = value();
        btn.disabled = value().length !== 6;
    }

    boxes.forEach(function (b, i) {
        b.addEventListener('input', function () {
            b.value = b.value.replace(/\D/g, '').slice(-1);
            otp.classList.remove('error');
            if (b.value && i < 5) boxes[i + 1].focus();
            sync();
        });
        b.addEventListener('keydown', function (e) {
            if (e.key === 'Backspace' && !b.value && i > 0) { boxes[i - 1].value = ''; boxes[i - 1].focus(); sync(); }
            if (e.key === 'ArrowLeft' && i > 0) boxes[i - 1].focus();
            if (e.key === 'ArrowRight' && i < 5) boxes[i + 1].focus();
        });
        b.addEventListener('focus', function () { b.select(); });
        b.addEventListener('paste', function (e) {
            e.preventDefault();
            var d = ((e.clipboardData || window.clipboardData).getData('text') || '').replace(/\D/g, '').slice(0, 6);
            d.split('').forEach(function (c, k) { boxes[k].value = c; });
            if (d.length) boxes[Math.min(d.length, 5)].focus();
            sync();
        });
    });

    document.getElementById('verify-form').addEventListener('submit', sync);

    var expiry = document.getElementById('expiry');
    var resend = document.getElementById('resend');
    var expiresIn = parseInt(expiry.dataset.seconds, 10) || 0;
    var resendIn = parseInt(resend.dataset.seconds, 10) || 0;

    function fmt(s) { return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); }
    function paint() {
        expiry.textContent = expiresIn > 0 ? 'Code expires in ' + fmt(expiresIn) : 'Code expired';
        resend.disabled = resendIn > 0;
        resend.textContent = resendIn > 0 ? 'Resend code in ' + resendIn + 's' : 'Resend code';
    }
    paint();
    setInterval(function () {
        if (expiresIn > 0) expiresIn--;
        if (resendIn > 0) resendIn--;
        paint();
    }, 1000);
})();
</script>
</body>
</html>
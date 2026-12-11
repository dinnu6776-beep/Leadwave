<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

if (current_user()) redirect('dashboard.php');

$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$resetRow = null;
$error = null;
$sent = false;

if ($token !== '' && preg_match('/^[a-f0-9]{64}$/', $token)) {
    $hash = hash('sha256', $token);
    $resetRow = row('SELECT pr.*, u.email, u.name FROM password_resets pr JOIN users u ON u.id = pr.user_id
        WHERE pr.token_hash = ? AND pr.used_at IS NULL AND pr.expires_at > NOW()', [$hash]);
    if (!$resetRow) {
        $error = 'This password reset link has expired or was already used. Request a new one below.';
        $token = '';
    }
} elseif ($token !== '') {
    $error = 'Invalid password reset link.';
    $token = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $ip = request_ip();

    if ($resetRow) {
        $p1 = (string)($_POST['password'] ?? '');
        $p2 = (string)($_POST['password_confirm'] ?? '');
        if (strlen($p1) < 8) {
            $error = 'Choose a password with at least 8 characters.';
        } elseif (!hash_equals($p1, $p2)) {
            $error = 'Passwords do not match.';
        } else {
            q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($p1, PASSWORD_DEFAULT), $resetRow['user_id']]);
            q('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL', [$resetRow['user_id']]);
            q('DELETE FROM login_attempts WHERE email = ?', [$resetRow['email']]);
            flash('Your password has been updated. Log in with your new password.');
            redirect('login.php');
        }
    } else {
        $email = mb_substr(strtolower(trim((string)($_POST['email'] ?? ''))), 0, 190);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid email address.';
        } else {
            $recentIp = (int)val('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND email = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)', [$ip, 'reset:' . $email]);
            if ($recentIp < 3) {
                q('INSERT INTO login_attempts (ip, email) VALUES (?, ?)', [$ip, 'reset:' . $email]);
                $u = row('SELECT id, name, email FROM users WHERE email = ?', [$email]);
                if ($u) {
                    $rawTok = bin2hex(random_bytes(32));
                    q('DELETE FROM password_resets WHERE expires_at < NOW() OR (user_id = ? AND used_at IS NULL)', [$u['id']]);
                    q('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))',
                        [$u['id'], hash('sha256', $rawTok)]);
                    $link = rtrim((string)cfg('base_url', 'https://leadswave.digital'), '/') . '/forgot?token=' . $rawTok;
                    $body = "Hi {$u['name']},\n\nUse the link below to reset your LeadWave password (valid for 1 hour):\n\n$link\n\nIf you did not request this, you can safely ignore this email.";
                    send_mail($u['email'], '[LeadWave] Reset your password', $body);
                }
            }
            // Always show the same message so attackers cannot enumerate registered emails
            $sent = true;
        }
    }
}
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Reset password · LeadWave</title><link rel="stylesheet" href="/assets/app.css?v=4"><link rel="icon" href="/assets/favicon.svg" type="image/svg+xml"></head>
<body class="auth">
<form method="post" class="auth-card">
  <a class="brand-lg" href="/" style="text-decoration:none;color:inherit"><span class="logo">〰</span> LeadWave</a>
  <?php if ($resetRow): ?>
    <p class="muted">Choose a new password for <b><?= h($resetRow['email']) ?></b>.</p>
    <?php if ($error): ?><div class="alert err"><?= h($error) ?></div><?php endif; ?>
    <?= csrf_field() ?>
    <input type="hidden" name="token" value="<?= h($token) ?>">
    <label>New password <input type="password" name="password" minlength="8" required autofocus placeholder="At least 8 characters"></label>
    <label>Confirm new password <input type="password" name="password_confirm" minlength="8" required></label>
    <button class="btn primary block">Save new password</button>
  <?php elseif ($sent): ?>
    <div class="alert ok">If an account exists for that email, we've sent a password reset link (valid for 1 hour). Check your inbox and spam folder.</div>
  <?php else: ?>
    <p class="muted">Enter your login email and we'll send you a link to reset your password.</p>
    <?php if ($error): ?><div class="alert err"><?= h($error) ?></div><?php endif; ?>
    <?= csrf_field() ?>
    <label>Email <input type="email" name="email" required autofocus value="<?= h($_POST['email'] ?? '') ?>"></label>
    <button class="btn primary block">Send reset link</button>
  <?php endif; ?>
  <p class="muted small" style="text-align:center;margin:14px 0 0"><a href="/login">Back to log in</a> · <a href="<?= h(wa_link('Hi, I need help resetting my LeadWave password')) ?>">WhatsApp support</a></p>
</form>
</body></html>

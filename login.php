<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

if (current_user()) redirect('dashboard.php');

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $email = mb_substr(strtolower(trim((string)($_POST['email'] ?? ''))), 0, 190);
    $pass = (string)($_POST['password'] ?? '');
    $ip = request_ip();

    // Prune stale attempts occasionally
    if (random_int(1, 20) === 1) {
        q('DELETE FROM login_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
    }

    // DB-backed brute-force brake (cannot be bypassed by dropping session cookies)
    $ipFails = (int)val('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)', [$ip]);
    $emailFails = $email !== '' ? (int)val('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)', [$email]) : 0;

    if ($ipFails >= 10 || $emailFails >= 6) {
        $error = 'Too many failed login attempts. Please wait 15 minutes or reset your password.';
    } else {
        $u = $email !== '' ? row('SELECT * FROM users WHERE email = ?', [$email]) : null;
        if ($u && password_verify($pass, $u['password_hash'])) {
            q('DELETE FROM login_attempts WHERE ip = ? OR email = ?', [$ip, $email]);
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$u['id'];
            if ($u['role'] === 'superadmin') {
                $_SESSION['ws'] = (int)val('SELECT id FROM workspaces ORDER BY id LIMIT 1');
            }
            q('UPDATE users SET last_login_at = NOW() WHERE id = ?', [$u['id']]);
            redirect('dashboard.php');
        }
        q('INSERT INTO login_attempts (ip, email) VALUES (?, ?)', [$ip, $email ?: '-']);
        $error = 'Wrong email or password.';
    }
}
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Log in · LeadWave</title><link rel="stylesheet" href="/assets/app.css?v=4"><link rel="icon" href="/assets/favicon.svg" type="image/svg+xml"></head>
<body class="auth">
<form method="post" class="auth-card">
  <a class="brand-lg" href="/" style="text-decoration:none;color:inherit"><span class="logo">〰</span> LeadWave</a>
  <p class="muted">WhatsApp inbox, broadcasts and ad leads in one place.</p>
  <?php foreach (flash() as $f): ?><div class="alert <?= h($f['type']) ?>"><?= h($f['msg']) ?></div><?php endforeach; ?>
  <?php if ($error): ?><div class="alert err"><?= h($error) ?></div><?php endif; ?>
  <?= csrf_field() ?>
  <label>Email <input type="email" name="email" required autofocus value="<?= h($_POST['email'] ?? '') ?>"></label>
  <label><span style="display:flex;justify-content:space-between"><span>Password</span><a href="/forgot" style="font-size:12px">Forgot password?</a></span>
    <input type="password" name="password" required></label>
  <button class="btn primary block">Log in</button>
  <p class="muted small" style="text-align:center;margin:14px 0 0">New to LeadWave? <a href="/freetrial">Start a free trial</a> · <a href="/">Back to website</a></p>
</form>
</body></html>

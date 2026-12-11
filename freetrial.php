<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';

if (current_user()) redirect('/dashboard');

$industries = ['Real estate', 'Clinic or hospital', 'Education or coaching', 'D2C or e-commerce', 'Marketing agency', 'Travel', 'Automobile', 'Other'];
$lead = $_SESSION['trial_lead'] ?? [];
$errors = [];
$v = fn(string $k) => trim((string)($_POST[$k] ?? ($lead[$k] ?? '')));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $step = (string)($_POST['step'] ?? 'signup');

    // Bots fill hidden fields; quietly pretend it worked.
    if (trim((string)($_POST['website'] ?? '')) !== '') redirect('/freetrial');

    $name = $v('name');
    $business = $v('business');
    $email = strtolower($v('email'));
    $phone = $v('phone');

    if ($name === '') $errors[] = 'Enter your name.';
    if ($business === '') $errors[] = 'Enter your business name.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email address.';
    if (strlen(preg_replace('/\D+/', '', $phone)) < 10) $errors[] = 'Enter your WhatsApp number with at least 10 digits.';
    if (!$errors && site_rate_limited()) $errors[] = 'Too many sign-ups from this connection. Try again in an hour or WhatsApp us.';

    $utm = array_filter(array_intersect_key($_POST, array_flip(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'gclid', 'fbclid'])));

    if (!$errors && $step === 'lead') {
        // Step 1 from the home page: keep the lead even if they never finish.
        $id = save_site_lead('lead', compact('name', 'business', 'email', 'phone') + $utm);
        $_SESSION['trial_lead'] = compact('name', 'business', 'email', 'phone') + ['lead_id' => $id, 'utm' => $utm];
        notify_admin("New website lead: $business", "Name: $name\nBusiness: $business\nEmail: $email\nWhatsApp: $phone\nSource: " . json_encode($utm));
        redirect('/freetrial#finish');
    }

    if (!$errors && $step === 'signup') {
        $pass = (string)($_POST['password'] ?? '');
        $industry = in_array($_POST['industry'] ?? '', $industries, true) ? (string)$_POST['industry'] : 'Other';
        if (strlen($pass) < 8) $errors[] = 'Choose a password with at least 8 characters.';
        if (empty($_POST['agree'])) $errors[] = 'Please accept the terms and privacy policy to continue.';
        if (!$errors && val('SELECT id FROM users WHERE email = ?', [$email])) {
            $errors[] = 'That email already has a LeadWave login. Log in instead, or use another email.';
        }

        if (!$errors) {
            $utm = $utm ?: ($lead['utm'] ?? []);
            $pdo = db();
            $pdo->beginTransaction();
            try {
                q('INSERT INTO workspaces (name, plan, status, trial_ends_at, phone, industry, signup_source) VALUES (?,?,?,?,?,?,?)', [
                    mb_substr($business, 0, 150), 'trial', 'active', date('Y-m-d H:i:s', time() + TRIAL_DAYS * 86400),
                    normalize_phone($phone), $industry, $utm ? mb_substr(json_encode($utm), 0, 255) : 'website',
                ]);
                $wsId = (int)$pdo->lastInsertId();
                q('INSERT INTO users (workspace_id, name, email, password_hash, role) VALUES (?,?,?,?,?)',
                    [$wsId, mb_substr($name, 0, 120), $email, password_hash($pass, PASSWORD_DEFAULT), 'owner']);
                $uid = (int)$pdo->lastInsertId();
                if (!empty($lead['lead_id'])) {
                    q("UPDATE site_leads SET kind = 'trial', workspace_id = ? WHERE id = ?", [$wsId, (int)$lead['lead_id']]);
                } else {
                    $lid = save_site_lead('trial', compact('name', 'business', 'email', 'phone') + $utm);
                    q('UPDATE site_leads SET workspace_id = ? WHERE id = ?', [$wsId, $lid]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                $errors[] = 'We could not create your account just now. Please try again, or WhatsApp us and we will set it up for you.';
            }

            if (!$errors) {
                unset($_SESSION['trial_lead']);
                session_regenerate_id(true);
                $_SESSION['uid'] = $uid;
                q('UPDATE users SET last_login_at = NOW() WHERE id = ?', [$uid]);
                notify_admin("New free trial: $business", "Name: $name\nBusiness: $business ($industry)\nEmail: $email\nWhatsApp: $phone\nTrial ends: " . date('d M Y', time() + TRIAL_DAYS * 86400));
                flash('Your 14-day trial has started. Next, connect your WhatsApp number.');
                redirect('/connect');
            }
        }
    }
}

$lead = $_SESSION['trial_lead'] ?? [];
$v = fn(string $k) => trim((string)($_POST[$k] ?? ($lead[$k] ?? '')));

site_start('Start your free trial', 'Start a 14-day free trial of LeadWave. Free official WhatsApp Business API setup, shared inbox, ad-lead tracking and landing pages. No card needed.', 'freetrial');
?>
<section class="phead">
  <div class="wrap">
    <h1 class="d2"><?= $lead ? 'One more step, ' . h(explode(' ', $lead['name'])[0]) : 'Start your 14-day free trial' ?></h1>
    <p class="lede"><?= $lead ? 'Choose a password to open your LeadWave account. We have your details and our team will reach you on WhatsApp for the free API setup.' : 'Create your account in a minute. Our team sets up your official WhatsApp Business API for free while you explore.' ?></p>
  </div>
</section>
<section class="sec" style="padding-top:48px">
  <div class="wrap split">
    <form method="post" class="form" id="finish" novalidate>
      <?php foreach ($errors as $e): ?><div class="notice err"><?= h($e) ?></div><?php endforeach; ?>
      <?= csrf_field() ?><input type="hidden" name="step" value="signup">
      <?php foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'gclid', 'fbclid'] as $k): if (!empty($_GET[$k]) || !empty($_POST[$k])): ?>
        <input type="hidden" name="<?= $k ?>" value="<?= h(mb_substr((string)($_POST[$k] ?? $_GET[$k]), 0, 120)) ?>">
      <?php endif; endforeach; ?>
      <div class="hp" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></div>
      <div class="two">
        <label>Your name<input name="name" required autocomplete="name" value="<?= h($v('name')) ?>" maxlength="120"></label>
        <label>Business name<input name="business" required autocomplete="organization" value="<?= h($v('business')) ?>" maxlength="150"></label>
      </div>
      <div class="two">
        <label>Work email<input name="email" type="email" required autocomplete="email" value="<?= h($v('email')) ?>" maxlength="190"></label>
        <label>WhatsApp number<input name="phone" required inputmode="tel" autocomplete="tel" value="<?= h($v('phone')) ?>" maxlength="20"></label>
      </div>
      <div class="two">
        <label>Industry
          <select name="industry">
            <?php foreach ($industries as $i): ?><option<?= ($_POST['industry'] ?? '') === $i ? ' selected' : '' ?>><?= h($i) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label>Create a password<input name="password" type="password" required minlength="8" autocomplete="new-password" placeholder="At least 8 characters"<?= $lead ? ' autofocus' : '' ?>></label>
      </div>
      <label class="check"><input type="checkbox" name="agree" value="1" required<?= !empty($_POST['agree']) ? ' checked' : '' ?>> <span>I agree to the <a href="/terms" target="_blank">terms of service</a> and <a href="/privacy" target="_blank">privacy policy</a>.</span></label>
      <button class="btn-l solid">Start my free trial</button>
      <p class="fine">Already have an account? <a href="/login">Log in</a></p>
    </form>

    <div>
      <h2 class="d3">What happens next</h2>
      <ol class="steps-mini">
        <li><b>Your account opens right away</b>Explore the inbox, pipeline, templates and landing page builder with your 14-day trial.</li>
        <li><b>We message you on WhatsApp</b>Our team helps connect your number to the official WhatsApp Business API, free of charge.</li>
        <li><b>Meta approves your display name</b>Your business name shows on every message. This usually takes 1 to 3 working days.</li>
        <li><b>You start answering real leads</b>Point your Click-to-WhatsApp ads or a LeadWave landing page at your number.</li>
      </ol>
      <p class="fine">No card needed. Nothing is charged when the trial ends. Questions? <a href="<?= h(wa_link('Hi, I want to know more about the LeadWave free trial')) ?>">WhatsApp us</a>.</p>
    </div>
  </div>
</section>
<?php site_end();

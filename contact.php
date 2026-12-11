<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';

$c = company();
$errors = [];
$sent = !empty($_GET['sent']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (trim((string)($_POST['website'] ?? '')) !== '') redirect('/contact?sent=1');
    $d = array_map(fn($x) => is_string($x) ? trim($x) : '', $_POST);
    if (($d['name'] ?? '') === '') $errors[] = 'Enter your name.';
    if (!filter_var($d['email'] ?? '', FILTER_VALIDATE_EMAIL) && strlen(preg_replace('/\D+/', '', $d['phone'] ?? '')) < 10) $errors[] = 'Enter an email or a WhatsApp number so we can reply.';
    if (($d['message'] ?? '') === '') $errors[] = 'Tell us what you need help with.';
    if (!$errors && site_rate_limited()) $errors[] = 'Too many messages from this connection. Please WhatsApp us instead.';
    if (!$errors) {
        $spam = is_contact_spam($d['message']);
        save_site_lead('contact', $d, $spam ? 'junk' : 'new');
        if ($spam) redirect('/contact?sent=1');
        notify_admin('Contact form: ' . ($d['business'] ?: $d['name']), "Name: {$d['name']}\nBusiness: {$d['business']}\nEmail: {$d['email']}\nWhatsApp: {$d['phone']}\n\n{$d['message']}");
        redirect('/contact?sent=1');
    }
}

site_start('Contact us', 'Talk to the LeadWave team about WhatsApp Business API setup, pricing, agency plans or support.', 'contact');
?>
<section class="phead"><div class="wrap"><h1 class="d2">Talk to the LeadWave team</h1><p class="lede">Questions about setup, pricing or an agency plan? Send a message and we reply within one working day, usually much sooner on WhatsApp.</p></div></section>
<section class="sec" style="padding-top:48px">
  <div class="wrap split">
    <form method="post" class="form">
      <?php if ($sent): ?><div class="notice ok">Thanks, your message is in. We'll get back to you within one working day.</div><?php endif; ?>
      <?php foreach ($errors as $e): ?><div class="notice err"><?= h($e) ?></div><?php endforeach; ?>
      <?= csrf_field() ?>
      <div class="hp" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></div>
      <div class="two">
        <label>Your name<input name="name" required maxlength="120" value="<?= h($_POST['name'] ?? '') ?>"></label>
        <label>Business<input name="business" maxlength="150" value="<?= h($_POST['business'] ?? '') ?>"></label>
      </div>
      <div class="two">
        <label>Email<input name="email" type="email" maxlength="190" value="<?= h($_POST['email'] ?? '') ?>"></label>
        <label>WhatsApp number<input name="phone" inputmode="tel" maxlength="20" value="<?= h($_POST['phone'] ?? '') ?>"></label>
      </div>
      <label>How can we help?<textarea name="message" rows="5" required maxlength="2000"><?= h($_POST['message'] ?? '') ?></textarea></label>
      <button class="btn-l solid">Send message</button>
    </form>
    <div>
      <h2 class="d3">Other ways to reach us</h2>
      <p style="margin-top:16px"><b>WhatsApp</b><br><a href="<?= h(wa_link('Hi, I have a question about LeadWave')) ?>"><?= h($c['phone']) ?></a></p>
      <p><b>Email</b><br><a href="mailto:<?= h($c['email']) ?>"><?= h($c['email']) ?></a></p>
      <p><b>Office</b><br><?= h($c['legal']) ?><br><?= h($c['city']) ?></p>
      <p><b>Hours</b><br>Monday to Saturday, 10 AM to 7 PM IST</p>
    </div>
  </div>
</section>
<?php site_end();

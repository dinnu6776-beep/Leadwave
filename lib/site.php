<?php
declare(strict_types=1);

/* Shared header/footer for the public website (home, pricing, legal pages). */

function site_start(string $title, string $desc, string $active = '', array $opt = []): void
{
    $full = $active === 'home' ? $title : $title . ' | LeadWave';
    $canon = rtrim((string)cfg('base_url', ''), '/') . strtok($_SERVER['REQUEST_URI'] ?? '/', '?');
    $nav = ['features' => 'Features', 'landing-pages' => 'Landing pages', 'pricing' => 'Pricing', 'contact' => 'Contact'];
    $loggedIn = (bool)current_user();
    ?><!DOCTYPE html>
<html lang="en-IN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h($full) ?></title>
<meta name="description" content="<?= h($desc) ?>">
<link rel="canonical" href="<?= h($canon) ?>">
<meta property="og:title" content="<?= h($full) ?>"><meta property="og:description" content="<?= h($desc) ?>">
<meta property="og:type" content="website"><meta property="og:url" content="<?= h($canon) ?>">
<meta name="theme-color" content="#10262E">
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,700;12..96,800&family=Instrument+Sans:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/site.css?v=1">
<link rel="stylesheet" href="/assets/leadwave-ux.css?v=1">
<script>document.documentElement.classList.add("js")</script>
<?php if (!empty($opt['noindex'])): ?><meta name="robots" content="noindex"><?php endif; ?>
<?php if (is_file(__DIR__ . '/seo.php')) { require_once __DIR__ . '/seo.php'; echo seo_head($full, $desc, $canon, $active); } ?>
</head>
<body class="site <?= h($opt['body'] ?? '') ?>">
<a class="skip" href="#main">Skip to content</a>
<header class="nav">
  <div class="wrap nav-in">
    <a class="mark" href="/" aria-label="LeadWave home"><?= site_logo() ?><span>LeadWave</span></a>
    <button class="nav-toggle" aria-expanded="false" aria-controls="nav-links">Menu</button>
    <nav id="nav-links" class="nav-links">
      <?php foreach ($nav as $k => $l): ?><a href="/<?= $k ?>"<?= $active === $k ? ' aria-current="page"' : '' ?>><?= h($l) ?></a><?php endforeach; ?>
      <?php if ($loggedIn): ?>
        <a class="btn-s ghost" href="/dashboard">Open dashboard</a>
      <?php else: ?>
        <a href="/login" class="login-link">Log in</a>
        <a class="btn-s solid" href="/freetrial">Start free trial</a>
      <?php endif; ?>
    </nav>
  </div>
</header>
<main id="main">
<?php
}

function site_end(string $script = ''): void
{
    $c = company();
    ?>
</main>
<footer class="foot">
  <div class="wrap foot-grid">
    <div class="foot-brand">
      <a class="mark" href="/"><?= site_logo() ?><span>LeadWave</span></a>
      <p>WhatsApp inbox, ad-lead tracking and landing pages for Indian businesses, built on the official WhatsApp Business Platform.</p>
    </div>
    <div><h4>Product</h4><a href="/features">Features</a><a href="/landing-pages">Landing pages</a><a href="/pricing">Pricing</a><a href="/freetrial">Free trial</a></div>
    <div><h4>Company</h4><a href="/about">About</a><a href="/contact">Contact</a><a href="<?= h(wa_link('Hi, I have a question about LeadWave')) ?>" rel="noopener">WhatsApp us</a></div>
    <div><h4>Legal</h4><a href="/privacy">Privacy policy</a><a href="/terms">Terms of service</a><a href="/refund-policy">Refund policy</a><a href="/data-deletion">Data deletion</a></div>
  </div>
  <div class="wrap foot-base">
    <span>© <?= date('Y') ?> <?= h($c['legal']) ?>. <?= h($c['city']) ?>.</span>
    <span>WhatsApp is a trademark of WhatsApp LLC. LeadWave is an independent product and is not affiliated with Meta.</span>
  </div>
</footer>
<script src="/assets/site.js?v=1" defer></script>
<?= $script ?>
</body></html>
<?php
}

function site_logo(): string
{
    return '<svg class="mark-ic" viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="9" fill="#0B7A75"/><path d="M6 19c3-5 5-5 8 0s5 5 8 0 4-4 4-4" fill="none" stroke="#fff" stroke-width="2.6" stroke-linecap="round"/><circle cx="24.5" cy="10.5" r="2.5" fill="#F2B705"/></svg>';
}

/** Mini lead-capture form used on the home page and feature pages. Posts to /freetrial. */
function lead_form(string $id = 'hero', string $button = 'Get my free setup', string $step = 'lead'): string
{
    $utm = '';
    foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'gclid', 'fbclid'] as $k) {
        if (!empty($_GET[$k])) $utm .= '<input type="hidden" name="' . $k . '" value="' . h(mb_substr((string)$_GET[$k], 0, 120)) . '">';
    }
    ob_start(); ?>
<form class="lead-form" method="post" action="/freetrial" id="lf-<?= h($id) ?>">
  <input type="hidden" name="step" value="<?= h($step) ?>"><?= csrf_field() ?><?= $utm ?>
  <div class="hp" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></div>
  <div class="lf-row">
    <label>Your name<input name="name" required autocomplete="name" maxlength="120"></label>
    <label>Business name<input name="business" required autocomplete="organization" maxlength="150"></label>
  </div>
  <div class="lf-row">
    <label>WhatsApp number<input name="phone" required inputmode="tel" autocomplete="tel" placeholder="98765 43210" maxlength="20"></label>
    <label>Work email<input name="email" type="email" required autocomplete="email" maxlength="190"></label>
  </div>
  <button class="btn-l solid"><?= h($button) ?></button>
  <p class="fine"><?= $step === 'setup' ? 'We’ll contact you about connecting your business number.' : 'Free WhatsApp API setup and 14 days of LeadWave. No card needed.' ?></p>
</form>
<?php
    return (string)ob_get_clean();
}

function is_contact_spam(string $message): bool
{
    preg_match_all('~(?<![a-z0-9@.-])(?:[a-z0-9-]+\.)+[a-z]{2,63}\b~i', strtolower($message), $matches);
    $external = false;
    foreach ($matches[0] as $host) {
        if ($host === 'indexdomain.pro' || str_ends_with($host, '.indexdomain.pro')) return true;
        if ($host !== 'leadswave.digital' && !str_ends_with($host, '.leadswave.digital')) $external = true;
    }
    return $external && preg_match('~\b(?:submit|add|list)\b.{0,100}\b(?:google.{0,25}index|search engines?|search index)\b~is', $message) === 1;
}

/** Record a website lead (trial start, contact form). Returns the new id. */
function save_site_lead(string $kind, array $d, string $status = 'new'): int
{
    $utm = [];
    foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'gclid', 'fbclid'] as $k) {
        if (!empty($d[$k])) $utm[$k] = mb_substr((string)$d[$k], 0, 120);
    }
    q('INSERT INTO site_leads (kind, name, business, email, phone, message, utm, ip, status) VALUES (?,?,?,?,?,?,?,?,?)', [
        $kind,
        mb_substr(trim((string)($d['name'] ?? '')), 0, 120),
        mb_substr(trim((string)($d['business'] ?? '')), 0, 150) ?: null,
        mb_substr(strtolower(trim((string)($d['email'] ?? ''))), 0, 190) ?: null,
        ($d['phone'] ?? '') !== '' ? normalize_phone((string)$d['phone']) : null,
        ($d['message'] ?? '') !== '' ? mb_substr(trim((string)$d['message']), 0, 2000) : null,
        $utm ? json_encode($utm) : null,
        client_ip(), $status,
    ]);
    return (int)db()->lastInsertId();
}

function client_ip(): string
{
    return request_ip();
}

/** Too many website form posts from one IP in the last hour? */
function site_rate_limited(int $max = 6): bool
{
    return (int)val('SELECT COUNT(*) FROM site_leads WHERE ip = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)', [client_ip()]) >= $max;
}

/** Best-effort email to the LeadWave admin via SMTP (if configured) or PHP mail(). */
function notify_admin(string $subject, string $body): void
{
    $to = (string)cfg('admin_email', company()['email']);
    if ($to === '') return;
    send_mail($to, '[LeadWave] ' . $subject, $body);
}

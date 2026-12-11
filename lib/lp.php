<?php
declare(strict_types=1);

/* Landing pages: templates, defaults, rendering and form handling. */

function lp_templates(): array
{
    return [
        'full' => ['name' => 'Complete lead page', 'desc' => 'Full page: hero form, proof, benefits, steps, reviews, FAQ. Recommended.'],
        'split' => ['name' => 'Lead form', 'desc' => 'Offer on the left, form on the right.'],
        'stacked' => ['name' => 'Offer spotlight', 'desc' => 'Big photo on top, form below.'],
        'whatsapp' => ['name' => 'WhatsApp direct', 'desc' => 'One offer and a "Chat on WhatsApp" button.'],
    ];
}

function lp_defaults(string $brand = 'Your business'): array
{
    return [
        'brand_name' => $brand,
        'logo_url' => '',
        'headline' => 'Book your free consultation',
        'subheadline' => 'Tell us a little about what you need. Our team will message you on WhatsApp within minutes.',
        'bullets' => "Free, no-obligation consultation\nReply on WhatsApp within minutes\nTrusted by hundreds of local customers",
        'hero_image' => '',
        'cta_text' => 'Get a call back',
        'color' => '#0B7A75',
        'testimonial' => '',
        'testimonial_by' => '',
        'field_email' => 0,
        'field_city' => 1,
        'field_message' => 0,
        'consent_text' => 'I agree to receive updates from ' . $brand . ' on WhatsApp.',
        'thanks_title' => 'Thank you! We have your details.',
        'thanks_text' => 'Our team will message you on WhatsApp shortly. You can also start the chat now.',
        'wa_button' => 1,
        'wa_text' => 'Hi, I just filled the form on your website.',
        'auto_template_id' => 0,
        'auto_params' => '',
        'pixel_id' => '',
        'ga_id' => '',
        'seo_title' => '',
        'seo_desc' => '',
        // Complete lead page sections. One item per line, parts separated by |
        'offer_note' => 'Limited free slots this week',
        'stats' => "500+ | happy customers\n4.8 / 5 | average rating\n10 years | in business\n30 min | average reply time",
        'benefits_title' => 'Why customers choose us',
        'benefits' => "Expert team | Every consultation is handled by an experienced specialist, not a salesperson.\nClear pricing | You get a written quote before any work starts. No hidden charges.\nQuick response | We reply on WhatsApp within minutes during working hours.",
        'steps_title' => 'How it works',
        'steps' => "Fill the form | Share your name and WhatsApp number. It takes 20 seconds.\nGet a WhatsApp message | Our team messages you to understand what you need.\nBook your free consultation | Pick a time that suits you, online or in person.",
        'reviews_title' => 'What our customers say',
        'reviews' => '',
        'faq_title' => 'Questions, answered',
        'faqs' => "Is the consultation really free? | Yes. There is no charge and no obligation to buy anything.\nHow soon will you contact me? | Usually within 30 minutes on WhatsApp during working hours.\nWill you share my number? | No. Your details are used only to contact you about your enquiry.",
        'final_title' => 'Ready to get started?',
        'final_text' => 'Fill the form and our team will message you on WhatsApp shortly.',
        'address' => '',
        'privacy_url' => '',
        'demo' => 0,
    ];
}

function lp_data(array $page): array
{
    $d = json_decode((string)($page['data'] ?? ''), true);
    return array_merge(lp_defaults(), is_array($d) ? $d : []);
}

function lp_slugify(string $s): string
{
    $s = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-'));
    $s = substr($s, 0, 60);
    return strlen($s) >= 2 ? trim($s, '-') : 'page-' . bin2hex(random_bytes(3));
}

function lp_unique_slug(string $base, int $exceptId = 0): string
{
    $slug = lp_slugify($base);
    $try = $slug;
    $i = 2;
    while (val('SELECT id FROM landing_pages WHERE slug = ? AND id <> ?', [$try, $exceptId])) {
        $try = substr($slug, 0, 56) . '-' . $i++;
    }
    return $try;
}

function lp_url(array $page): string
{
    return rtrim((string)cfg('base_url', ''), '/') . '/p/' . $page['slug'];
}

/** WhatsApp number (digits) visitors should chat with. */
function lp_business_number(array $page): string
{
    $acct = !empty($page['wa_account_id']) ? wa_account((int)$page['workspace_id'], (int)$page['wa_account_id']) : wa_account((int)$page['workspace_id']);
    $n = preg_replace('/\D+/', '', (string)($acct['display_phone'] ?? ''));
    if ($n === '') $n = preg_replace('/\D+/', '', (string)val('SELECT phone FROM workspaces WHERE id = ?', [$page['workspace_id']]));
    return (string)$n;
}

function lp_safe_color(string $c): string
{
    return preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? $c : '#0B7A75';
}

function lp_safe_url(string $u): string
{
    $u = trim($u);
    if ($u === '') return '';
    if (str_starts_with($u, '/uploads/')) return $u;
    return preg_match('#^https://[^\s"\'<>]+$#i', $u) ? $u : '';
}

function lp_form_token(string $slug): string
{
    $ts = (string)time();
    return $ts . '.' . substr(hash_hmac('sha256', $slug . '|' . $ts, (string)cfg('app_key')), 0, 24);
}

function lp_form_token_ok(string $slug, string $tok): bool
{
    [$ts, $sig] = array_pad(explode('.', $tok, 2), 2, '');
    if (!ctype_digit($ts) || !hash_equals(substr(hash_hmac('sha256', $slug . '|' . $ts, (string)cfg('app_key')), 0, 24), $sig)) return false;
    $age = time() - (int)$ts;
    return $age >= 2 && $age < 86400;
}

/**
 * Save a form submission: contact + conversation in the inbox, submission row,
 * and the automatic WhatsApp template for opted-in leads. Returns an error or null.
 */
function lp_handle_submit(array $page, array $d, array $post): ?string
{
    $name = mb_substr(trim((string)($post['name'] ?? '')), 0, 150);
    $phoneRaw = (string)($post['phone'] ?? '');
    $phone = normalize_phone($phoneRaw);
    $email = mb_substr(strtolower(trim((string)($post['email'] ?? ''))), 0, 190);
    $city = mb_substr(trim((string)($post['city'] ?? '')), 0, 100);
    $message = mb_substr(trim((string)($post['message'] ?? '')), 0, 1000);
    $optIn = !empty($post['consent']) ? 1 : 0;

    if ($name === '') return 'Please enter your name.';
    if (strlen($phone) < 11 || strlen($phone) > 15) return 'Please enter a valid WhatsApp number.';
    if ($d['field_email'] && $email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) return 'Please enter a valid email address.';

    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    if ((int)val('SELECT COUNT(*) FROM lp_submissions WHERE ip = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)', [$ip]) >= 5) {
        return 'Too many submissions from this connection. Please try again in a few minutes.';
    }

    $ws = (int)$page['workspace_id'];
    $utm = [];
    foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'fbclid', 'gclid'] as $k) {
        if (!empty($post[$k])) $utm[$k] = mb_substr((string)$post[$k], 0, 150);
    }

    $contactId = upsert_contact($ws, $phone, $name, 'landing_page');
    if ($email !== '') q('UPDATE contacts SET email = COALESCE(NULLIF(email, \'\'), ?) WHERE id = ?', [$email, $contactId]);
    if ($city !== '') q("UPDATE contacts SET tags = TRIM(BOTH ',' FROM CONCAT_WS(',', NULLIF(tags, ''), ?)) WHERE id = ? AND (tags IS NULL OR FIND_IN_SET(?, tags) = 0)", [$city, $contactId, $city]);
    if ($optIn) {
        q('UPDATE contacts SET opted_in = 1, opted_in_at = NOW(), opt_in_source = ? WHERE id = ?', ['landing page: ' . $page['slug'], $contactId]);
    }
    $note = trim(($message !== '' ? "Message: $message\n" : '') . ($city !== '' ? "City: $city\n" : '') . 'Landing page: ' . $page['title']);
    q("UPDATE contacts SET notes = TRIM(CONCAT(COALESCE(notes, ''), '\n', ?)) WHERE id = ?", [date('d M H:i') . ' · ' . $note, $contactId]);

    q('INSERT INTO lp_submissions (landing_page_id, workspace_id, contact_id, name, phone, email, fields, opted_in, utm, ip) VALUES (?,?,?,?,?,?,?,?,?,?)', [
        $page['id'], $ws, $contactId, $name, $phone, $email ?: null,
        json_encode(array_filter(['city' => $city, 'message' => $message]), JSON_UNESCAPED_UNICODE) ?: null,
        $optIn, $utm ? json_encode($utm) : null, $ip,
    ]);
    $subId = (int)db()->lastInsertId();
    q('UPDATE landing_pages SET submissions = submissions + 1 WHERE id = ?', [$page['id']]);

    // Put the lead in the inbox if a WhatsApp number is connected.
    $acct = !empty($page['wa_account_id']) ? wa_account($ws, (int)$page['wa_account_id']) : wa_account($ws);
    if (!$acct) return null;
    $conv = get_conversation($ws, (int)$acct['id'], $contactId);
    q("UPDATE conversations SET last_message_at = COALESCE(last_message_at, NOW()), last_preview = COALESCE(last_preview, ?),
        ad_source_type = COALESCE(ad_source_type, 'landing_page'), ad_source_id = COALESCE(ad_source_id, ?), ad_headline = COALESCE(ad_headline, ?),
        ad_source_url = COALESCE(ad_source_url, ?) WHERE id = ?",
        ['Filled landing page: ' . mb_substr($page['title'], 0, 100), 'lp:' . $page['id'], mb_substr($page['title'], 0, 255), lp_url($page), $conv['id']]);

    $tplId = (int)$d['auto_template_id'];
    if (!$optIn || !$tplId) { q('UPDATE lp_submissions SET wa_status = ? WHERE id = ?', [$optIn ? 'none' : 'no_optin', $subId]); return null; }

    $tpl = row("SELECT * FROM templates WHERE id = ? AND wa_account_id = ? AND status = 'APPROVED'", [$tplId, $acct['id']]);
    if (!$tpl) { q('UPDATE lp_submissions SET wa_status = ?, wa_error = ? WHERE id = ?', ['failed', 'Template not approved or removed', $subId]); return null; }

    $first = explode(' ', $name)[0] ?: $name;
    $repl = ['{name}' => $first, '{full_name}' => $name, '{city}' => $city ?: '-', '{page}' => $page['title'], '{brand}' => $d['brand_name']];
    $extra = array_values(array_filter(array_map('trim', explode('|', (string)$d['auto_params'])), fn($x) => $x !== ''));
    $params = [];
    for ($i = 0; $i < (int)$tpl['param_count']; $i++) {
        $raw = $i === 0 ? ($extra[0] ?? '{name}') : ($extra[$i] ?? '-');
        $params[] = mb_substr(strtr($raw, $repl), 0, 200) ?: '-';
    }
    $res = graph_for($acct)->sendTemplate($acct['phone_number_id'], $phone, template_payload($tpl, $params));
    log_outbound($conv, 'template', fill_params((string)$tpl['body_text'], $params), $res['data']['messages'][0]['id'] ?? null, $res['error'], null, ['template' => $tpl['name'], 'landing_page' => $page['id']]);
    q('UPDATE lp_submissions SET wa_status = ?, wa_error = ? WHERE id = ?', [$res['ok'] ? 'sent' : 'failed', $res['ok'] ? null : mb_substr((string)$res['error'], 0, 500), $subId]);
    return null;
}

/** Full HTML for a published page. $state: 'form' | 'thanks'. */
function lp_render(array $page, array $d, string $state = 'form', ?string $error = null, bool $preview = false): void
{
    $tpl = isset(lp_templates()[$page['template']]) ? $page['template'] : 'split';
    if ($tpl === 'full') { lp_render_full($page, $d, $state, $error, $preview); return; }
    $color = lp_safe_color((string)$d['color']);
    $logo = lp_safe_url((string)$d['logo_url']);
    $hero = lp_safe_url((string)$d['hero_image']);
    $bullets = array_values(array_filter(array_map('trim', explode("\n", (string)$d['bullets']))));
    $num = lp_business_number($page);
    $waHref = $num !== '' ? 'https://wa.me/' . $num . '?text=' . rawurlencode((string)$d['wa_text']) : '';
    $self = '/p/' . $page['slug'];
    $title = $d['seo_title'] !== '' ? $d['seo_title'] : $page['title'] . ' | ' . $d['brand_name'];
    $desc = $d['seo_desc'] !== '' ? $d['seo_desc'] : (string)$d['subheadline'];
    $pixel = preg_match('/^\d{6,20}$/', (string)$d['pixel_id']) ? (string)$d['pixel_id'] : '';
    $ga = preg_match('/^G-[A-Z0-9]{4,20}$/i', (string)$d['ga_id']) ? strtoupper((string)$d['ga_id']) : '';
    $track = !$preview;
    $utmFields = '';
    foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'fbclid', 'gclid'] as $k) {
        if (!empty($_GET[$k])) $utmFields .= '<input type="hidden" name="' . $k . '" value="' . h(mb_substr((string)$_GET[$k], 0, 150)) . '">';
    }
    $initial = mb_strtoupper(mb_substr((string)$d['brand_name'], 0, 1));
    ?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h($title) ?></title>
<meta name="description" content="<?= h(mb_substr($desc, 0, 160)) ?>">
<meta property="og:title" content="<?= h($title) ?>"><meta property="og:description" content="<?= h(mb_substr($desc, 0, 200)) ?>">
<?php if ($hero): ?><meta property="og:image" content="<?= h(str_starts_with($hero, '/') ? rtrim((string)cfg('base_url', ''), '/') . $hero : $hero) ?>"><?php endif; ?>
<?php if ($preview || $page['status'] !== 'published'): ?><meta name="robots" content="noindex"><?php endif; ?>
<style>
:root{--c:<?= $color ?>;--ink:#14212b;--muted:#5d6b75;--line:#e1e7ec}
*{box-sizing:border-box}body{margin:0;font:16px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Noto Sans",Arial,sans-serif;color:var(--ink);background:#f6f8fa}
img{max-width:100%;display:block}a{color:var(--c)}
.top{background:#fff;border-bottom:1px solid var(--line)}.top-in{max-width:1080px;margin:0 auto;padding:14px 20px;display:flex;align-items:center;gap:10px;font-weight:700;font-size:18px}
.top img{height:36px;width:auto}.ini{width:34px;height:34px;border-radius:9px;background:var(--c);color:#fff;display:grid;place-items:center}
.wrap{max-width:1080px;margin:0 auto;padding:40px 20px 56px}
h1{font-size:clamp(30px,4.6vw,46px);line-height:1.1;margin:0 0 14px;letter-spacing:-.02em}
.sub{font-size:18px;color:var(--muted);margin:0 0 22px;max-width:56ch}
ul.b{list-style:none;padding:0;margin:0 0 24px}ul.b li{padding-left:30px;position:relative;margin-bottom:10px}
ul.b li::before{content:"";position:absolute;left:0;top:4px;width:18px;height:18px;border-radius:50%;background:var(--c);opacity:.15}
ul.b li::after{content:"";position:absolute;left:5px;top:9px;width:8px;height:4px;border-left:2px solid var(--c);border-bottom:2px solid var(--c);transform:rotate(-45deg)}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:24px;box-shadow:0 18px 40px -28px rgba(20,33,43,.45)}
.card h2{margin:0 0 14px;font-size:21px}
label{display:block;font-size:14px;font-weight:600;margin-bottom:12px;color:#33424d}
input,textarea{display:block;width:100%;margin-top:5px;font:inherit;padding:12px;border:1.5px solid var(--line);border-radius:10px;background:#fff}
input:focus,textarea:focus{outline:none;border-color:var(--c);box-shadow:0 0 0 3px color-mix(in srgb,var(--c) 18%,transparent)}
.chk{display:flex;gap:10px;font-weight:400;font-size:13.5px;color:var(--muted)}.chk input{width:auto;margin:3px 0 0}
.btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;border:0;border-radius:999px;background:var(--c);color:#fff;font-family:inherit;font-weight:600;font-size:17px;line-height:1;padding:16px 20px;cursor:pointer;text-decoration:none}
.btn:hover{filter:brightness(.92)}.btn.wa{background:#25D366;color:#073b1d}
.err{background:#fdecec;color:#8a1f1f;border-radius:10px;padding:10px 12px;margin-bottom:12px;font-size:14px}
.quote{margin:26px 0 0;padding:16px 18px;border-left:4px solid var(--c);background:#fff;border-radius:0 12px 12px 0}
.quote p{margin:0 0 6px;font-size:16.5px}.quote small{color:var(--muted)}
.hp{position:absolute;left:-5000px}
.hero-img{border-radius:16px;overflow:hidden;margin-bottom:26px;aspect-ratio:16/9;background:#e9eef2}.hero-img img{width:100%;height:100%;object-fit:cover}
.split{display:grid;grid-template-columns:1.1fr .9fr;gap:40px;align-items:start}
.stacked{max-width:720px;margin:0 auto}.stacked .card{margin-top:8px}
.wa-only{max-width:620px;margin:0 auto;text-align:center}.wa-only ul.b{display:inline-block;text-align:left}.wa-only .sub{margin-inline:auto}
.thanks{max-width:560px;margin:30px auto;text-align:center}.thanks .tick{width:64px;height:64px;border-radius:50%;background:var(--c);color:#fff;display:grid;place-items:center;font-size:32px;margin:0 auto 18px}
.foot{text-align:center;color:var(--muted);font-size:12.5px;padding:0 20px 30px}.foot a{color:var(--muted)}
.pv{background:#fff8e1;color:#6b4e00;text-align:center;font-size:13px;padding:6px}
@media(max-width:820px){.split{grid-template-columns:1fr;gap:24px}.wrap{padding-top:26px}}
</style>
<?php if ($track && $pixel): ?>
<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init','<?= $pixel ?>');fbq('track','PageView');<?= $state === 'thanks' ? "fbq('track','Lead');" : '' ?></script>
<?php endif; ?>
<?php if ($track && $ga): ?>
<script async src="https://www.googletagmanager.com/gtag/js?id=<?= $ga ?>"></script>
<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag('js',new Date());gtag('config','<?= $ga ?>');<?= $state === 'thanks' ? "gtag('event','generate_lead');" : '' ?></script>
<?php endif; ?>
</head><body>
<?php if ($preview): ?><div class="pv">Preview<?= $page['status'] !== 'published' ? ' · this page is a draft and is not public yet' : '' ?></div><?php endif; ?>
<header class="top"><div class="top-in"><?= $logo ? '<img src="' . h($logo) . '" alt="' . h($d['brand_name']) . '">' : '<span class="ini">' . h($initial) . '</span><span>' . h($d['brand_name']) . '</span>' ?></div></header>
<div class="wrap">
<?php if ($state === 'thanks'): ?>
  <div class="thanks">
    <div class="tick" aria-hidden="true">✓</div>
    <h1 style="font-size:30px"><?= h($d['thanks_title']) ?></h1>
    <p class="sub" style="margin-inline:auto"><?= nl2br(h($d['thanks_text'])) ?></p>
    <?php if ($d['wa_button'] && $waHref): ?><a class="btn wa" href="<?= h($waHref) ?>">Chat with us on WhatsApp</a><?php endif; ?>
  </div>
<?php else:
    $form = function () use ($d, $self, $error, $utmFields, $page, $preview) { ?>
    <form class="card" method="post" action="<?= h($self) ?>">
      <?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
      <input type="hidden" name="_t" value="<?= h(lp_form_token($page['slug'])) ?>"><?= $utmFields ?>
      <div class="hp" aria-hidden="true"><label>Company website<input name="website" tabindex="-1" autocomplete="off"></label></div>
      <label>Your name<input name="name" required autocomplete="name" maxlength="150" value="<?= h($_POST['name'] ?? '') ?>"></label>
      <label>WhatsApp number<input name="phone" required inputmode="tel" autocomplete="tel" maxlength="20" placeholder="98765 43210" value="<?= h($_POST['phone'] ?? '') ?>"></label>
      <?php if ($d['field_email']): ?><label>Email<input name="email" type="email" autocomplete="email" maxlength="190" value="<?= h($_POST['email'] ?? '') ?>"></label><?php endif; ?>
      <?php if ($d['field_city']): ?><label>City<input name="city" autocomplete="address-level2" maxlength="100" value="<?= h($_POST['city'] ?? '') ?>"></label><?php endif; ?>
      <?php if ($d['field_message']): ?><label>Message<textarea name="message" rows="3" maxlength="1000"><?= h($_POST['message'] ?? '') ?></textarea></label><?php endif; ?>
      <label class="chk"><input type="checkbox" name="consent" value="1"<?= !empty($_POST["consent"]) ? " checked" : "" ?>> <span><?= h($d['consent_text']) ?></span></label>
      <button class="btn"<?= $preview ? ' type="button"' : '' ?>><?= h($d['cta_text']) ?></button>
    </form>
<?php };
    $copy = function () use ($d, $bullets) { ?>
    <h1><?= h($d['headline']) ?></h1>
    <?php if ($d['subheadline'] !== ''): ?><p class="sub"><?= nl2br(h($d['subheadline'])) ?></p><?php endif; ?>
    <?php if ($bullets): ?><ul class="b"><?php foreach ($bullets as $b): ?><li><?= h($b) ?></li><?php endforeach; ?></ul><?php endif; ?>
<?php };
    $quote = function () use ($d) { if ($d['testimonial'] !== ''): ?>
    <blockquote class="quote"><p>“<?= h($d['testimonial']) ?>”</p><?php if ($d['testimonial_by'] !== ''): ?><small><?= h($d['testimonial_by']) ?></small><?php endif; ?></blockquote>
<?php endif; };
    if ($tpl === 'split'): ?>
  <div class="split">
    <div><?php $copy(); if ($hero): ?><div class="hero-img"><img src="<?= h($hero) ?>" alt=""></div><?php endif; $quote(); ?></div>
    <div><?php $form(); ?></div>
  </div>
<?php elseif ($tpl === 'stacked'): ?>
  <div class="stacked">
    <?php if ($hero): ?><div class="hero-img"><img src="<?= h($hero) ?>" alt=""></div><?php endif; ?>
    <?php $copy(); $form(); $quote(); ?>
  </div>
<?php else: ?>
  <div class="wa-only">
    <?php if ($hero): ?><div class="hero-img"><img src="<?= h($hero) ?>" alt=""></div><?php endif; ?>
    <?php $copy(); ?>
    <?php if ($waHref): ?><a class="btn wa" href="<?= $preview ? '#' : h($self . '?go=wa' . (($q = http_build_query(array_intersect_key($_GET, array_flip(['utm_source', 'utm_medium', 'utm_campaign'])))) ? '&' . $q : '')) ?>"><?= h($d['cta_text'] ?: 'Chat on WhatsApp') ?></a>
    <?php else: ?><p class="err">Connect a WhatsApp number in LeadWave to show the chat button.</p><?php endif; ?>
    <?php $quote(); ?>
  </div>
<?php endif; endif; ?>
</div>
<footer class="foot">© <?= date('Y') ?> <?= h($d['brand_name']) ?> · Page by <a href="<?= h(rtrim((string)cfg('base_url', ''), '/')) ?>/?utm_source=lp_footer" rel="nofollow">LeadWave</a></footer>
</body></html>
<?php
}


/** Parse "a | b" lines into arrays of parts. */
function lp_lines(string $text, int $max = 8): array
{
    $out = [];
    foreach (preg_split('/\r?\n/', $text) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $out[] = array_map('trim', explode('|', $line, 3));
        if (count($out) >= $max) break;
    }
    return $out;
}

function lp_tracking(array $d, string $state, bool $preview): string
{
    if ($preview) return '';
    $html = '';
    $pixel = preg_match('/^\d{6,20}$/', (string)$d['pixel_id']) ? (string)$d['pixel_id'] : '';
    $ga = preg_match('/^G-[A-Z0-9]{4,20}$/i', (string)$d['ga_id']) ? strtoupper((string)$d['ga_id']) : '';
    if ($pixel) $html .= "<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init','$pixel');fbq('track','PageView');" . ($state === 'thanks' ? "fbq('track','Lead');" : '') . "</script>\n";
    if ($ga) $html .= "<script async src=\"https://www.googletagmanager.com/gtag/js?id=$ga\"></script><script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag('js',new Date());gtag('config','$ga');" . ($state === 'thanks' ? "gtag('event','generate_lead');" : '') . "</script>\n";
    return $html;
}

/** The "Complete lead page" template: a full conversion page in one scroll. */
function lp_render_full(array $page, array $d, string $state, ?string $error, bool $preview): void
{
    $color = lp_safe_color((string)$d['color']);
    $logo = lp_safe_url((string)$d['logo_url']);
    $hero = lp_safe_url((string)$d['hero_image']);
    $bullets = array_values(array_filter(array_map('trim', explode("\n", (string)$d['bullets']))));
    $stats = lp_lines((string)$d['stats'], 4);
    $benefits = lp_lines((string)$d['benefits'], 6);
    $steps = lp_lines((string)$d['steps'], 4);
    $reviews = lp_lines((string)$d['reviews'], 3);
    if (!$reviews && $d['testimonial'] !== '') $reviews = [[$d['testimonial'], $d['testimonial_by']]];
    $faqs = lp_lines((string)$d['faqs'], 8);
    $num = lp_business_number($page);
    $waHref = $num !== '' ? 'https://wa.me/' . $num . '?text=' . rawurlencode((string)$d['wa_text']) : '';
    $self = '/p/' . $page['slug'];
    $title = $d['seo_title'] !== '' ? $d['seo_title'] : $page['title'] . ' | ' . $d['brand_name'];
    $desc = $d['seo_desc'] !== '' ? $d['seo_desc'] : (string)$d['subheadline'];
    $privacy = lp_safe_url((string)$d['privacy_url']);
    $utmFields = '';
    foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'fbclid', 'gclid'] as $k) {
        if (!empty($_GET[$k])) $utmFields .= '<input type="hidden" name="' . $k . '" value="' . h(mb_substr((string)$_GET[$k], 0, 150)) . '">';
    }
    $initial = mb_strtoupper(mb_substr((string)$d['brand_name'], 0, 1));
    $isWaLink = fn() => $waHref !== '' && !$preview;
    ?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h($title) ?></title>
<meta name="description" content="<?= h(mb_substr($desc, 0, 160)) ?>">
<meta property="og:title" content="<?= h($title) ?>"><meta property="og:description" content="<?= h(mb_substr($desc, 0, 200)) ?>">
<?php if ($hero): ?><meta property="og:image" content="<?= h(str_starts_with($hero, '/') ? rtrim((string)cfg('base_url', ''), '/') . $hero : $hero) ?>"><?php endif; ?>
<?php if ($preview || $page['status'] !== 'published' || !empty($d['demo'])): ?><meta name="robots" content="noindex"><?php endif; ?>
<style>
:root{--c:<?= $color ?>;--ink:#13202a;--ink2:#3a4a55;--muted:#62717b;--line:#e2e8ec;--soft:color-mix(in srgb,var(--c) 7%,#fff);--deep:color-mix(in srgb,var(--c) 70%,#0b141a)}
*{box-sizing:border-box}html{scroll-behavior:smooth}
body{margin:0;font:16.5px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Noto Sans",Arial,sans-serif;color:var(--ink);background:#fff;padding-bottom:0}
img{max-width:100%;display:block}a{color:var(--c)}
.w{max-width:1120px;margin:0 auto;padding:0 20px}
h1,h2,h3{line-height:1.15;letter-spacing:-.015em;margin:0}
h1{font-size:clamp(32px,4.8vw,52px);font-weight:800}
h2{font-size:clamp(26px,3.2vw,36px);font-weight:800;margin-bottom:12px}
h3{font-size:19px;font-weight:700;margin-bottom:6px}
.demo{background:#fff4cf;color:#5c4400;text-align:center;font-size:13.5px;padding:7px 12px}
.top{position:sticky;top:0;z-index:5;background:rgba(255,255,255,.96);backdrop-filter:blur(6px);border-bottom:1px solid var(--line)}
.top .w{display:flex;align-items:center;justify-content:space-between;height:64px;gap:12px}
.brand{display:flex;align-items:center;gap:10px;font-weight:800;font-size:18px;color:var(--ink);text-decoration:none}
.brand img{height:38px;width:auto}.ini{width:36px;height:36px;border-radius:10px;background:var(--c);color:#fff;display:grid;place-items:center}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;border:0;border-radius:999px;background:var(--c);color:#fff;font-family:inherit;font-weight:700;font-size:16.5px;line-height:1;padding:16px 24px;cursor:pointer;text-decoration:none;transition:filter .15s}
.btn:hover{filter:brightness(.92);color:#fff}.btn.wa{background:#25D366;color:#063a1c}.btn.wa:hover{color:#063a1c}
.btn.sm{padding:11px 16px;font-size:14.5px}.btn.full{width:100%}.btn.line{background:transparent;border:2px solid currentColor;color:#fff}
.hero{background:linear-gradient(180deg,var(--soft),#fff);padding:48px 0 56px}
.hero .w{display:grid;grid-template-columns:1.1fr .9fr;gap:44px;align-items:start}
.note{display:inline-block;background:#fff;border:1px solid var(--line);color:var(--deep);font-weight:600;font-size:14px;padding:6px 12px;border-radius:999px;margin-bottom:18px}
.sub{font-size:19px;color:var(--ink2);margin:16px 0 22px;max-width:54ch}
ul.b{list-style:none;padding:0;margin:0 0 24px}ul.b li{padding-left:32px;position:relative;margin-bottom:10px;font-weight:500}
ul.b li::before{content:"";position:absolute;left:0;top:3px;width:21px;height:21px;border-radius:50%;background:var(--c)}
ul.b li::after{content:"";position:absolute;left:6px;top:9px;width:9px;height:5px;border-left:2.5px solid #fff;border-bottom:2.5px solid #fff;transform:rotate(-45deg)}
.hero-img{border-radius:18px;overflow:hidden;aspect-ratio:16/9;background:#eef2f4}.hero-img img{width:100%;height:100%;object-fit:cover}
.card{background:#fff;border:1px solid var(--line);border-radius:18px;padding:24px;box-shadow:0 24px 50px -30px rgba(19,32,42,.45);scroll-margin-top:84px}
.card h2{font-size:22px;margin-bottom:4px}.card .lead{color:var(--muted);font-size:15px;margin:0 0 16px}
label{display:block;font-size:14px;font-weight:600;margin-bottom:12px;color:var(--ink2)}
input,textarea{display:block;width:100%;margin-top:5px;font:inherit;padding:13px;border:1.5px solid var(--line);border-radius:11px;background:#fff;color:var(--ink)}
input:focus,textarea:focus{outline:none;border-color:var(--c);box-shadow:0 0 0 3px color-mix(in srgb,var(--c) 18%,transparent)}
.chk{display:flex;gap:10px;font-weight:400;font-size:13.5px;color:var(--muted)}.chk input{width:auto;margin:3px 0 0;accent-color:var(--c)}
.safe{display:flex;align-items:center;gap:6px;justify-content:center;color:var(--muted);font-size:13px;margin:12px 0 0}
.err{background:#fdecec;color:#8a1f1f;border-radius:10px;padding:10px 12px;margin-bottom:12px;font-size:14px}
.hp{position:absolute;left:-5000px}
.stats{border-top:1px solid var(--line);border-bottom:1px solid var(--line);background:#fff}
.stats .w{display:grid;grid-template-columns:repeat(4,1fr);gap:20px;padding-top:26px;padding-bottom:26px}
.stats b{display:block;font-size:clamp(24px,3vw,32px);font-weight:800;color:var(--deep);line-height:1.1}
.stats span{color:var(--muted);font-size:14.5px}
.sec{padding:72px 0}.sec.soft{background:var(--soft)}
.sec .intro{max-width:640px;margin-bottom:34px}
.grid3{display:grid;grid-template-columns:repeat(3,1fr);gap:22px}
.ben{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px}
.ben i{display:block;width:40px;height:40px;border-radius:12px;background:var(--soft);margin-bottom:14px;position:relative}
.ben i::after{content:"";position:absolute;left:13px;top:12px;width:12px;height:7px;border-left:3px solid var(--c);border-bottom:3px solid var(--c);transform:rotate(-45deg)}
.ben p,.step p{color:var(--ink2);margin:0;font-size:15.5px}
.steps{display:grid;grid-template-columns:repeat(3,1fr);gap:22px;counter-reset:s;list-style:none;padding:0;margin:0}
.step{counter-increment:s;padding-top:16px;border-top:3px solid var(--c)}
.step::before{content:counter(s);display:block;font-size:34px;font-weight:800;color:var(--c);line-height:1;margin-bottom:10px}
.rev{background:#fff;border-radius:16px;padding:22px;border:1px solid var(--line);margin:0}
.rev .stars{color:#f2a900;letter-spacing:2px;font-size:15px;margin-bottom:8px}
.rev p{margin:0 0 12px;font-size:16px}.rev footer{color:var(--muted);font-size:14px;font-weight:600}
.faq{max-width:780px}
.faq details{border-bottom:1px solid var(--line);padding:16px 0}
.faq summary{cursor:pointer;font-weight:700;font-size:17px;list-style:none;display:flex;justify-content:space-between;gap:16px}
.faq summary::-webkit-details-marker{display:none}.faq summary::after{content:"+";color:var(--c);font-size:24px;line-height:1}
.faq details[open] summary::after{content:"–"}.faq p{color:var(--ink2);margin:10px 0 0}
.final{background:var(--deep);color:#fff;text-align:center;padding:64px 0}
.final h2{color:#fff}.final p{color:rgba(255,255,255,.85);font-size:18px;margin:0 auto 24px;max-width:52ch}
.final .acts{display:flex;gap:12px;justify-content:center;flex-wrap:wrap}
.foot{background:#0f181e;color:#a9b6bd;font-size:13.5px;padding:26px 0 90px}
.foot .w{display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap}.foot a{color:#d5dee2}
.mbar{display:none}
.thanks{max-width:560px;margin:60px auto;text-align:center;padding:0 20px}
.tick{width:68px;height:68px;border-radius:50%;background:var(--c);color:#fff;display:grid;place-items:center;font-size:34px;margin:0 auto 18px}
.pv{background:#fff8e1;color:#6b4e00;text-align:center;font-size:13px;padding:6px}
@media(max-width:900px){.hero .w{grid-template-columns:1fr;gap:26px}.grid3,.steps{grid-template-columns:1fr}.stats .w{grid-template-columns:1fr 1fr}.top .btn.wa{display:none}}
@media(max-width:700px){
  .mbar{display:flex;gap:8px;position:fixed;left:0;right:0;bottom:0;z-index:6;background:#fff;border-top:1px solid var(--line);padding:10px 12px calc(10px + env(safe-area-inset-bottom))}
  .mbar .btn{flex:1;padding:14px 10px;font-size:15px}
  .sec{padding:56px 0}.hero{padding:28px 0 40px}
}
@media (prefers-reduced-motion:reduce){html{scroll-behavior:auto}}
</style>
<?= lp_tracking($d, $state, $preview) ?>
</head><body>
<?php if ($preview): ?><div class="pv">Preview<?= $page['status'] !== 'published' ? ' · this page is a draft and is not public yet' : '' ?></div><?php endif; ?>
<?php if (!empty($d['demo'])): ?><div class="demo">Sample page made with LeadWave. The business, numbers and reviews are examples.</div><?php endif; ?>
<header class="top"><div class="w">
  <a class="brand" href="<?= h($self) ?>"><?= $logo ? '<img src="' . h($logo) . '" alt="' . h($d['brand_name']) . '">' : '<span class="ini">' . h($initial) . '</span><span>' . h($d['brand_name']) . '</span>' ?></a>
  <?php if ($waHref): ?><a class="btn wa sm" href="<?= $preview ? '#' : h($waHref) ?>">Chat on WhatsApp</a><?php endif; ?>
</div></header>

<?php if ($state === 'thanks'): ?>
  <div class="thanks">
    <div class="tick" aria-hidden="true">✓</div>
    <h1 style="font-size:32px"><?= h($d['thanks_title']) ?></h1>
    <p class="sub" style="margin-inline:auto"><?= nl2br(h($d['thanks_text'])) ?></p>
    <?php if ($d['wa_button'] && $waHref): ?><a class="btn wa" href="<?= h($waHref) ?>">Chat with us on WhatsApp</a><?php endif; ?>
  </div>
<?php else: ?>
<section class="hero"><div class="w">
  <div>
    <?php if ($d['offer_note'] !== ''): ?><span class="note"><?= h($d['offer_note']) ?></span><?php endif; ?>
    <h1><?= h($d['headline']) ?></h1>
    <?php if ($d['subheadline'] !== ''): ?><p class="sub"><?= nl2br(h($d['subheadline'])) ?></p><?php endif; ?>
    <?php if ($bullets): ?><ul class="b"><?php foreach ($bullets as $b): ?><li><?= h($b) ?></li><?php endforeach; ?></ul><?php endif; ?>
    <?php if ($hero): ?><div class="hero-img"><img src="<?= h($hero) ?>" alt="" fetchpriority="high"></div><?php endif; ?>
  </div>
  <form class="card" id="form" method="post" action="<?= h($self) ?>">
    <h2><?= h($d['cta_text']) ?></h2>
    <p class="lead">Takes 20 seconds. We'll message you on WhatsApp.</p>
    <?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
    <input type="hidden" name="_t" value="<?= h(lp_form_token($page['slug'])) ?>"><?= $utmFields ?>
    <div class="hp" aria-hidden="true"><label>Company website<input name="website" tabindex="-1" autocomplete="off"></label></div>
    <label>Your name<input name="name" required autocomplete="name" maxlength="150" value="<?= h($_POST['name'] ?? '') ?>"></label>
    <label>WhatsApp number<input name="phone" required inputmode="tel" autocomplete="tel" maxlength="20" placeholder="98765 43210" value="<?= h($_POST['phone'] ?? '') ?>"></label>
    <?php if ($d['field_email']): ?><label>Email<input name="email" type="email" autocomplete="email" maxlength="190" value="<?= h($_POST['email'] ?? '') ?>"></label><?php endif; ?>
    <?php if ($d['field_city']): ?><label>City<input name="city" autocomplete="address-level2" maxlength="100" value="<?= h($_POST['city'] ?? '') ?>"></label><?php endif; ?>
    <?php if ($d['field_message']): ?><label>What do you need help with?<textarea name="message" rows="3" maxlength="1000"><?= h($_POST['message'] ?? '') ?></textarea></label><?php endif; ?>
    <label class="chk"><input type="checkbox" name="consent" value="1"<?= !empty($_POST['consent']) ? ' checked' : '' ?>> <span><?= h($d['consent_text']) ?></span></label>
    <button class="btn full"<?= $preview ? ' type="button"' : '' ?>><?= h($d['cta_text']) ?></button>
    <p class="safe">🔒 Your details are safe and never shared.</p>
  </form>
</div></section>

<?php if ($stats): ?>
<section class="stats" aria-label="Highlights"><div class="w">
  <?php foreach ($stats as $st): ?><div><b><?= h($st[0]) ?></b><span><?= h($st[1] ?? '') ?></span></div><?php endforeach; ?>
</div></section>
<?php endif; ?>

<?php if ($benefits): ?>
<section class="sec"><div class="w">
  <div class="intro"><h2><?= h($d['benefits_title']) ?></h2></div>
  <div class="grid3"><?php foreach ($benefits as $bn): ?><div class="ben"><i aria-hidden="true"></i><h3><?= h($bn[0]) ?></h3><?php if (!empty($bn[1])): ?><p><?= h($bn[1]) ?></p><?php endif; ?></div><?php endforeach; ?></div>
</div></section>
<?php endif; ?>

<?php if ($steps): ?>
<section class="sec soft"><div class="w">
  <div class="intro"><h2><?= h($d['steps_title']) ?></h2></div>
  <ol class="steps"><?php foreach ($steps as $sp): ?><li class="step"><h3><?= h($sp[0]) ?></h3><?php if (!empty($sp[1])): ?><p><?= h($sp[1]) ?></p><?php endif; ?></li><?php endforeach; ?></ol>
</div></section>
<?php endif; ?>

<?php if ($reviews): ?>
<section class="sec"><div class="w">
  <div class="intro"><h2><?= h($d['reviews_title']) ?></h2></div>
  <div class="grid3"><?php foreach ($reviews as $rv): ?><blockquote class="rev"><div class="stars" aria-label="5 out of 5">★★★★★</div><p>“<?= h($rv[0]) ?>”</p><?php if (!empty($rv[1])): ?><footer><?= h($rv[1]) ?></footer><?php endif; ?></blockquote><?php endforeach; ?></div>
</div></section>
<?php endif; ?>

<?php if ($faqs): ?>
<section class="sec soft"><div class="w">
  <div class="intro"><h2><?= h($d['faq_title']) ?></h2></div>
  <div class="faq"><?php foreach ($faqs as $fq): ?><details><summary><?= h($fq[0]) ?></summary><?php if (!empty($fq[1])): ?><p><?= h($fq[1]) ?></p><?php endif; ?></details><?php endforeach; ?></div>
</div></section>
<?php endif; ?>

<section class="final"><div class="w">
  <h2><?= h($d['final_title']) ?></h2>
  <p><?= h($d['final_text']) ?></p>
  <div class="acts"><a class="btn" href="#form" style="background:#fff;color:var(--deep)"><?= h($d['cta_text']) ?></a>
  <?php if ($waHref): ?><a class="btn wa" href="<?= $preview ? '#' : h($waHref) ?>">Chat on WhatsApp</a><?php endif; ?></div>
</div></section>
<?php endif; ?>

<footer class="foot"><div class="w">
  <span>© <?= date('Y') ?> <?= h($d['brand_name']) ?><?= $d['address'] !== '' ? ' · ' . h($d['address']) : '' ?></span>
  <span><?= $privacy ? '<a href="' . h($privacy) . '" rel="noopener">Privacy policy</a> · ' : '' ?>Page by <a href="<?= h(rtrim((string)cfg('base_url', ''), '/')) ?>/?utm_source=lp_footer" rel="nofollow">LeadWave</a></span>
</div></footer>
<?php if ($state !== 'thanks'): ?>
<div class="mbar"><a class="btn" href="#form"><?= h(mb_strlen((string)$d['cta_text']) <= 16 ? $d['cta_text'] : 'Book now') ?></a><?php if ($waHref): ?><a class="btn wa" href="<?= $preview ? '#' : h($waHref) ?>">WhatsApp</a><?php endif; ?></div>
<?php endif; ?>
</body></html>
<?php
}

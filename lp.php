<?php
declare(strict_types=1);
/* Public landing pages: /p/{slug} */
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/lp.php';

$slug = strtolower((string)($_GET['slug'] ?? ''));
$page = preg_match('/^[a-z0-9][a-z0-9-]{1,60}$/', $slug) ? row('SELECT * FROM landing_pages WHERE slug = ?', [$slug]) : null;

// Owners can preview drafts while logged in.
$u = current_user();
$canPreview = $page && $u && ($u['role'] === 'superadmin' || (int)$u['workspace_id'] === (int)$page['workspace_id']);
$preview = $canPreview && !empty($_GET['preview']);

$ws = $page ? row('SELECT * FROM workspaces WHERE id = ?', [$page['workspace_id']]) : null;
$live = $page && $page['status'] === 'published' && ($ws['status'] ?? '') === 'active' && !trial_expired($ws);

if (!$page || (!$live && !$preview)) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

$d = lp_data($page);
header('X-Frame-Options: SAMEORIGIN');

// WhatsApp-direct template: count the click, then open WhatsApp.
if (($_GET['go'] ?? '') === 'wa' && !$preview) {
    $num = lp_business_number($page);
    if ($num !== '') {
        q('UPDATE landing_pages SET submissions = submissions + 1 WHERE id = ?', [$page['id']]);
        redirect('https://wa.me/' . $num . '?text=' . rawurlencode((string)$d['wa_text']));
    }
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$preview && $page['template'] !== 'whatsapp') {
    if (trim((string)($_POST['website'] ?? '')) !== '' || !lp_form_token_ok($page['slug'], (string)($_POST['_t'] ?? ''))) {
        // Likely a bot (or the page sat open for over a day): show the thank-you page without saving.
        if (trim((string)($_POST['website'] ?? '')) !== '') redirect('/p/' . $page['slug'] . '?thanks=1');
        $error = 'Please submit the form again.';
    } else {
        try {
            $error = lp_handle_submit($page, $d, $_POST);
        } catch (Throwable $e) {
            error_log('LeadWave LP submit: ' . $e->getMessage());
            $error = 'Something went wrong saving your details. Please try again.';
        }
        if ($error === null) redirect('/p/' . $page['slug'] . '?thanks=1');
    }
}

$thanks = !empty($_GET['thanks']);
if (!$preview && !$thanks && $_SERVER['REQUEST_METHOD'] === 'GET' && !preg_match('/bot|crawl|spider|facebookexternalhit|preview/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''))) {
    q('UPDATE landing_pages SET views = views + 1 WHERE id = ?', [$page['id']]);
}

lp_render($page, $d, $thanks ? 'thanks' : 'form', $error, $preview);

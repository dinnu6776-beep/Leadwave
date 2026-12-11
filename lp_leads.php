<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require __DIR__ . '/lib/lp.php';
require_login();
$wsId = require_ws();

$page = row('SELECT * FROM landing_pages WHERE id = ? AND workspace_id = ?', [(int)($_GET['id'] ?? 0), $wsId]);
if (!$page) { flash('Landing page not found.', 'err'); redirect('landing_pages.php'); }

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $page['slug'] . '-leads-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date', 'Name', 'WhatsApp', 'Email', 'City', 'Message', 'Opted in', 'UTM source', 'UTM medium', 'UTM campaign', 'Auto message']);
    $cursor = PHP_INT_MAX;
    do {
        $batch = rows('SELECT * FROM lp_submissions WHERE landing_page_id = ? AND id < ? ORDER BY id DESC LIMIT 500', [$page['id'], $cursor]);
        foreach ($batch as $s) {
            $cursor = (int)$s['id'];
            $f = json_decode((string)$s['fields'], true) ?: [];
            $u = json_decode((string)$s['utm'], true) ?: [];
            fputcsv($out, [
                $s['created_at'], csv_safe($s['name']), '+' . preg_replace('/\D+/', '', (string)$s['phone']), csv_safe($s['email']),
                csv_safe($f['city'] ?? ''), csv_safe($f['message'] ?? ''), $s['opted_in'] ? 'Yes' : 'No',
                csv_safe($u['utm_source'] ?? ''), csv_safe($u['utm_medium'] ?? ''), csv_safe($u['utm_campaign'] ?? ''), $s['wa_status'],
            ]);
        }
    } while (count($batch) === 500);
    exit;
}

$subs = rows('SELECT s.*, c.id AS cid, (SELECT cv.id FROM conversations cv WHERE cv.contact_id = s.contact_id ORDER BY cv.id LIMIT 1) AS conv_id
    FROM lp_submissions s LEFT JOIN contacts c ON c.id = s.contact_id WHERE s.landing_page_id = ? ORDER BY s.id DESC LIMIT 1000', [$page['id']]);

$waLabel = ['sent' => 'Sent', 'failed' => 'Failed', 'none' => 'Off', 'no_optin' => 'No opt-in'];
layout_start('Leads: ' . $page['title'], 'landing_pages');
?>
<div class="toolbar">
  <span><a href="lp_edit.php?id=<?= $page['id'] ?>" class="muted">Back to page editor</a> · <?= number_format((int)$page['views']) ?> visits · <?= number_format((int)$page['submissions']) ?> leads</span>
  <a class="btn" href="?id=<?= $page['id'] ?>&amp;export=csv">Export CSV</a>
</div>
<div class="card nopad">
<table class="tbl">
  <tr><th>When</th><th>Lead</th><th>Details</th><th>Source</th><th>Opt-in</th><th>Auto message</th><th></th></tr>
  <?php if (!$subs): ?><tr><td colspan="7" class="muted pad">No leads yet. Share <a href="<?= h(lp_url($page)) ?>" target="_blank"><?= h(lp_url($page)) ?></a> in your ads or bio to start collecting them.</td></tr><?php endif; ?>
  <?php foreach ($subs as $s): $f = json_decode((string)$s['fields'], true) ?: []; $u = json_decode((string)$s['utm'], true) ?: []; ?>
  <tr>
    <td class="small"><?= h(date('d M, H:i', strtotime($s['created_at']))) ?></td>
    <td><b><?= h($s['name']) ?></b><div class="small muted">+<?= h($s['phone']) ?><?= $s['email'] ? ' · ' . h($s['email']) : '' ?></div></td>
    <td class="small"><?= h($f['city'] ?? '') ?><?= !empty($f['message']) ? '<div class="muted">' . h(mb_substr($f['message'], 0, 140)) . '</div>' : '' ?></td>
    <td class="small muted"><?= h(implode(' / ', array_filter([$u['utm_source'] ?? '', $u['utm_medium'] ?? '', $u['utm_campaign'] ?? '']))) ?: 'Direct' ?></td>
    <td><?= $s['opted_in'] ? '<span class="status s-done">Yes</span>' : '<span class="status">No</span>' ?></td>
    <td class="small"><?= h($waLabel[$s['wa_status']] ?? '—') ?><?= $s['wa_error'] ? '<div class="err-t">' . h(mb_substr($s['wa_error'], 0, 120)) . '</div>' : '' ?></td>
    <td><?php if ($s['conv_id']): ?><a class="btn sm" href="inbox.php?c=<?= (int)$s['conv_id'] ?>">Open chat</a><?php endif; ?></td>
  </tr>
  <?php endforeach; ?>
</table>
</div>
<?php layout_end();

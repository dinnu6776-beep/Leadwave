<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
require_login();
$ws = require_ws();
session_write_close();

$where = ['c.workspace_id = :w'];
$p = ['w' => $ws];
if (!empty($_GET['a'])) { $where[] = 'c.wa_account_id = :a'; $p['a'] = (int)$_GET['a']; }
$f = $_GET['f'] ?? 'all';
if ($f === 'unread') $where[] = 'c.unread > 0';
if ($f === 'ads') $where[] = 'c.ad_source_id IS NOT NULL';
if (!empty($_GET['stage']) && isset(LEAD_STAGES[$_GET['stage']])) { $where[] = 'c.lead_stage = :st'; $p['st'] = $_GET['stage']; }
$s = trim((string)($_GET['q'] ?? ''));
if ($s !== '') { $where[] = '(ct.name LIKE :q OR ct.wa_id LIKE :q)'; $p['q'] = '%' . $s . '%'; }

$list = rows('SELECT c.id, c.last_preview, c.last_message_at, c.last_inbound_at, c.unread, c.lead_stage,
    (c.ad_source_id IS NOT NULL) AS from_ad, ct.name, ct.wa_id
    FROM conversations c JOIN contacts ct ON ct.id = c.contact_id
    WHERE ' . implode(' AND ', $where) . ' ORDER BY c.last_message_at DESC LIMIT 200', $p);

foreach ($list as &$r) {
    $r['ago'] = time_ago($r['last_message_at']);
    $r['open'] = window_open($r['last_inbound_at']);
    $r['label'] = $r['name'] ?: '+' . $r['wa_id'];
    unset($r['last_inbound_at']);
}
json_out(['items' => $list, 'unread' => (int)val('SELECT COALESCE(SUM(unread),0) FROM conversations WHERE workspace_id = ?', [$ws])]);

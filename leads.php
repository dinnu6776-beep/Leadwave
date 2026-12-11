<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
$ws = require_ws();

$src = $_GET['src'] ?? 'all';
$where = 'c.workspace_id = ?';
if ($src === 'ads') $where .= ' AND c.ad_source_id IS NOT NULL';
if ($src === 'organic') $where .= ' AND c.ad_source_id IS NULL';

$items = rows("SELECT c.id, c.lead_stage, c.lead_value, c.last_message_at, c.last_preview, c.ad_headline, c.ad_source_id,
    ct.name, ct.wa_id FROM conversations c JOIN contacts ct ON ct.id = c.contact_id
    WHERE $where ORDER BY c.last_message_at DESC LIMIT 600", [$ws]);
$cols = array_fill_keys(array_keys(LEAD_STAGES), []);
foreach ($items as $i) $cols[$i['lead_stage']][] = $i;

layout_start('Leads', 'leads');
?>
<div class="toolbar">
  <div class="seg">
    <a href="?src=all" class="<?= $src === 'all' ? 'on' : '' ?>">All leads</a>
    <a href="?src=ads" class="<?= $src === 'ads' ? 'on' : '' ?>">From Meta ads</a>
    <a href="?src=organic" class="<?= $src === 'organic' ? 'on' : '' ?>">Organic</a>
  </div>
  <span class="muted">Drag a card to change its stage.</span>
</div>
<div class="kanban">
  <?php foreach (LEAD_STAGES as $k => $label):
      $sum = array_sum(array_map(fn($x) => (float)$x['lead_value'], $cols[$k])); ?>
    <div class="kcol" data-stage="<?= $k ?>">
      <div class="khead st-<?= $k ?>"><b><?= $label ?></b><span><?= count($cols[$k]) ?><?= $sum ? ' · ' . inr($sum) : '' ?></span></div>
      <div class="kbody">
        <?php foreach ($cols[$k] as $i): ?>
          <div class="kcard" draggable="true" data-id="<?= $i['id'] ?>">
            <a href="inbox.php?c=<?= $i['id'] ?>"><b><?= h($i['name'] ?: '+' . $i['wa_id']) ?></b></a>
            <?php if ($i['ad_source_id']): ?><span class="tag ad">Ad: <?= h(mb_substr($i['ad_headline'] ?: $i['ad_source_id'], 0, 40)) ?></span><?php endif; ?>
            <small><?= h(mb_substr((string)$i['last_preview'], 0, 70)) ?></small>
            <div class="kfoot"><span><?= time_ago($i['last_message_at']) ?></span><?php if ($i['lead_value']): ?><b><?= inr($i['lead_value']) ?></b><?php endif; ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endforeach; ?>
</div>
<?php layout_end('<script>LW.kanban();</script>');

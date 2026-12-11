<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';
$c = company();
site_start('Data deletion instructions', 'How to delete your data from LeadWave, for businesses and for people who messaged a business using LeadWave.', 'data-deletion');
?>
<section class="phead"><div class="wrap"><h1 class="d2">Data deletion instructions</h1><p class="updated">Effective 17 November 2026.</p></div></section>
<div class="wrap"><article class="prose">
<h2>If your business uses LeadWave</h2>
<ol>
  <li>Log in to your dashboard at <a href="/login">leadswave.digital/login</a>.</li>
  <li>To remove individual people, open <strong>Contacts</strong> and delete them. Their messages are deleted with them.</li>
  <li>To disconnect WhatsApp, open <strong>WhatsApp number</strong> and choose <strong>Disconnect</strong>. This removes the stored access token for your WhatsApp Business account.</li>
  <li>To close your account and delete everything, email <a href="mailto:<?= h($c['email']) ?>?subject=LeadWave%20data%20deletion"><?= h($c['email']) ?></a> from your account email with the subject "LeadWave data deletion".</li>
</ol>

<h2>If you messaged a business that uses LeadWave</h2>
<p>The business you messaged controls your data. You can ask them directly, or reply "STOP" to stop receiving messages. You can also email us at <a href="mailto:<?= h($c['email']) ?>?subject=LeadWave%20data%20deletion"><?= h($c['email']) ?></a> with your phone number and the name of the business, and we will pass on your request and delete your data from that business's LeadWave account.</p>

<h2>Timeline</h2>
<p>We confirm your request within 3 working days and complete deletion within 30 days, except where the law requires us to keep certain records, such as invoices.</p>
</article></div>
<?php site_end();

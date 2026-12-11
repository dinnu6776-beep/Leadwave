<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';
$c = company();
site_start('About LeadWave', 'LeadWave is built by QuickInsight Marketing Solutions, a Hyderabad performance marketing agency, to help Indian businesses turn ad leads into WhatsApp conversations and sales.', 'about');
?>
<section class="phead"><div class="wrap"><h1 class="d2">Built by people who run the ads</h1><p class="lede">LeadWave comes from QuickInsight Marketing Solutions, a performance marketing agency in Hyderabad that has managed ad budgets for real estate, healthcare, education and D2C brands across India, Australia and the UAE.</p></div></section>
<div class="wrap"><article class="prose">
<h2>Why we built it</h2>
<p>Our clients' ads kept producing good leads that went cold on WhatsApp. One phone at the front desk, no record of which ad a customer came from, and follow-ups that depended on someone remembering. We built LeadWave to fix that for our own clients first: one shared inbox on the official WhatsApp Business API, every lead tagged with its source, and landing pages that hand people straight to a WhatsApp conversation.</p>
<h2>How we work</h2>
<ul>
  <li><strong>Official only.</strong> LeadWave uses the WhatsApp Business Platform provided by Meta. No unofficial tools, no risk of your number being banned for using them.</li>
  <li><strong>Setup is on us.</strong> Our team connects your number, verifies your business name and helps you get your first templates approved.</li>
  <li><strong>Consent first.</strong> Opt-in is recorded for every contact, and STOP replies are honoured automatically.</li>
</ul>
<h2>Company details</h2>
<p><?= h($c['legal']) ?><br><?= h($c['city']) ?><br>Email <a href="mailto:<?= h($c['email']) ?>"><?= h($c['email']) ?></a> · Phone <?= h($c['phone']) ?></p>
<p><a class="btn-l solid" href="/freetrial">Start my free trial</a></p>
</article></div>
<?php site_end();

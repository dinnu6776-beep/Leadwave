<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';
$c = company();
site_start('Refund and cancellation policy', 'How cancellations and refunds work for LeadWave plans.', 'refund');
?>
<section class="phead"><div class="wrap"><h1 class="d2">Refund and cancellation policy</h1><p class="updated">Effective 17 November 2026.</p></div></section>
<div class="wrap"><article class="prose">
<h2>Try before you pay</h2>
<p>Every new account starts with a 14-day free trial with all features, so you can test LeadWave with real leads before paying anything. No card is needed for the trial.</p>

<h2>Cancelling</h2>
<p>You can cancel your plan at any time by emailing <a href="mailto:<?= h($c['email']) ?>"><?= h($c['email']) ?></a> or messaging us on WhatsApp at <?= h($c['phone']) ?>. Your plan stays active until the end of the month you have paid for, and it will not renew.</p>

<h2>Refunds</h2>
<ul>
  <li><strong>First payment:</strong> if you are not satisfied, ask within 7 days of your first paid month and we will refund that month in full.</li>
  <li><strong>Later months:</strong> monthly fees are not refunded for partly used months, because your plan stays active until the month ends.</li>
  <li><strong>Our mistake:</strong> if you were charged twice or charged incorrectly, we refund the extra amount in full.</li>
  <li><strong>Meta charges:</strong> WhatsApp message charges are billed by Meta directly and are not refundable by us.</li>
</ul>

<h2>How refunds are paid</h2>
<p>Approved refunds go back to the original payment method within 7 to 10 working days of approval.</p>

<h2>Contact</h2>
<p><?= h($c['legal']) ?>, <?= h($c['city']) ?>. Email <a href="mailto:<?= h($c['email']) ?>"><?= h($c['email']) ?></a>.</p>
</article></div>
<?php site_end();

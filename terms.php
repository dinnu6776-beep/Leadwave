<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';
$c = company();
site_start('Terms of service', 'The terms that apply when you use LeadWave, a WhatsApp Business messaging and landing page service by QuickInsight Marketing Solutions Pvt Ltd.', 'terms');
?>
<section class="phead"><div class="wrap"><h1 class="d2">Terms of service</h1><p class="updated">Effective 17 November 2026.</p></div></section>
<div class="wrap"><article class="prose">
<p>These terms are an agreement between you (the business using LeadWave, "Client") and <?= h($c['legal']) ?> ("we", "us"), which operates LeadWave at leadswave.digital. By creating an account or using LeadWave you accept these terms on behalf of your business.</p>

<h2>1. The service</h2>
<p>LeadWave provides a web dashboard to send and receive WhatsApp messages through the WhatsApp Business Platform (Cloud API) operated by Meta, manage contacts and leads, create message templates, send broadcasts to opted-in contacts, and publish landing pages. Some features depend on Meta approving your WhatsApp Business account, display name and templates, which we do not control.</p>

<h2>2. Free trial</h2>
<p>New accounts get a free trial of 14 days. When the trial ends, access to the dashboard pauses until you choose a paid plan. We do not charge you automatically. Trial accounts that do not upgrade within 60 days of the trial ending may be deleted.</p>

<h2>3. Fees and billing</h2>
<ul>
  <li>Plan fees are listed on our <a href="/pricing">pricing page</a>, are billed monthly in advance in Indian Rupees, and exclude GST, which is added to invoices.</li>
  <li>WhatsApp conversation or message charges are set by Meta and are billed to the payment method on your WhatsApp Business account by Meta, separately from LeadWave fees.</li>
  <li>We may change prices with 30 days' notice by email. Changes apply from your next billing period.</li>
  <li>Refunds are covered by our <a href="/refund-policy">refund policy</a>.</li>
</ul>

<h2>4. Your responsibilities</h2>
<ul>
  <li>Follow the WhatsApp Business Messaging Policy, WhatsApp Commerce Policy and Meta's terms, and all applicable laws including the Digital Personal Data Protection Act, 2023 and TRAI rules.</li>
  <li>Send business-initiated messages only to people who have opted in to hear from you, and honour opt-out requests.</li>
  <li>Do not send spam, illegal content, or messages about products WhatsApp prohibits.</li>
  <li>Keep your login details safe and make sure everyone you give access to follows these terms.</li>
  <li>Make sure the content of your landing pages is accurate, lawful, and that you have rights to the images and text you use.</li>
</ul>

<h2>5. Your data</h2>
<p>You own the contacts, messages and content in your account. You give us permission to process them only to provide LeadWave, as described in our <a href="/privacy">privacy policy</a>. For your customers' personal data, you are the data fiduciary and we act as your data processor.</p>

<h2>6. Suspension</h2>
<p>We may suspend an account that breaks these terms, puts the service or other clients at risk, has unpaid fees for more than 15 days, or that Meta restricts. Where possible we will warn you first and give you a chance to fix the issue.</p>

<h2>7. Availability</h2>
<p>We aim to keep LeadWave available at all times but do not guarantee uninterrupted service. Planned maintenance will be announced in advance where possible. Outages of the WhatsApp Business Platform are outside our control.</p>

<h2>8. Liability</h2>
<p>LeadWave is provided "as is". To the extent the law allows, we are not liable for indirect or consequential losses, lost profits, or actions taken by Meta on your WhatsApp account. Our total liability in any 12-month period is limited to the fees you paid us in that period.</p>

<h2>9. Cancellation</h2>
<p>You can cancel at any time by writing to <a href="mailto:<?= h($c['email']) ?>"><?= h($c['email']) ?></a>. Your plan stays active until the end of the paid month. You can export your contacts before cancelling; we delete account data within 90 days of closure.</p>

<h2>10. Governing law</h2>
<p>These terms are governed by the laws of India. Courts in Hyderabad, Telangana have exclusive jurisdiction.</p>

<h2>11. Contact</h2>
<p><?= h($c['legal']) ?>, <?= h($c['city']) ?>. Email <a href="mailto:<?= h($c['email']) ?>"><?= h($c['email']) ?></a>, phone <?= h($c['phone']) ?>.</p>
</article></div>
<?php site_end();

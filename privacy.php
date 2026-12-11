<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';
$c = company();
site_start('Privacy policy', 'How LeadWave, operated by QuickInsight Marketing Solutions Pvt Ltd, collects, uses and protects business and WhatsApp messaging data.', 'privacy');
?>
<section class="phead"><div class="wrap"><h1 class="d2">Privacy policy</h1><p class="updated">Effective 17 November 2026. Operated by <?= h($c['legal']) ?>.</p></div></section>
<div class="wrap"><article class="prose">
<p>LeadWave ("LeadWave", "we", "us") is a business messaging service operated by <?= h($c['legal']) ?>, <?= h($c['city']) ?>. LeadWave lets businesses ("Clients") connect their WhatsApp Business accounts through the official WhatsApp Business Platform provided by Meta, publish landing pages, and talk to their own customers ("End Users"). This policy explains what information we handle, why, and the choices available.</p>

<h2>1. Who this policy covers</h2>
<ul>
  <li><strong>Clients</strong>: businesses that sign up for LeadWave and connect a WhatsApp Business account.</li>
  <li><strong>End Users</strong>: people who message, or receive messages from, a Client through LeadWave, or who fill a form on a Client's LeadWave landing page.</li>
  <li><strong>Visitors</strong>: people who visit leadswave.digital.</li>
</ul>
<p>For End User data, the Client is the data fiduciary (controller) and decides how that data is used. LeadWave processes it on the Client's behalf and on their instructions.</p>

<h2>2. Information we collect</h2>
<ul>
  <li><strong>Client account information:</strong> business name, contact person name, email address, phone number, industry, billing details, and information shared when connecting WhatsApp, such as the WhatsApp Business Account ID, phone number ID, business portfolio ID and the access token Meta issues to LeadWave.</li>
  <li><strong>Messaging data:</strong> End User phone numbers, WhatsApp profile names, message content (text, media and interactive replies), timestamps and delivery or read status received through the WhatsApp Business Platform.</li>
  <li><strong>Landing page data:</strong> details End Users enter in a Client's landing page form (such as name, phone number, email, city and message), whether they ticked the opt-in box, the page they used, campaign parameters in the link (UTM tags), and IP address for spam prevention.</li>
  <li><strong>Template and configuration data:</strong> message templates, landing pages, broadcasts, contact lists and tags that Clients create.</li>
  <li><strong>Lead source data:</strong> where available, information about the ad or link that started a conversation (for example a Click-to-WhatsApp ad referral).</li>
  <li><strong>Website enquiries:</strong> name, business, email and WhatsApp number you submit on our website to start a trial or contact us.</li>
  <li><strong>Technical data:</strong> log data, IP address, browser type and usage of the LeadWave dashboard, used for security and reliability.</li>
</ul>

<h2>3. How we use information</h2>
<ul>
  <li>To send and receive WhatsApp messages on behalf of Clients and show conversations in the Client's dashboard.</li>
  <li>To create, submit and manage message templates in the Client's WhatsApp Business account.</li>
  <li>To host Client landing pages, deliver form leads to the Client, and send the automatic WhatsApp message the Client sets up for opted-in leads.</li>
  <li>To provide reporting to Clients on their conversations, landing pages and leads.</li>
  <li>To contact people who start a trial or enquire on our website about setting up LeadWave.</li>
  <li>To operate, secure, maintain and improve the service, prevent abuse, and meet legal obligations.</li>
  <li>To bill Clients and communicate with them about their account.</li>
</ul>
<p>We do not sell personal data. We do not use End User data to advertise to End Users, and we do not use one Client's End User data for any other Client.</p>

<h2>4. Consent and opt-in</h2>
<p>Clients must obtain End Users' opt-in before sending them business-initiated WhatsApp messages, as required by WhatsApp's Business Messaging Policy and applicable law, including India's Digital Personal Data Protection Act, 2023. LeadWave landing pages include an opt-in checkbox and record the time and page of consent. End Users can stop receiving messages at any time by replying "STOP" or blocking the business on WhatsApp, and LeadWave marks such contacts as opted out.</p>

<h2>5. Cookies and analytics</h2>
<p>Our website and dashboard use a session cookie to keep you logged in and protect forms. Clients may add their own Meta Pixel or Google Analytics ID to their landing pages; in that case those services may set cookies on the landing page under the Client's own policies.</p>

<h2>6. Sharing of information</h2>
<ul>
  <li><strong>Meta Platforms:</strong> messages are transmitted through the WhatsApp Business Platform (Cloud API) operated by Meta, as described in WhatsApp's Business Terms and Privacy Policy.</li>
  <li><strong>Service providers:</strong> hosting (Hostinger International Ltd, servers in India), database and email providers that help us run LeadWave, bound by confidentiality and data protection obligations.</li>
  <li><strong>The Client:</strong> End User data is available to the Client whose WhatsApp account or landing page it belongs to.</li>
  <li><strong>Legal requirements:</strong> where required by law, court order, or to protect rights, safety and security.</li>
</ul>

<h2>7. Data retention</h2>
<p>We keep Client account data while the account is active. Messaging and landing page data is kept for as long as the Client keeps it in LeadWave or until the Client's account is closed, after which it is deleted within 90 days unless law requires longer retention. Website enquiries that do not become accounts are deleted after 12 months.</p>

<h2>8. Data deletion</h2>
<p>Clients can disconnect their WhatsApp Business account from LeadWave and delete contacts at any time. To ask us to delete your data, follow the steps on our <a href="/data-deletion">data deletion page</a>. We complete requests within 30 days.</p>

<h2>9. Security</h2>
<p>We protect data with encryption in transit (HTTPS/TLS), encrypted storage of access tokens, restricted access to production systems, and logging of administrative access. No system is completely secure, but we work to protect your information and will notify affected Clients of a personal data breach as required by law.</p>

<h2>10. Your rights</h2>
<p>Subject to applicable law, you may request access to, correction of, or erasure of your personal data, withdraw consent, and nominate another person to exercise your rights. Contact us using the details below. You may also raise a complaint with the Data Protection Board of India.</p>

<h2>11. Children</h2>
<p>LeadWave is a business service and is not directed to children. Clients must not use LeadWave to knowingly message children without verifiable parental consent where required by law.</p>

<h2>12. Changes to this policy</h2>
<p>We may update this policy. We will post the updated version on this page with a new effective date, and notify Clients of material changes by email.</p>

<h2>13. Contact and Grievance Officer</h2>
<p>Dinesh Reddy<br><?= h($c['legal']) ?><br><?= h($c['city']) ?><br>Email: <a href="mailto:<?= h($c['email']) ?>"><?= h($c['email']) ?></a><br>Phone: <?= h($c['phone']) ?></p>
</article></div>
<?php site_end();

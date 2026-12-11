<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';

$plans = array_filter(plans(), fn($p) => !empty($p['public']));
site_start('Pricing', 'Simple monthly plans for LeadWave: Starter ₹999, Growth ₹2,499, Agency ₹5,999. Every plan starts with free WhatsApp API setup and a 14-day free trial.', 'pricing');
?>
<section class="phead">
  <div class="wrap">
    <h1 class="d2">Pricing</h1>
    <p class="lede">Every plan starts with a 14-day free trial and free WhatsApp API setup. Pay monthly, cancel any time.</p>
  </div>
</section>
<section class="sec" style="padding-top:56px">
  <div class="wrap">
    <div class="plans">
      <?php foreach ($plans as $key => $p): ?>
        <div class="plan<?= !empty($p['popular']) ? ' pop' : '' ?>">
          <?php if (!empty($p['popular'])): ?><span class="pop-label">Most teams pick this</span><?php endif; ?>
          <h3><?= h($p['name']) ?></h3>
          <p class="tl"><?= h($p['tagline']) ?></p>
          <div class="price"><?= inr($p['price']) ?><small>/ month + GST</small></div>
          <p class="lw-price-note">Meta WhatsApp message charges are separate.</p>
          <ul class="ticks"><?php foreach ($p['features'] as $f): ?><li><?= h($f) ?></li><?php endforeach; ?></ul>
          <a class="btn-l <?= !empty($p['popular']) ? 'solid' : 'ghost' ?>" href="/freetrial?plan=<?= h($key) ?>">Start free trial</a>
        </div>
      <?php endforeach; ?>
    </div>

    <table class="limits">
      <thead><tr><th scope="col">Plan limits and features</th><?php foreach ($plans as $p): ?><th scope="col"><?= h($p['name']) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
        <tr><td>WhatsApp numbers</td><?php foreach ($plans as $p): ?><td><?= fmt_limit($p['numbers']) ?></td><?php endforeach; ?></tr>
        <tr><td>Team logins</td><?php foreach ($plans as $p): ?><td><?= fmt_limit($p['seats']) ?></td><?php endforeach; ?></tr>
        <tr><td>Contacts</td><?php foreach ($plans as $p): ?><td><?= fmt_limit($p['contacts']) ?></td><?php endforeach; ?></tr>
        <tr><td>Landing pages</td><?php foreach ($plans as $p): ?><td><?= fmt_limit($p['landing_pages']) ?></td><?php endforeach; ?></tr>
        <tr><td>Shared inbox, pipeline, templates</td><?php foreach ($plans as $p): ?><td>Yes</td><?php endforeach; ?></tr>
        <tr><td>Broadcasts to opted-in contacts</td><?php foreach ($plans as $p): ?><td>Yes</td><?php endforeach; ?></tr>
        <tr><td>Free API setup and display name approval</td><?php foreach ($plans as $p): ?><td>Yes</td><?php endforeach; ?></tr>
      </tbody>
    </table>
  </div>
</section>

<section class="sec tint">
  <div class="wrap">
    <div class="sec-head"><h2 class="d2">Billing questions</h2></div>
    <div class="faq">
      <details><summary>Are WhatsApp message charges included?</summary><p>No. Meta charges for template messages you start (marketing, utility and authentication) per message, billed to the card on your WhatsApp Business account. Replies inside the 24-hour customer service window are free. LeadWave's plan fee covers the software, setup and support.</p></details>
      <details><summary>Do I need a card for the trial?</summary><p>No. Start the trial with your name, business and WhatsApp number. When the trial ends, pick a plan and we send you a payment link. Nothing is charged automatically.</p></details>
      <details><summary>Can I change plans later?</summary><p>Yes. Upgrade or downgrade any time; the new price applies from your next billing month.</p></details>
      <details><summary>Do you offer GST invoices?</summary><p>Yes. Every payment comes with a GST invoice from QuickInsight Marketing Solutions Pvt Ltd. Share your GSTIN when you upgrade.</p></details>
      <details><summary>I run an agency with many clients. Which plan fits?</summary><p>The Agency plan covers up to 5 WhatsApp numbers. If you manage more, <a href="/contact">talk to us</a> about a custom plan with separate client workspaces.</p></details>
    </div>
  </div>
</section>

<section class="sec">
  <div class="wrap">
    <div class="band">
      <div><h2 class="d2">Try every feature free for 14 days</h2><p>We set up your official WhatsApp API at no cost while you test LeadWave with real leads.</p></div>
      <div><a class="btn-l solid" href="/freetrial">Start my free trial</a></div>
    </div>
  </div>
</section>
<?php site_end();

<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';

$trialParams = array_intersect_key($_GET, array_flip(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'gclid', 'fbclid']));
$trialUrl = '/freetrial' . ($trialParams ? '?' . http_build_query($trialParams) : '');

site_start(
    'LeadWave: WhatsApp inbox and ad-lead tracking for Indian businesses',
    'Answer every Meta ad lead on WhatsApp from one shared inbox. Official WhatsApp Business API, landing pages and lead tracking. Free setup and 14-day trial.',
    'home'
);
?>
<section class="hero">
  <div class="wrap hero-grid">
    <div>
      <h1 class="d1">Every ad lead, answered on WhatsApp.</h1>
      <p class="lede">Reply to WhatsApp leads in one shared inbox, follow up with your team, and see which Meta ads bring paying customers.</p>
      <div class="lw-hero-actions">
        <a class="btn-l solid" href="<?= h($trialUrl) ?>">Start free trial</a>
        <a class="btn-l lw-secondary" href="#inbox-preview">See the inbox</a>
      </div>
      <p class="lw-hero-note">14 days free. No card needed. <a href="#setup-help">Get help connecting WhatsApp</a>.</p>
    </div>
    <figure id="inbox-preview" class="lw-demo" aria-labelledby="lw-demo-title">
      <div class="lw-demo-top"><strong id="lw-demo-title">LeadWave Inbox</strong><span>Sample workspace</span></div>
      <div class="lw-demo-grid">
        <div class="lw-demo-list">
          <strong>Conversations</strong>
          <div class="lw-active"><b>Priya Sharma</b><small>Is the 3BHK still available?</small></div>
          <div><b>Rahul Verma</b><small>Please send the brochure</small></div>
          <div><b>Neha Rao</b><small>Thanks for the update</small></div>
        </div>
        <div class="lw-demo-thread">
          <strong>Priya Sharma</strong>
          <span class="lw-source">Meta ad · Tellapur 3BHK</span>
          <p class="lw-bubble">Hi, is the 3BHK still available?</p>
          <p class="lw-bubble lw-out">Yes. Would you like the brochure or a site visit?</p>
          <p class="lw-bubble">Can I visit on Saturday?</p>
          <div class="lw-demo-stage">Lead stage <b>Qualified</b></div>
        </div>
      </div>
    </figure>
  </div>
</section>

<section class="sec">
  <div class="wrap">
    <div class="sec-head">
      <h2 class="d2">How a lead moves through LeadWave</h2>
      <p>From the moment someone taps your ad to the moment they pay, every step happens on WhatsApp and is recorded in one place.</p>
    </div>
    <ol class="flow">
      <li><h3>They tap your ad or page</h3><p>Click-to-WhatsApp ads and LeadWave landing pages open a chat with your business number.</p></li>
      <li><h3>The chat lands in your inbox</h3><p>Every message arrives in a shared inbox, tagged with the exact ad or page it came from.</p></li>
      <li><h3>Your team replies</h3><p>Anyone on your team can answer, add notes, set a deal value and move the lead along the pipeline.</p></li>
      <li><h3>You follow up and measure</h3><p>Send approved templates after 24 hours, and see which campaigns turned into won deals.</p></li>
    </ol>
  </div>
</section>

<section class="sec tint">
  <div class="wrap rows">
    <div class="row">
      <div>
        <h3 class="d3">One inbox for your whole team</h3>
        <p>Stop passing one phone around the office. Your WhatsApp Business number works on every laptop at once, with each reply showing who sent it.</p>
        <ul class="ticks"><li>Unread counts and a 24-hour reply timer on every chat</li><li>Notes, tags and deal value on each contact</li><li>Owner and agent logins with their own passwords</li></ul>
      </div>
      <div class="row-art">
        <div class="mock">
          <div class="mock-h">Inbox <span class="tag lp">3 unread</span></div>
          <div class="mock-li"><span class="mock-av">P</span><div><b>Priya Sharma</b><small>Book a visit</small></div><span class="tag ad">Tellapur ad</span></div>
          <div class="mock-li"><span class="mock-av">A</span><div><b>Arjun Rao</b><small>What are the clinic timings?</small></div><span class="tag lp">Landing page</span></div>
          <div class="mock-li"><span class="mock-av">N</span><div><b>Neha Gupta</b><small>Payment done, thanks!</small></div><span class="tag won">Won ₹45,000</span></div>
        </div>
      </div>
    </div>
    <div class="row">
      <div>
        <h3 class="d3">Know which ad brought each customer</h3>
        <p>When a chat starts from a Click-to-WhatsApp ad, LeadWave saves the ad, headline and link with the lead. Your dashboard shows leads and won deals by ad, so budget goes to what sells.</p>
        <ul class="ticks"><li>Ad name and creative on every conversation</li><li>Pipeline from New to Won with deal value</li><li>Top ads by leads on the overview page</li></ul>
      </div>
      <div class="row-art">
        <div class="kan">
          <div><h5>New</h5><p>Rahul · Kollur ad</p><p>Sana · Diwali offer</p></div>
          <div><h5>Qualified</h5><p>Priya · Tellapur ad</p></div>
          <div><h5>Won</h5><p>Neha · ₹45,000</p><p>Vikram · ₹1.2L</p></div>
        </div>
      </div>
    </div>
    <div class="row">
      <div>
        <h3 class="d3">Landing pages that hand leads straight to WhatsApp</h3>
        <p>Build a page from a template in minutes. When someone fills the form, they appear in your inbox and get an approved WhatsApp message from your number right away.</p>
        <ul class="ticks"><li>Three templates, your colours, logo and photos</li><li>Meta Pixel and Google Analytics built in</li><li>Opt-in recorded with every lead</li></ul>
        <p><a href="/landing-pages">See how landing pages work</a></p>
      </div>
      <div class="row-art">
        <div class="mock">
          <div class="mock-h">Free skin consultation <span class="tag won">Published</span></div>
          <div class="mock-li"><div><b>412 visits</b><small>Last 30 days</small></div></div>
          <div class="mock-li"><div><b>63 leads</b><small>15.3% of visitors filled the form</small></div></div>
          <div class="mock-li"><div><b>Auto WhatsApp reply sent</b><small>consultation_booking template</small></div><span class="tag lp">On</span></div>
        </div>
      </div>
    </div>
  </div>
</section>

<section class="sec dark">
  <div class="wrap">
    <div class="sec-head"><h2 class="d2">What to expect when you start</h2></div>
    <div class="facts">
      <div><b>₹0 setup</b><p>Our team connects your number to the official WhatsApp Business API and verifies your business name.</p></div>
      <div><b>14 days</b><p>Use every feature free for two weeks. No card needed to start.</p></div>
      <div><b>24 hours</b><p>The window WhatsApp gives you to reply freely after a customer writes. LeadWave shows the timer on every chat.</p></div>
    </div>
  </div>
</section>

<section class="sec">
  <div class="wrap">
    <div class="sec-head">
      <h2 class="d2">Made for businesses that sell on WhatsApp</h2>
      <p>Real estate developers, clinics, coaching institutes, D2C brands and the agencies that run their ads. If your customers ask questions before they buy, LeadWave keeps those conversations organised.</p>
    </div>
    <dl class="uses">
      <div><dt>Real estate</dt><dd>Site-visit bookings from Click-to-WhatsApp ads, brochure requests, follow-ups after visits.</dd></div>
      <div><dt>Clinics</dt><dd>Appointment requests from landing pages, timings questions, reminders the day before.</dd></div>
      <div><dt>Coaching</dt><dd>Demo-class sign-ups, batch details, fee reminders for opted-in parents.</dd></div>
      <div><dt>D2C brands</dt><dd>Product questions before purchase, order updates and offers to past buyers.</dd></div>
      <div><dt>Agencies</dt><dd>A separate workspace and number for every client, with leads tracked by ad.</dd></div>
    </dl>
    <p style="margin-top:36px"><a class="btn-l ghost" href="/pricing">See plans and pricing</a></p>
  </div>
</section>

<section class="sec tint">
  <div class="wrap">
    <div class="sec-head"><h2 class="d2">Questions people ask first</h2></div>
    <div class="faq">
      <details><summary>Is this the official WhatsApp API?</summary><p>Yes. LeadWave connects to the WhatsApp Business Platform (Cloud API) run by Meta. Your business gets a verified display name and messages are sent through Meta's own servers, not through unofficial tools that get numbers banned.</p></details>
      <details><summary>Can I use my current WhatsApp number?</summary><p>Usually yes. A number already on the WhatsApp Business app can be moved to the API, and our team handles that during free setup. If you would rather keep that number on your phone, we can set up a new number for LeadWave.</p></details>
      <details><summary>What does WhatsApp itself charge?</summary><p>Replies to customers within 24 hours of their last message are free. Template messages you start (offers, reminders, follow-ups) are charged by Meta per message at its published India rates, billed to your WhatsApp account. LeadWave's plan fee is separate.</p></details>
      <details><summary>Can I message people who never contacted me?</summary><p>Only if they agreed to hear from you, for example by ticking the opt-in box on a LeadWave landing page. LeadWave records each contact's opt-in and handles STOP replies automatically, which keeps your number in good standing.</p></details>
      <details><summary>What happens when the trial ends?</summary><p>Your data stays safe. Choose a plan to keep using LeadWave, or tell us and we'll delete your account. Nothing is charged automatically.</p></details>
    </div>
  </div>
</section>

<section class="sec" id="setup-help">
  <div class="wrap lw-setup">
    <div>
      <h2 class="d2">Get help connecting WhatsApp</h2>
      <p>Tell us where to reach you. We’ll help you connect your WhatsApp Business number.</p>
    </div>
    <?= lead_form('setup-help', 'Request setup help', 'setup') ?>
  </div>
</section>
<?php site_end();

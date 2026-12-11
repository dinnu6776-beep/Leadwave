<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';
site_start('Features', 'Shared WhatsApp inbox, lead pipeline, Click-to-WhatsApp ad tracking, message templates, opt-in broadcasts and landing pages, on the official WhatsApp Business API.', 'features');
?>
<section class="phead">
  <div class="wrap">
    <h1 class="d2">Everything your team needs to sell on WhatsApp</h1>
    <p class="lede">LeadWave runs on the official WhatsApp Business Platform, so your number stays safe while your whole team works from one place.</p>
  </div>
</section>

<section class="sec">
  <div class="wrap rows">
    <div class="row">
      <div>
        <h3 class="d3">Shared inbox</h3>
        <p>All chats on your business number in one screen, on every laptop at once. Replies show who sent them, and the 24-hour reply window is shown on each chat so nobody misses it.</p>
        <ul class="ticks"><li>Unread filter and search by name or number</li><li>Send approved templates when the window is closed</li><li>Delivered and read ticks on every message</li></ul>
      </div>
      <div class="row-art"><div class="mock">
        <div class="mock-h">Arjun Rao <span class="tag lp">Reply window: 21h left</span></div>
        <div class="mock-li"><div><b>Customer</b><small>What are the clinic timings on Sunday?</small></div></div>
        <div class="mock-li"><div><b>Kavya (agent)</b><small>We're open 10 AM to 2 PM on Sundays. Shall I book a slot?</small></div><span class="tag won">✓✓ Read</span></div>
      </div></div>
    </div>

    <div class="row">
      <div>
        <h3 class="d3">Lead pipeline</h3>
        <p>Every new chat becomes a lead. Move it from New to Contacted, Qualified, Won or Lost, add a deal value, and watch the board update for your whole team.</p>
        <ul class="ticks"><li>Drag-free stage buttons on each chat</li><li>Deal value adds up on the overview page</li><li>Notes and tags for follow-up</li></ul>
      </div>
      <div class="row-art"><div class="kan">
        <div><h5>New</h5><p>Rahul</p><p>Sana</p></div>
        <div><h5>Contacted</h5><p>Imran</p></div>
        <div><h5>Won</h5><p>Neha · ₹45,000</p></div>
      </div></div>
    </div>

    <div class="row">
      <div>
        <h3 class="d3">Click-to-WhatsApp ad tracking</h3>
        <p>When someone starts a chat from your Facebook or Instagram ad, LeadWave records which ad it was. The overview page ranks your ads by leads, so you can see what is working without spreadsheets.</p>
        <ul class="ticks"><li>Ad headline, ID and link saved with the lead</li><li>"From ads" filter in the inbox</li><li>Top ads by leads in the last 30 days</li></ul>
      </div>
      <div class="row-art"><div class="mock">
        <div class="mock-h">Top ads, last 30 days</div>
        <div class="mock-li"><div><b>Tellapur 3BHK, carousel</b><small>48 leads</small></div><span class="tag ad">Best</span></div>
        <div class="mock-li"><div><b>Diwali site-visit offer</b><small>31 leads</small></div></div>
        <div class="mock-li"><div><b>Kollur villa plots</b><small>12 leads</small></div></div>
      </div></div>
    </div>

    <div class="row">
      <div>
        <h3 class="d3">Templates and broadcasts</h3>
        <p>Create message templates inside LeadWave and send them to Meta for approval. Send broadcasts to opted-in contacts by tag, with each person's name filled in automatically.</p>
        <ul class="ticks"><li>Live preview while you write a template</li><li>Opt-in checked before every broadcast</li><li>STOP replies opt people out automatically</li></ul>
      </div>
      <div class="row-art"><div class="mock">
        <div class="mock-h">Diwali offer broadcast <span class="tag won">Sent</span></div>
        <div class="mock-li"><div><b>1,240 opted-in contacts</b><small>Tag: past-customers</small></div></div>
        <div class="mock-li"><div><b>1,198 delivered, 902 read</b><small>Template: diwali_offer_2026</small></div></div>
      </div></div>
    </div>

    <div class="row">
      <div>
        <h3 class="d3">Landing pages</h3>
        <p>Publish a fast mobile page for each campaign. Form leads appear in your inbox and get an automatic WhatsApp message from your business number.</p>
        <p><a href="/landing-pages">Learn about landing pages</a></p>
      </div>
      <div class="row-art"><div class="mock">
        <div class="mock-h">leadswave.digital/p/free-consultation</div>
        <div class="mock-li"><div><b>Visits</b><small>412</small></div></div>
        <div class="mock-li"><div><b>Leads</b><small>63</small></div><span class="tag lp">15.3%</span></div>
      </div></div>
    </div>

    <div class="row">
      <div>
        <h3 class="d3">Team logins and client workspaces</h3>
        <p>Give each person their own login. Agencies get a separate workspace for every client, with their own number, contacts and reports.</p>
        <ul class="ticks"><li>Owner and agent roles</li><li>Switch between client workspaces in one click</li><li>Access tokens stored encrypted</li></ul>
      </div>
      <div class="row-art"><div class="mock">
        <div class="mock-h">Clients</div>
        <div class="mock-li"><span class="mock-av">S</span><div><b>Sunrise Homes</b><small>1 number · 3 logins</small></div></div>
        <div class="mock-li"><span class="mock-av">G</span><div><b>Glow Skin Clinic</b><small>1 number · 2 logins</small></div></div>
      </div></div>
    </div>
  </div>
</section>

<section class="sec tint">
  <div class="wrap">
    <div class="band">
      <div><h2 class="d2">See it with your own leads</h2><p>Free WhatsApp API setup and 14 days of LeadWave. No card needed.</p></div>
      <div><a class="btn-l solid" href="/freetrial">Start my free trial</a></div>
    </div>
  </div>
</section>
<?php site_end();

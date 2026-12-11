<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';
site_start('Landing pages that send leads to WhatsApp', 'Build mobile landing pages from templates in minutes. Every form lead lands in your LeadWave inbox and gets an automatic WhatsApp message from your business number.', 'landing-pages');
?>
<section class="hero">
  <div class="wrap hero-grid">
    <div>
      <h1 class="d1" style="max-width:15ch">Landing pages that reply on WhatsApp.</h1>
      <p class="lede">Pick a template, add your offer and photos, and publish. When someone fills the form, they land in your inbox and get a WhatsApp message from your number within seconds.</p>
      <p style="margin:22px 0 0"><a class="btn-l ghost" href="/p/demo" target="_blank" rel="noopener">See a sample page</a></p>
      <?= lead_form('lp', 'Try the page builder free') ?>
    </div>
    <div class="phone" aria-label="Example landing page lead followed by a WhatsApp message">
      <div class="phone-screen">
        <div class="chat-top"><span class="chat-av">G</span><div><b>Glow Skin Clinic</b><small>Business account</small></div></div>
        <div class="chat-body">
          <span class="chip" data-step>Ananya filled "Free skin consultation" on your landing page</span>
          <div class="msg out" data-step>Hi Ananya, thanks for booking a free skin consultation with Glow Skin Clinic. Which day suits you this week?<small>4:12 PM ✓✓</small><span class="qr"><span>Weekday</span><span>Weekend</span></span></div>
          <div class="msg in" data-step>Weekend<small>4:14 PM</small></div>
          <div class="msg out" data-step>Great. Saturday 12:30 PM is free with Dr. Meera. Shall I confirm it?<small>4:15 PM ✓✓</small></div>
        </div>
        <div class="chat-in"><span>Message</span><i></i></div>
      </div>
    </div>
  </div>
</section>

<section class="sec">
  <div class="wrap">
    <div class="sec-head"><h2 class="d2">Publish a page in four steps</h2></div>
    <ol class="flow">
      <li><h3>Choose a template</h3><p>Complete lead page, lead form, offer spotlight, or a simple WhatsApp page.</p></li>
      <li><h3>Add your content</h3><p>Headline, highlights, photo, logo, brand colour and the form fields you need.</p></li>
      <li><h3>Set the WhatsApp reply</h3><p>Pick an approved template. LeadWave fills in the lead's name and sends it to opted-in leads.</p></li>
      <li><h3>Publish and share</h3><p>Your page goes live at leadswave.digital/p/your-page. Use it in ads, bios and QR codes.</p></li>
    </ol>
  </div>
</section>

<section class="sec tint">
  <div class="wrap">
    <div class="sec-head"><h2 class="d2">Four templates to start from</h2><p>Each one is built for phones first and loads fast on mobile data. The Complete lead page is the one we recommend for paid ads: <a href="/p/demo" target="_blank" rel="noopener">see a sample</a>.</p></div>
    <div class="tpls">
      <div class="tpl"><div class="tpl-img"><div style="flex:1;display:grid;gap:8px;align-content:start"><i style="height:16px;width:80%"></i><i style="height:10px"></i><i style="height:10px;width:70%"></i><i style="height:60px;background:#b9d6d0"></i></div><div style="flex:.8;background:#fff;border-radius:8px;padding:8px;display:grid;gap:6px;align-content:start"><i style="height:12px"></i><i style="height:12px"></i><i style="height:16px;background:var(--teal)"></i></div></div><div class="tpl-txt"><h3>Lead form</h3><p>Offer and highlights on the left, form on the right. Best for consultations and site visits.</p></div></div>
      <div class="tpl"><div class="tpl-img" style="flex-direction:column"><i style="height:70px;background:#b9d6d0"></i><i style="height:14px;width:70%;align-self:center"></i><i style="height:10px;width:50%;align-self:center"></i><div style="background:#fff;border-radius:8px;padding:8px;display:grid;gap:6px;width:70%;align-self:center"><i style="height:10px"></i><i style="height:14px;background:var(--teal)"></i></div></div><div class="tpl-txt"><h3>Offer spotlight</h3><p>A big photo on top with the form below. Best for product launches and seasonal offers.</p></div></div>
      <div class="tpl"><div class="tpl-img" style="flex-direction:column;align-items:center;justify-content:center"><i style="height:30px;width:30px;border-radius:50%"></i><i style="height:14px;width:60%"></i><i style="height:10px;width:45%"></i><i style="height:24px;width:55%;border-radius:999px;background:#25D366"></i></div><div class="tpl-txt"><h3>WhatsApp direct</h3><p>One clear offer and a big "Chat on WhatsApp" button. Best for Instagram bios and QR codes.</p></div></div>
    </div>
  </div>
</section>

<section class="sec">
  <div class="wrap rows">
    <div class="row">
      <div>
        <h3 class="d3">Built for running ads</h3>
        <p>Add your Meta Pixel ID and Google Analytics ID to any page. LeadWave fires a Lead event when the form is submitted and saves UTM tags with every lead, so you can see which campaign each lead came from.</p>
        <ul class="ticks"><li>Meta Pixel PageView and Lead events</li><li>Google Analytics 4 page tracking</li><li>UTM source, medium and campaign saved per lead</li></ul>
      </div>
      <div class="row-art"><div class="mock">
        <div class="mock-h">Leads from "Free skin consultation"</div>
        <div class="mock-li"><span class="mock-av">A</span><div><b>Ananya</b><small>facebook / diwali-retarget</small></div><span class="tag won">Opted in</span></div>
        <div class="mock-li"><span class="mock-av">R</span><div><b>Ritu</b><small>instagram / bio-link</small></div><span class="tag won">Opted in</span></div>
        <div class="mock-li"><span class="mock-av">K</span><div><b>Kiran</b><small>google / brand-search</small></div><span class="tag lp">No opt-in</span></div>
      </div></div>
    </div>
    <div class="row">
      <div>
        <h3 class="d3">Consent built in</h3>
        <p>Every form has an opt-in checkbox with your own wording. LeadWave only sends the automatic WhatsApp message to people who ticked it, and records when and where they agreed.</p>
      </div>
      <div class="row-art"><div class="mock">
        <div class="mock-h">Form settings</div>
        <div class="mock-li"><div><b>Fields</b><small>Name, WhatsApp number, city</small></div></div>
        <div class="mock-li"><div><b>Opt-in text</b><small>I agree to receive updates from Glow Skin Clinic on WhatsApp.</small></div></div>
      </div></div>
    </div>
  </div>
</section>

<section class="sec tint">
  <div class="wrap">
    <div class="band">
      <div><h2 class="d2">Build your first page free</h2><p>Every trial includes the landing page builder. Publish two pages and see the leads arrive in your inbox.</p></div>
      <div><a class="btn-l solid" href="/freetrial">Start my free trial</a></div>
    </div>
  </div>
</section>
<?php site_end();

<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/site.php';
http_response_code(404);
site_start('Page not found', 'This page does not exist.', '', ['noindex' => true]);
?>
<section class="phead" style="padding-bottom:96px"><div class="wrap">
  <h1 class="d2">This page doesn't exist</h1>
  <p class="lede">The link may be old or mistyped. Try the home page, or start your free trial.</p>
  <p style="margin-top:24px;display:flex;gap:12px;flex-wrap:wrap"><a class="btn-l solid" href="/">Go to the home page</a><a class="btn-l ghost" href="/freetrial">Start free trial</a></p>
</div></section>
<?php site_end();

<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require __DIR__ . '/lib/lp.php';
require_login();
$wsId = require_ws();

$page = row('SELECT * FROM landing_pages WHERE id = ? AND workspace_id = ?', [(int)($_GET['id'] ?? 0), $wsId]);
if (!$page) { flash('Landing page not found.', 'err'); redirect('landing_pages.php'); }
$d = lp_data($page);
$accounts = wa_accounts($wsId);

/** Save an uploaded image to /uploads/lp and return its public path, or null. */
function lp_upload(string $field, int $wsId): ?string
{
    $f = $_FILES[$field] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('The image could not be uploaded. Try a smaller file.');
    if ($f['size'] > 2 * 1024 * 1024) throw new RuntimeException('Images must be 2 MB or smaller.');
    $info = @getimagesize($f['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$info['mime'] ?? ''] ?? null;
    if (!$ext) throw new RuntimeException('Upload a JPG, PNG, WebP or GIF image.');
    $dir = LW_ROOT . '/uploads/lp';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = $wsId . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) throw new RuntimeException('The image could not be saved.');
    return '/uploads/lp/' . $name;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $p = fn(string $k, int $max = 500) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max);
    try {
        $new = $d;
        foreach (['brand_name' => 120, 'headline' => 160, 'cta_text' => 60, 'testimonial_by' => 120, 'thanks_title' => 160,
                  'wa_text' => 300, 'auto_params' => 300, 'seo_title' => 120, 'seo_desc' => 200, 'pixel_id' => 20, 'ga_id' => 20] as $k => $max) {
            $new[$k] = $p($k, $max);
        }
        foreach (['offer_note' => 80, 'benefits_title' => 100, 'steps_title' => 100, 'reviews_title' => 100, 'faq_title' => 100,
                  'final_title' => 120, 'address' => 200] as $k => $max) {
            $new[$k] = $p($k, $max);
        }
        $new['privacy_url'] = lp_safe_url($p('privacy_url', 300));
        foreach (['subheadline' => 600, 'bullets' => 1200, 'testimonial' => 500, 'consent_text' => 300, 'thanks_text' => 600,
                  'stats' => 400, 'benefits' => 1500, 'steps' => 1000, 'reviews' => 1500, 'faqs' => 3000, 'final_text' => 300] as $k => $max) {
            $new[$k] = $p($k, $max);
        }
        $new['color'] = lp_safe_color($p('color', 7));
        $new['logo_url'] = lp_safe_url($p('logo_url'));
        $new['hero_image'] = lp_safe_url($p('hero_image'));
        foreach (['field_email', 'field_city', 'field_message', 'wa_button'] as $k) $new[$k] = empty($_POST[$k]) ? 0 : 1;
        $new['auto_template_id'] = (int)($_POST['auto_template_id'] ?? 0);
        if ($new['headline'] === '') throw new RuntimeException('Add a headline.');
        if ($new['consent_text'] === '') $new['consent_text'] = 'I agree to receive updates from ' . $new['brand_name'] . ' on WhatsApp.';

        if ($u = lp_upload('logo_file', $wsId)) $new['logo_url'] = $u;
        if ($u = lp_upload('hero_file', $wsId)) $new['hero_image'] = $u;
        if (!empty($_POST['remove_logo'])) $new['logo_url'] = '';
        if (!empty($_POST['remove_hero'])) $new['hero_image'] = '';

        $title = $p('title', 150) ?: $page['title'];
        $slug = lp_slugify($p('slug', 60) ?: $title);
        if (val('SELECT id FROM landing_pages WHERE slug = ? AND id <> ?', [$slug, $page['id']])) {
            throw new RuntimeException("The link /p/$slug is already taken. Try another.");
        }
        $tpl = isset(lp_templates()[$_POST['template'] ?? '']) ? (string)$_POST['template'] : $page['template'];
        $acctId = (int)($_POST['wa_account_id'] ?? 0);
        $acctId = $acctId && wa_account($wsId, $acctId) ? $acctId : ($page['wa_account_id'] ?: null);
        $status = ($_POST['do'] ?? '') === 'publish' ? 'published' : (($_POST['do'] ?? '') === 'unpublish' ? 'draft' : $page['status']);

        q('UPDATE landing_pages SET title = ?, slug = ?, template = ?, wa_account_id = ?, data = ?, status = ?, updated_at = NOW() WHERE id = ?', [
            $title, $slug, $tpl, $acctId, json_encode($new, JSON_UNESCAPED_UNICODE), $status, $page['id'],
        ]);
        flash(($_POST['do'] ?? '') === 'publish' ? 'Published. Your page is live.' : (($_POST['do'] ?? '') === 'unpublish' ? 'Page unpublished. It is now a draft.' : 'Saved.'));
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'err');
    }
    redirect('lp_edit.php?id=' . $page['id']);
}

$tplAcct = $page['wa_account_id'] ?: ($accounts[0]['id'] ?? 0);
$approved = $tplAcct ? rows("SELECT id, name, language, body_text, param_count FROM templates WHERE wa_account_id = ? AND status = 'APPROVED' ORDER BY name", [$tplAcct]) : [];
$url = lp_url($page);
$chk = fn($k) => !empty($d[$k]) ? ' checked' : '';

layout_start('Edit: ' . $page['title'], 'landing_pages');
?>
<div class="toolbar">
  <a href="landing_pages.php" class="muted">Back to landing pages</a>
  <div>
    <span class="status <?= $page['status'] === 'published' ? 's-done' : 's-draft' ?>"><?= $page['status'] === 'published' ? 'Published' : 'Draft' ?></span>
    <a class="btn sm" href="lp_leads.php?id=<?= $page['id'] ?>"><?= (int)$page['submissions'] ?> leads</a>
  </div>
</div>

<div class="lp-editor">
  <form method="post" enctype="multipart/form-data" id="lp-form">
    <?= csrf_field() ?>
    <div class="card">
      <h3>Page</h3>
      <div class="tplpick">
        <?php foreach (lp_templates() as $k => $t): ?>
          <label><input type="radio" name="template" value="<?= $k ?>"<?= $page['template'] === $k ? ' checked' : '' ?>><b><?= h($t['name']) ?></b><small><?= h($t['desc']) ?></small></label>
        <?php endforeach; ?>
      </div>
      <label>Page name <input name="title" value="<?= h($page['title']) ?>" maxlength="150" required></label>
      <label>Link <div class="url-copy"><input value="<?= h(rtrim((string)cfg('base_url', ''), '/')) ?>/p/" disabled style="max-width:190px"><input name="slug" value="<?= h($page['slug']) ?>" maxlength="60" pattern="[a-z0-9][a-z0-9-]+"></div></label>
      <?php if (count($accounts) > 1): ?>
        <label>WhatsApp number for this page <select name="wa_account_id"><?php foreach ($accounts as $a): ?><option value="<?= $a['id'] ?>" <?= (int)$tplAcct === (int)$a['id'] ? 'selected' : '' ?>><?= h($a['verified_name'] . ' · ' . $a['display_phone']) ?></option><?php endforeach; ?></select></label>
      <?php elseif (!$accounts): ?>
        <div class="alert warn small">No WhatsApp number connected yet. Form leads are still saved to Contacts; connect a number to get them in your inbox and send the auto message.</div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h3>Content</h3>
      <label>Business name <input name="brand_name" value="<?= h($d['brand_name']) ?>" maxlength="120"></label>
      <label>Headline <input name="headline" value="<?= h($d['headline']) ?>" maxlength="160" required></label>
      <label>Description <textarea name="subheadline" rows="3" maxlength="600"><?= h($d['subheadline']) ?></textarea></label>
      <label>Highlights, one per line <textarea name="bullets" rows="4" maxlength="1200"><?= h($d['bullets']) ?></textarea></label>
      <label>Button text <input name="cta_text" value="<?= h($d['cta_text']) ?>" maxlength="60"></label>
      <div class="grid2" style="gap:12px">
        <label>Brand colour <input type="color" name="color" value="<?= h(lp_safe_color($d['color'])) ?>" class="swatch"></label>
        <span></span>
      </div>
      <label>Logo <input type="file" name="logo_file" accept="image/png,image/jpeg,image/webp,image/gif"></label>
      <input type="hidden" name="logo_url" value="<?= h($d['logo_url']) ?>">
      <?php if ($d['logo_url']): ?><label class="check small"><input type="checkbox" name="remove_logo" value="1"> Remove current logo</label><?php endif; ?>
      <label>Main photo (JPG or PNG, up to 2 MB) <input type="file" name="hero_file" accept="image/png,image/jpeg,image/webp,image/gif"></label>
      <label>…or photo link (https://) <input name="hero_image" value="<?= h($d['hero_image']) ?>" placeholder="https://"></label>
      <?php if ($d['hero_image']): ?><label class="check small"><input type="checkbox" name="remove_hero" value="1"> Remove current photo</label><?php endif; ?>
      <label>Customer quote (optional) <textarea name="testimonial" rows="2" maxlength="500"><?= h($d['testimonial']) ?></textarea></label>
      <label>Quote by <input name="testimonial_by" value="<?= h($d['testimonial_by']) ?>" maxlength="120" placeholder="Ritu S., Gachibowli"></label>
    </div>

    <div class="card<?= $page['template'] === 'full' ? '' : ' hidden' ?>" id="full-sections">
      <h3>Page sections</h3>
      <p class="muted small">Used by the Complete lead page. One item per line; separate parts with a | sign. Replace the sample text with your real details. Leave a box empty to hide that section.</p>
      <label>Offer note above the headline <input name="offer_note" value="<?= h($d['offer_note']) ?>" maxlength="80" placeholder="Limited free slots this week"></label>
      <label>Highlights strip (number | label, up to 4) <textarea name="stats" rows="4" maxlength="400"><?= h($d['stats']) ?></textarea></label>
      <label>Benefits heading <input name="benefits_title" value="<?= h($d['benefits_title']) ?>" maxlength="100"></label>
      <label>Benefits (title | description, up to 6) <textarea name="benefits" rows="4" maxlength="1500"><?= h($d['benefits']) ?></textarea></label>
      <label>Steps heading <input name="steps_title" value="<?= h($d['steps_title']) ?>" maxlength="100"></label>
      <label>Steps (title | description, up to 4) <textarea name="steps" rows="3" maxlength="1000"><?= h($d['steps']) ?></textarea></label>
      <label>Reviews heading <input name="reviews_title" value="<?= h($d['reviews_title']) ?>" maxlength="100"></label>
      <label>Real customer reviews (quote | name and area, up to 3) <textarea name="reviews" rows="3" maxlength="1500" placeholder="The team called me within 10 minutes and explained everything clearly. | Ritu S., Gachibowli"><?= h($d['reviews']) ?></textarea></label>
      <label>FAQ heading <input name="faq_title" value="<?= h($d['faq_title']) ?>" maxlength="100"></label>
      <label>FAQs (question | answer, up to 8) <textarea name="faqs" rows="4" maxlength="3000"><?= h($d['faqs']) ?></textarea></label>
      <label>Closing heading <input name="final_title" value="<?= h($d['final_title']) ?>" maxlength="120"></label>
      <label>Closing text <input name="final_text" value="<?= h($d['final_text']) ?>" maxlength="300"></label>
      <label>Business address (shown in the footer) <input name="address" value="<?= h($d['address']) ?>" maxlength="200"></label>
      <label>Privacy policy link (https://) <input name="privacy_url" value="<?= h($d['privacy_url']) ?>" placeholder="https://yourbusiness.com/privacy"></label>
    </div>

    <div class="card">
      <h3>Form</h3>
      <p class="muted small">Name and WhatsApp number are always asked. Not used by the WhatsApp direct template.</p>
      <div class="fieldset">
        <label class="check"><input type="checkbox" name="field_email" value="1"<?= $chk('field_email') ?>> Email</label>
        <label class="check"><input type="checkbox" name="field_city" value="1"<?= $chk('field_city') ?>> City</label>
        <label class="check"><input type="checkbox" name="field_message" value="1"<?= $chk('field_message') ?>> Message</label>
      </div>
      <label style="margin-top:10px">Opt-in checkbox text <input name="consent_text" value="<?= h($d['consent_text']) ?>" maxlength="300"></label>
    </div>

    <div class="card">
      <h3>After the form</h3>
      <label>Thank-you headline <input name="thanks_title" value="<?= h($d['thanks_title']) ?>" maxlength="160"></label>
      <label>Thank-you message <textarea name="thanks_text" rows="2" maxlength="600"><?= h($d['thanks_text']) ?></textarea></label>
      <label class="check"><input type="checkbox" name="wa_button" value="1"<?= $chk('wa_button') ?>> Show a "Chat with us on WhatsApp" button</label>
      <label>WhatsApp message they send you <input name="wa_text" value="<?= h($d['wa_text']) ?>" maxlength="300"></label>
      <label>Automatic WhatsApp message to opted-in leads
        <select name="auto_template_id">
          <option value="0">Don't send automatically</option>
          <?php foreach ($approved as $t): ?><option value="<?= $t['id'] ?>" <?= (int)$d['auto_template_id'] === (int)$t['id'] ? 'selected' : '' ?>><?= h($t['name']) ?> (<?= h($t['language']) ?>, <?= (int)$t['param_count'] ?> variables)</option><?php endforeach; ?>
        </select>
      </label>
      <?php if (!$approved): ?><p class="muted small">No approved templates yet. <a href="templates.php">Create one</a>, e.g. "Hi {{1}}, thanks for your interest in …". Once Meta approves it, pick it here.</p><?php endif; ?>
      <label>Template variables, separated by | <input name="auto_params" value="<?= h($d['auto_params']) ?>" placeholder="{name} | <?= h($page['title']) ?>"></label>
      <p class="muted small">Use {name}, {city}, {page} or {brand}. If left empty, {{1}} becomes the lead's first name.</p>
    </div>

    <div class="card">
      <h3>Tracking and search</h3>
      <div class="grid2" style="gap:12px">
        <label>Meta Pixel ID <input name="pixel_id" value="<?= h($d['pixel_id']) ?>" inputmode="numeric" placeholder="123456789012345"></label>
        <label>Google Analytics 4 ID <input name="ga_id" value="<?= h($d['ga_id']) ?>" placeholder="G-XXXXXXX"></label>
      </div>
      <label>Search title (optional) <input name="seo_title" value="<?= h($d['seo_title']) ?>" maxlength="120"></label>
      <label>Search description (optional) <input name="seo_desc" value="<?= h($d['seo_desc']) ?>" maxlength="200"></label>
    </div>

    <div class="card" style="position:sticky;bottom:0;display:flex;gap:8px;flex-wrap:wrap;z-index:2">
      <?php if ($page['status'] === 'published'): ?>
        <button class="btn primary" name="do" value="save">Save changes</button>
        <button class="btn danger" name="do" value="unpublish">Unpublish</button>
      <?php else: ?>
        <button class="btn" name="do" value="save">Save draft</button>
        <button class="btn primary" name="do" value="publish">Publish</button>
      <?php endif; ?>
    </div>
  </form>

  <div class="lp-preview" id="lp-prev">
    <div class="bar">
      <span><?= $page['status'] === 'published' ? 'Live at' : 'Draft preview of' ?> <a href="<?= h($url) ?>" target="_blank" rel="noopener"><?= h($url) ?></a></span>
      <span><button type="button" class="btn sm" onclick="navigator.clipboard.writeText('<?= h($url) ?>');this.textContent='Copied'">Copy link</button>
        <button type="button" class="btn sm" onclick="document.getElementById('lp-prev').classList.toggle('mobile')">Phone / desktop</button></span>
    </div>
    <iframe src="/p/<?= h($page['slug']) ?>?preview=1&amp;v=<?= time() ?>" title="Landing page preview" loading="lazy"></iframe>
  </div>
</div>
<?php layout_end('<script>document.querySelectorAll(\'#lp-form input[name="template"]\').forEach(r=>r.addEventListener("change",()=>document.getElementById("full-sections").classList.toggle("hidden",r.value!=="full"||!r.checked)));</script>');

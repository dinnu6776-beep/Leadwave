/* LeadWave dashboard front-end (no build step, no dependencies) */
const LW = (() => {
  const csrf = document.querySelector('meta[name=csrf]')?.content || '';
  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => [...el.querySelectorAll(s)];
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  async function get(url) {
    const r = await fetch(url, { credentials: 'same-origin' });
    if (r.status === 401) { location.href = 'login.php'; throw new Error('logged out'); }
    return r.json();
  }
  async function post(url, data) {
    const r = await fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf },
      body: JSON.stringify(data || {}),
    });
    let j = {};
    try { j = await r.json(); } catch (e) { j = { error: 'Server error (' + r.status + ')' }; }
    if (!r.ok && !j.error) j.error = 'Request failed (' + r.status + ')';
    return j;
  }
  function toggle(id) { $('#' + id)?.classList.toggle('hidden'); }
  function fill(text, params) { return String(text || '').replace(/\{\{(\d+)\}\}/g, (m, n) => params[n - 1] ? params[n - 1] : m); }

  /* Wires a <select> of templates to variable inputs and a preview. */
  function tplWire(sel, paramsBox, preview, opts = {}) {
    const ph = opts.placeholder || (i => 'Value for {{' + i + '}}');
    function render() {
      const o = sel.selectedOptions[0];
      const n = o ? +(o.dataset.params || 0) : 0;
      paramsBox.innerHTML = '';
      for (let i = 1; i <= n; i++) {
        const inp = document.createElement('input');
        inp.name = opts.name || 'params[]';
        inp.placeholder = ph(i);
        inp.required = true;
        inp.style.marginBottom = '6px';
        if (opts.defaults && opts.defaults[i - 1]) inp.value = opts.defaults[i - 1];
        inp.addEventListener('input', update);
        paramsBox.appendChild(inp);
      }
      update();
    }
    function values() { return $$('input', paramsBox).map(i => i.value); }
    function update() {
      const o = sel.selectedOptions[0];
      const body = o && o.value ? o.dataset.body : '';
      if (preview) {
        preview.textContent = body ? fill(body, values().map(v => opts.nameSample ? v.replace(/\{name\}/g, opts.nameSample) : v)) : (opts.empty || '');
        preview.classList.toggle('show', !!body);
      }
      opts.onChange && opts.onChange(!!(o && o.value), values());
    }
    sel.addEventListener('change', render);
    render();
    return { values, ready: () => sel.value && values().every(v => v.trim() !== '') };
  }

  /* ---------------- Inbox ---------------- */
  function inbox(stages, agents, workflows, junkReasons) {
    junkReasons = junkReasons || {};
    const st = { f: 'all', q: '', open: 0, lastId: 0, conv: null, timer: null, lastDay: '' };
    const convsEl = $('#convs'), threadEl = $('#thread'), detailEl = $('#detail');

    async function loadConvs() {
      const j = await get('api/conversations.php?f=' + st.f + '&q=' + encodeURIComponent(st.q));
      if (!j.items) return;
      convsEl.innerHTML = j.items.length ? j.items.map(c => `
        <div class="conv ${c.id == st.open ? 'on' : ''} ${c.unread > 0 ? 'unread' : ''}" data-id="${c.id}">
          <span class="av">${esc((c.name || '#').slice(0, 1).toUpperCase())}</span>
          <span class="rb"><b>${esc(c.label)}${c.from_ad == 1 ? '<span class="dot-ad">AD</span>' : ''}</b><small>${esc(c.last_preview || '')}</small></span>
          <span class="rt">${esc(c.ago)}${c.unread > 0 ? `<span class="badge">${c.unread}</span>` : ''}</span>
        </div>`).join('') : '<p class="muted pad">No chats here yet.</p>';
      const nb = $('#nav-unread');
      if (nb) { nb.textContent = j.unread; nb.style.display = j.unread > 0 ? '' : 'none'; }
    }

    convsEl.addEventListener('click', e => {
      const c = e.target.closest('.conv');
      if (c) openConv(+c.dataset.id);
    });
    $('#ifilter').addEventListener('click', e => {
      const b = e.target.closest('button'); if (!b) return;
      $$('#ifilter button').forEach(x => x.classList.toggle('on', x === b));
      st.f = b.dataset.f; loadConvs();
    });
    let qt; $('#isearch').addEventListener('input', e => { clearTimeout(qt); qt = setTimeout(() => { st.q = e.target.value; loadConvs(); }, 300); });

    function tickFor(m) {
      if (m.direction !== 'out') return '';
      const t = { sent: '✓', delivered: '✓✓', read: '✓✓', failed: '!' }[m.status] || '🕓';
      return `<span class="tick ${m.status === 'read' ? 'read' : ''} ${m.status === 'failed' ? 'failed' : ''}" data-mid="${m.id}">${t}</span>`;
    }
    function msgHtml(m) {
      const day = m.created_at.slice(0, 10);
      let sep = '';
      if (day !== st.lastDay) { st.lastDay = day; sep = `<div class="day">${esc(new Date(day + 'T00:00:00').toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }))}</div>`; }
      const body = m.body || (m.type !== 'text' ? '[' + m.type + ']' : '');
      return sep + `<div class="bubble ${m.direction}" id="m${m.id}">${m.type === 'template' ? '<span class="tl">Template</span>' : ''}${m.type !== 'text' && m.type !== 'template' && m.direction === 'in' ? `<span class="tl">${esc(m.type)}</span>` : ''}${esc(body)}${m.error_text ? `<span class="err">${esc(m.error_text)}</span>` : ''}<span class="meta">${esc(m.time.split(', ')[1] || m.time)}${m.agent ? ' · ' + esc(m.agent) : ''}${tickFor(m)}</span></div>`;
    }

    async function openConv(id) {
      st.open = id; st.lastId = 0; st.lastDay = '';
      history.replaceState(null, '', 'inbox.php?c=' + id);
      $$('.conv').forEach(x => x.classList.toggle('on', +x.dataset.id === id));
      threadEl.innerHTML = '<p class="muted pad">Loading…</p>';
      const j = await get('api/thread.php?c=' + id);
      if (j.error) { threadEl.innerHTML = `<div class="empty slim"><p>${esc(j.error)}</p></div>`; return; }
      st.conv = j.conv;
      renderThread(j);
      renderDetail(j.conv);
      loadConvs();
    }

    function renderThread(j) {
      const c = j.conv;
      const seen = new Set();
      j.messages = j.messages.filter(m => !seen.has(m.id) && seen.add(m.id));
      threadEl.innerHTML = `
        <div class="thead"><div><b>${esc(c.label)}</b><small>+${esc(c.wa_id)} · via ${esc(c.via || '')}</small></div>
          <span class="win ${c.window_open ? 'open' : 'closed'}">${c.window_open ? 'Reply window: ' + c.window_left_h + 'h left' : 'Reply window closed'}</span></div>
        <div class="msgs" id="msgs">${j.messages.map(msgHtml).join('')}</div>
        <div id="compose"></div>`;
      if (j.messages.length) st.lastId = j.messages[j.messages.length - 1].id;
      renderComposer(c.window_open);
      scrollDown();
    }

    function renderComposer(open) {
      const box = $('#compose');
      if (open) {
        box.innerHTML = `<div class="composer"><textarea id="txt" rows="1" placeholder="Type a message (Enter to send, Shift+Enter for new line)"></textarea>
          <button class="btn sm" id="use-tpl" title="Send a template">❏</button><button class="btn primary" id="send">Send</button></div><div id="tplbox"></div>`;
        const txt = $('#txt');
        txt.addEventListener('input', () => { txt.style.height = 'auto'; txt.style.height = Math.min(140, txt.scrollHeight) + 'px'; });
        txt.addEventListener('keydown', e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendText(); } });
        $('#send').onclick = sendText;
        $('#use-tpl').onclick = () => { const b = $('#tplbox'); b.innerHTML ? (b.innerHTML = '') : mountTplPicker(b); };
        txt.focus();
      } else {
        box.innerHTML = `<div class="closed-note">It's been more than 24 hours since this customer last wrote. WhatsApp only allows an approved template until they reply.</div><div id="tplbox"></div>`;
        mountTplPicker($('#tplbox'));
      }
    }

    function mountTplPicker(box) {
      box.appendChild($('#tpl-picker').content.cloneNode(true));
      const firstName = (st.conv.name || '').split(' ')[0];
      let w = null;
      w = tplWire($('#tpl-sel', box), $('#tpl-params', box), $('#tpl-preview', box), {
        defaults: firstName ? [firstName] : [],
        onChange: () => { $('#tpl-send', box).disabled = !w || !w.ready(); },
      });
      $('#tpl-params', box).addEventListener('input', () => { $('#tpl-send', box).disabled = !w.ready(); });
      $('#tpl-send', box).disabled = !w.ready();
      $('#tpl-send', box).onclick = async () => {
        const btn = $('#tpl-send', box); btn.disabled = true;
        const r = await post('api/send.php', { c: st.open, type: 'template', template_id: +$('#tpl-sel', box).value, params: w.values() });
        if (r.error) alert(r.error);
        box.innerHTML = '';
        if (!st.conv.window_open) mountTplPicker(box);
        poll();
      };
    }

    async function sendText() {
      const txt = $('#txt'); const body = txt.value.trim();
      if (!body) return;
      txt.value = ''; txt.style.height = 'auto';
      const r = await post('api/send.php', { c: st.open, type: 'text', body });
      if (r.error) { alert(r.error); txt.value = body; }
      poll();
    }

    let polling = false;
    async function poll() {
      if (!st.open || polling) return;
      polling = true;
      const openId = st.open;
      let j;
      try { j = await get('api/thread.php?c=' + openId + '&after=' + st.lastId); } finally { polling = false; }
      if (!j || j.error || openId !== st.open) return;
      const msgs = $('#msgs');
      if (!msgs) return;
      const fresh = j.messages.filter(m => !document.getElementById('m' + m.id));
      if (fresh.length) {
        const nearBottom = msgs.scrollHeight - msgs.scrollTop - msgs.clientHeight < 120;
        msgs.insertAdjacentHTML('beforeend', fresh.map(msgHtml).join(''));
        if (nearBottom || fresh.some(m => m.direction === 'out')) scrollDown();
      }
      if (j.messages.length) st.lastId = Math.max(st.lastId, j.messages[j.messages.length - 1].id);
      for (const [id, s] of Object.entries(j.statuses || {})) {
        const t = $(`.tick[data-mid="${id}"]`);
        if (t) {
          t.textContent = { sent: '✓', delivered: '✓✓', read: '✓✓', failed: '!' }[s.status] || '🕓';
          t.className = 'tick' + (s.status === 'read' ? ' read' : '') + (s.status === 'failed' ? ' failed' : '');
          const b = $('#m' + id);
          if (s.error && b && !$('.err', b)) b.insertAdjacentHTML('beforeend', `<span class="err">${esc(s.error)}</span>`);
        }
      }
      if (st.conv && j.conv.window_open !== st.conv.window_open) { st.conv = j.conv; renderComposer(j.conv.window_open); }
      st.conv = j.conv;
      const w = $('.win');
      if (w) { w.className = 'win ' + (j.conv.window_open ? 'open' : 'closed'); w.textContent = j.conv.window_open ? 'Reply window: ' + j.conv.window_left_h + 'h left' : 'Reply window closed'; }
    }
    function scrollDown() { const m = $('#msgs'); if (m) m.scrollTop = m.scrollHeight; }

    function renderDetail(c) {
      detailEl.innerHTML = `
        <h3>${esc(c.label)}</h3>
        <p class="muted small">+${esc(c.wa_id)} · ${esc((c.source || '').replace('_', ' '))}</p>
        ${c.ad ? `<h4>Came from a Meta ad</h4><div class="adbox"><b>${esc(c.ad.headline || 'Click-to-WhatsApp ad')}</b>${c.ad.body ? esc(c.ad.body).slice(0, 160) + '<br>' : ''}<span class="muted small">${esc(c.ad.type || '')} ID ${esc(c.ad.id)}</span>${c.ad.url ? `<br><a href="${esc(c.ad.url)}" target="_blank" rel="noopener">View ad ↗</a>` : ''}</div>` : ''}
        <h4>Lead stage</h4>
        <div class="stages">${Object.entries(stages).map(([k, v]) => `<button data-s="${k}" class="${c.lead_stage === k ? 'on st-' + k : ''}">${v}</button>`).join('')}</div>
        <label id="d-junk-wrap" class="${c.lead_stage === 'junk' ? '' : 'hidden'}">Why is it junk?
          <select id="d-junk"><option value="">Choose a reason…</option>${Object.entries(junkReasons).map(([k, v]) => `<option value="${k}" ${c.junk_reason === k ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select>
        </label>
        <h4>Deal value (₹)</h4><input id="d-value" type="number" min="0" step="1" value="${esc(c.lead_value ?? '')}" placeholder="e.g. 45000">
        <h4>Contact</h4>
        <label>Name <input id="d-name" value="${esc(c.name || '')}"></label>
        <label>Email <input id="d-email" value="${esc(c.email || '')}"></label>
        <label>Tags <input id="d-tags" value="${esc(c.tags || '')}" placeholder="comma separated"></label>
        <label class="check"><input type="checkbox" id="d-opt" ${c.opted_in ? 'checked' : ''}> Agreed to marketing messages</label>
        <label>Notes <textarea id="d-notes" rows="4">${esc(c.notes || '')}</textarea></label>
        <p class="muted small" id="d-saved"></p>`;
      const save = async data => {
        const r = await post('api/conversation_update.php', Object.assign({ c: c.id }, data));
        $('#d-saved').textContent = r.error ? r.error : 'Saved';
        setTimeout(() => { const s = $('#d-saved'); if (s) s.textContent = ''; }, 1500);
      };
      $$('.stages button', detailEl).forEach(b => b.onclick = () => {
        $$('.stages button', detailEl).forEach(x => x.className = '');
        b.className = 'on st-' + b.dataset.s; c.lead_stage = b.dataset.s; save({ lead_stage: b.dataset.s });
        $('#d-junk-wrap').classList.toggle('hidden', b.dataset.s !== 'junk');
        if (b.dataset.s !== 'junk') { c.junk_reason = null; $('#d-junk').value = ''; }
      });
      $('#d-junk').onchange = e => { c.junk_reason = e.target.value || null; save({ junk_reason: e.target.value }); };
      $('#d-value').onchange = e => save({ lead_value: e.target.value });
      ['name', 'email', 'tags', 'notes'].forEach(k => $('#d-' + k).onchange = e => save({ [k]: e.target.value }));
      $('#d-opt').onchange = e => save({ opted_in: e.target.checked });
    }

    loadConvs().then(() => {
      const open = +$('#inbox').dataset.open;
      if (open) openConv(open);
    });
    setInterval(loadConvs, 6000);
    setInterval(poll, 3500);
  }

  /* ---------------- Leads kanban ---------------- */
  function kanban() {
    let dragged = null;
    $$('.kcard').forEach(card => {
      card.addEventListener('dragstart', () => { dragged = card; card.classList.add('drag'); });
      card.addEventListener('dragend', () => { card.classList.remove('drag'); dragged = null; });
    });
    $$('.kcol').forEach(col => {
      col.addEventListener('dragover', e => { e.preventDefault(); col.classList.add('over'); });
      col.addEventListener('dragleave', () => col.classList.remove('over'));
      col.addEventListener('drop', async e => {
        e.preventDefault(); col.classList.remove('over');
        if (!dragged) return;
        const from = dragged.closest('.kcol');
        if (from === col) return;
        $('.kbody', col).prepend(dragged);
        const r = await post('api/conversation_update.php', { c: +dragged.dataset.id, lead_stage: col.dataset.stage });
        if (r.error) { alert(r.error); location.reload(); return; }
        [from, col].forEach(k => { const s = $('.khead span', k); s.textContent = $$('.kcard', k).length + (s.textContent.includes('·') ? ' ·' + s.textContent.split('·')[1] : ''); });
      });
    });
  }

  /* ---------------- Templates page preview ---------------- */
  function tplPreview() {
    const body = $('#tpl-body'), out = $('#tpl-live');
    if (!body) return;
    const ex = $('input[name=examples]');
    const upd = () => {
      const vals = (ex.value || '').split('|').map(s => s.trim());
      out.textContent = body.value ? fill(body.value, vals) : 'Your message preview appears here.';
    };
    body.addEventListener('input', upd); ex.addEventListener('input', upd);
  }

  /* ---------------- Broadcasts ---------------- */
  function broadcasts(runId) {
    const sel = $('#bc-tpl');
    if (sel) tplWire(sel, $('#bc-params'), $('#bc-preview'), {
      placeholder: i => i === 1 ? 'e.g. {name}' : 'Value for {{' + i + '}}',
      defaults: ['{name}'], nameSample: 'Priya', empty: 'Preview',
    });
    if (!runId) return;
    const row = $(`.bc-row[data-id="${runId}"]`);
    async function step() {
      const r = await post('api/broadcast_step.php?id=' + runId, {});
      if (row) {
        $('.bc-sent', row).textContent = r.sent ?? 0;
        $('.bc-failed', row).textContent = r.failed ?? 0;
        $('.progress i', row).style.width = (r.total ? Math.round(((+r.sent) + (+r.failed)) * 100 / r.total) : 0) + '%';
      }
      if (r.error && !r.done) { alert(r.error); return; }
      if (r.done) { if (r.error) alert(r.error); setTimeout(() => location.replace('broadcasts.php'), 800); return; }
      setTimeout(step, 400);
    }
    step();
  }

  /* ---------------- Start a chat from Contacts ---------------- */
  function startChat(contactId) {
    const dlg = $('#start-chat');
    if (!dlg) return;
    const sel = $('#sc-tpl');
    const fresh = sel.cloneNode(true); sel.replaceWith(fresh);
    const w = tplWire(fresh, $('#sc-params'), $('#sc-preview'));
    $('#sc-send').onclick = async () => {
      if (!w.ready()) { alert('Choose a template and fill in every variable.'); return; }
      const r = await post('api/send.php', { contact_id: contactId, type: 'template', template_id: +fresh.value, params: w.values() });
      if (r.error) { alert(r.error); return; }
      location.href = 'inbox.php?c=' + r.c;
    };
    dlg.showModal();
  }

  /* ---------------- Embedded Signup ---------------- */
  function embeddedSignup(cfg) {
    let session = {};
    const status = $('#es-status');
    window.addEventListener('message', ev => {
      if (!/facebook\.com$/.test(new URL(ev.origin).hostname)) return;
      try {
        const d = JSON.parse(ev.data);
        if (d.type === 'WA_EMBEDDED_SIGNUP') {
          if (d.event === 'FINISH' || d.event === 'FINISH_ONLY_WABA' || d.event === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING') session = d.data || {};
          if (d.event === 'CANCEL') status.textContent = 'Signup was closed before finishing' + (d.data?.current_step ? ' (at ' + d.data.current_step + ')' : '') + '.';
          if (d.event === 'ERROR') status.textContent = 'Meta reported an error: ' + (d.data?.error_message || 'unknown');
        }
      } catch (e) { /* not ours */ }
    });
    window.fbAsyncInit = () => FB.init({ appId: cfg.appId, autoLogAppEvents: true, xfbml: false, version: cfg.version });
    $('#es-btn').onclick = () => {
      if (!window.FB) { status.textContent = 'Facebook SDK is still loading, try again in a moment.'; return; }
      status.textContent = 'Follow the steps in the Facebook window…';
      FB.login(async resp => {
        const code = resp.authResponse?.code;
        if (!code) { status.textContent = 'Signup was cancelled.'; return; }
        // the message event can arrive just after the callback
        for (let i = 0; i < 20 && !session.waba_id; i++) await new Promise(r => setTimeout(r, 250));
        status.textContent = 'Connecting your number…';
        const r = await post('api/embedded_signup.php', { code, waba_id: session.waba_id, phone_number_id: session.phone_number_id });
        if (r.error) { status.textContent = r.error; return; }
        status.textContent = 'Connected ' + r.number + (r.warnings?.length ? '. Warnings: ' + r.warnings.join('; ') : '') + (r.pin ? '. Two-step PIN set: ' + r.pin + ' (save it)' : '');
        setTimeout(() => { if (cfg.next) location.href = cfg.next; else location.reload(); }, r.pin ? 8000 : 2500);
      }, { config_id: cfg.configId, response_type: 'code', override_default_response_type: true, extras: { setup: {}, sessionInfoVersion: '3' } });
    };
  }

  return { get, post, toggle, inbox, kanban, tplPreview, broadcasts, startChat, embeddedSignup };
})();

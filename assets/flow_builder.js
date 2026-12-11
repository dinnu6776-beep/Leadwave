/* LeadWave Interactive Drag-and-Drop Flow Canvas Engine (Wylto / ManyChat style) */
const FlowStudio = (() => {
  const META = {
    send_message: { title: 'Send Message', ico: '💬', bg: '#e0f2fe', fg: '#0369a1', desc: 'Text, media or template' },
    buttons:      { title: 'Buttons / Menu', ico: '🔘', bg: '#dcfce7', fg: '#15803d', desc: 'Interactive reply choices' },
    question:     { title: 'Ask a Question', ico: '❓', bg: '#fef3c7', fg: '#b45309', desc: 'Save customer reply to field' },
    catalog:      { title: 'Product Catalog', ico: '🛍️', bg: '#fce7f3', fg: '#be185d', desc: 'Shop items + delivery nudge' },
    wa_flow:      { title: 'WhatsApp Form', ico: '📋', bg: '#ede9fe', fg: '#6d28d9', desc: 'Popup address / B2B form' },
    payment_link: { title: 'Collect Payment', ico: '💳', bg: '#d1fae5', fg: '#047857', desc: 'Razorpay UPI link or COD' },
    condition:    { title: 'If / Else Split', ico: '🔀', bg: '#ffedd5', fg: '#c2410c', desc: 'Branch by basket, city or tag' },
    wait:         { title: 'Wait / Delay', ico: '⏱️', bg: '#f1f5f9', fg: '#334155', desc: 'Pause 2h, 24h or until reply' },
    tag_update:   { title: 'Tag / Update Lead', ico: '🏷️', bg: '#e0e7ff', fg: '#3730a3', desc: 'Add tag, B2C/B2B or stage' },
    connect:      { title: 'Google Sheets', ico: '📊', bg: '#dcfce7', fg: '#166534', desc: 'Append row + Meta CAPI' },
    handoff:      { title: 'Assign to Human', ico: '🙋', bg: '#fee2e2', fg: '#b91c1c', desc: 'Alert team & pause bot' },
  };

  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

  let cfg = {};
  let trigger = { type: 'keyword', value: '', test_phone: '' };
  let startNext = '';
  let steps = [];
  let selectedId = null; // 'START' or step.id
  let pan = { x: 60, y: 70, zoom: 1 };
  let dragNode = null;
  let panDrag = null;
  let wireDrag = null; // { fromNodeId, branchKey, startX, startY, curX, curY }
  let quickAddPending = null;

  let viewport, stage, wiresSvg, nodesLayer, inspector, inspTitle, inspBody, quickMenu;

  function init(options) {
    cfg = options;
    steps = Array.isArray(options.steps) ? JSON.parse(JSON.stringify(options.steps)) : [];
    trigger = {
      type: options.trigger_type || 'keyword',
      value: options.trigger_value || '',
      test_phone: options.test_phone || '',
    };
    startNext = steps[0]?.id || '';

    viewport = document.getElementById('wf-viewport');
    stage = document.getElementById('wf-stage');
    wiresSvg = document.getElementById('wf-wires');
    nodesLayer = document.getElementById('wf-nodes');
    inspector = document.getElementById('wf-inspector');
    inspTitle = document.getElementById('wf-insp-title');
    inspBody = document.getElementById('wf-insp-body');
    quickMenu = document.getElementById('wf-quickadd');

    // Auto-layout if any step lacks saved (x, y) canvas coordinates
    if (!steps.length || steps.some(s => typeof s.x !== 'number' || typeof s.y !== 'number')) {
      autoLayout(false);
    }

    bindPaletteDrag();
    bindCanvasInteractions();
    applyTransform();
    renderAll();
    selectNode('START');

    document.getElementById('wf-form').addEventListener('submit', () => {
      syncStepsOrderForEngine();
      document.getElementById('inp-trigger-type').value = trigger.type;
      document.getElementById('inp-trigger-value').value = trigger.value;
      document.getElementById('inp-test-phone').value = trigger.test_phone;
      document.getElementById('inp-steps-json').value = JSON.stringify(steps);
    });
  }

  /* Keep steps[0] equal to the node wired from START so WorkflowEngine starts at the connected node */
  function syncStepsOrderForEngine() {
    if (!startNext) return;
    const idx = steps.findIndex(s => s.id === startNext);
    if (idx > 0) {
      const [first] = steps.splice(idx, 1);
      steps.unshift(first);
    }
  }

  /* Clean Left-to-Right BFS Tree Auto-Layout */
  function autoLayout(rerender = true) {
    const startX = 70, startY = 180;
    startNext = startNext || (steps[0]?.id || '');
    const visited = new Set();
    const levels = {};
    const queue = startNext ? [{ id: startNext, col: 1 }] : [];
    while (queue.length) {
      const { id, col } = queue.shift();
      if (!id || id === 'END' || visited.has(id)) continue;
      visited.add(id);
      (levels[col] = levels[col] || []).push(id);
      const st = steps.find(x => x.id === id);
      if (!st) continue;
      getOutgoingTargets(st).forEach(t => {
        if (t && t !== 'END' && !visited.has(t)) queue.push({ id: t, col: col + 1 });
      });
    }
    // Any unvisited disconnected nodes go in the last column
    let maxCol = Math.max(1, ...Object.keys(levels).map(Number));
    steps.forEach(s => {
      if (!visited.has(s.id)) (levels[++maxCol] = levels[maxCol] || []).push(s.id);
    });
    Object.entries(levels).forEach(([col, ids]) => {
      const c = Number(col);
      ids.forEach((id, rowIdx) => {
        const st = steps.find(x => x.id === id);
        if (st) {
          st.x = startX + c * 350;
          st.y = Math.max(50, startY + (rowIdx - (ids.length - 1) / 2) * 230);
        }
      });
    });
    pan = { x: 50, y: 60, zoom: 0.95 };
    applyTransform();
    if (rerender) renderAll();
  }

  function getOutgoingTargets(s) {
    if (s.type === 'buttons') return (s.choices || []).map(c => c.next);
    if (s.type === 'condition') return [s.true_next, s.false_next];
    if (s.type === 'wait') return [s.next, s.reply_next];
    if (s.type === 'handoff') return [];
    return [s.next];
  }

  function screenToCanvas(clientX, clientY) {
    const rect = viewport.getBoundingClientRect();
    return {
      x: (clientX - rect.left - pan.x) / pan.zoom,
      y: (clientY - rect.top - pan.y) / pan.zoom,
    };
  }

  function applyTransform() {
    stage.style.transform = `translate(${pan.x}px, ${pan.y}px) scale(${pan.zoom})`;
    viewport.style.backgroundPosition = `${pan.x}px ${pan.y}px`;
    viewport.style.backgroundSize = `${22 * pan.zoom}px ${22 * pan.zoom}px`;
    const zEl = document.getElementById('wf-zoom-lbl');
    if (zEl) zEl.textContent = Math.round(pan.zoom * 100) + '%';
  }

  function zoomBy(delta) {
    pan.zoom = Math.min(1.5, Math.max(0.45, +(pan.zoom + delta).toFixed(2)));
    applyTransform();
  }

  function fitView() {
    pan = { x: 50, y: 60, zoom: 0.9 };
    applyTransform();
  }

  /* ---------------- Drag from Left Palette onto Canvas ---------------- */
  function bindPaletteDrag() {
    document.querySelectorAll('.wf-pal-item').forEach(item => {
      item.addEventListener('dragstart', e => {
        e.dataTransfer.setData('text/lw-step-type', item.dataset.type);
        e.dataTransfer.effectAllowed = 'copy';
      });
      // Also allow single-click on palette item to add cleanly to center of view
      item.addEventListener('click', () => {
        const rect = viewport.getBoundingClientRect();
        const pt = screenToCanvas(rect.left + rect.width * 0.48, rect.top + rect.height * 0.42);
        const created = createStep(item.dataset.type, pt.x, pt.y);
        selectNode(created.id);
      });
    });

    viewport.addEventListener('dragover', e => {
      e.preventDefault();
      e.dataTransfer.dropEffect = 'copy';
      viewport.classList.add('drop-hover');
    });
    viewport.addEventListener('dragleave', () => viewport.classList.remove('drop-hover'));
    viewport.addEventListener('drop', e => {
      e.preventDefault();
      viewport.classList.remove('drop-hover');
      const type = e.dataTransfer.getData('text/lw-step-type');
      if (!type || !META[type]) return;
      const pt = screenToCanvas(e.clientX, e.clientY);
      const created = createStep(type, pt.x - 130, pt.y - 30);
      selectNode(created.id);
    });
  }

  function createStep(type, x, y) {
    const id = 's' + Math.random().toString(36).slice(2, 7);
    const meta = META[type] || META.send_message;
    const step = { id, type, label: meta.title, x: Math.round(x), y: Math.round(y), next: 'END' };
    if (type === 'send_message') step.text = 'Hi {first_name}! How can we help you today?';
    if (type === 'buttons') {
      step.text = 'Hi {first_name}! Choose an option below:';
      step.choices = [
        { title: 'Shop Products', next: 'END' },
        { title: 'Talk to Us', next: 'END' },
      ];
    }
    if (type === 'question') { step.text = 'Which city should we deliver to?'; step.save_field = 'city'; }
    if (type === 'catalog') { step.text = 'Tap below to browse our catalog and add items to your basket:'; }
    if (type === 'wa_flow') { step.flow_kind = 'address'; step.text = 'Tap below to fill in your details:'; }
    if (type === 'condition') { step.field = 'cart_subtotal'; step.operator = '>='; step.value = '999'; step.true_next = 'END'; step.false_next = 'END'; }
    if (type === 'wait') { step.wait_minutes = 120; step.stop_on_reply = 0; step.reply_next = 'END'; }
    if (type === 'tag_update') { step.add_tag = 'interested'; step.customer_type = ''; step.lead_stage = 'qualified'; }
    if (type === 'connect') { step.sheet_kind = 'leads'; step.capi_lead = 1; }
    if (type === 'handoff') { step.text = 'Connecting you with a specialist on our team right away!'; delete step.next; }

    steps.push(step);
    if (!startNext) startNext = step.id;
    renderAll();
    return step;
  }

  /* ---------------- Pan, Node Drag & Wire Drag ---------------- */
  function bindCanvasInteractions() {
    viewport.addEventListener('mousedown', e => {
      hideQuickAdd();
      if (e.target === viewport || e.target === stage || e.target === wiresSvg) {
        panDrag = { startX: e.clientX - pan.x, startY: e.clientY - pan.y };
        viewport.classList.add('panning');
      }
    });

    window.addEventListener('mousemove', e => {
      if (panDrag) {
        pan.x = e.clientX - panDrag.startX;
        pan.y = e.clientY - panDrag.startY;
        applyTransform();
        return;
      }
      if (dragNode) {
        const pt = screenToCanvas(e.clientX, e.clientY);
        dragNode.step.x = Math.round(pt.x - dragNode.offX);
        dragNode.step.y = Math.round(pt.y - dragNode.offY);
        dragNode.el.style.left = dragNode.step.x + 'px';
        dragNode.el.style.top = dragNode.step.y + 'px';
        renderWires();
        return;
      }
      if (wireDrag) {
        const pt = screenToCanvas(e.clientX, e.clientY);
        wireDrag.curX = pt.x;
        wireDrag.curY = pt.y;
        renderWires();
      }
    });

    window.addEventListener('mouseup', e => {
      if (panDrag) {
        panDrag = null;
        viewport.classList.remove('panning');
      }
      if (dragNode) {
        dragNode = null;
      }
      if (wireDrag) {
        const inPort = e.target.closest?.('.wf-port-in');
        const targetCard = e.target.closest?.('.wf-node:not(.start-node)');
        const targetId = inPort?.dataset.nodeId || targetCard?.dataset.id;
        if (targetId && targetId !== wireDrag.fromNodeId) {
          assignConnection(wireDrag.fromNodeId, wireDrag.branchKey, targetId);
          wireDrag = null;
          renderAll();
        } else if (!inPort && !targetCard) {
          // Dropped wire onto empty canvas -> open Quick-Add menu right at cursor!
          quickAddPending = { ...wireDrag, clientX: e.clientX, clientY: e.clientY };
          wireDrag = null;
          renderWires();
          showQuickAdd(e.clientX, e.clientY);
        } else {
          wireDrag = null;
          renderWires();
        }
      }
    });

    // Mousewheel zoom (Ctrl/Cmd + wheel or trackpad pinch, or gentle scroll zoom)
    viewport.addEventListener('wheel', e => {
      e.preventDefault();
      if (e.ctrlKey || e.metaKey) {
        zoomBy(e.deltaY < 0 ? 0.08 : -0.08);
      } else {
        pan.x -= e.deltaX;
        pan.y -= e.deltaY;
        applyTransform();
      }
    }, { passive: false });
  }

  function showQuickAdd(clientX, clientY) {
    quickMenu.classList.remove('hidden');
    quickMenu.style.left = Math.min(window.innerWidth - 240, clientX) + 'px';
    quickMenu.style.top = Math.min(window.innerHeight - 340, clientY) + 'px';
  }
  function hideQuickAdd() {
    quickMenu?.classList.add('hidden');
    quickAddPending = null;
  }
  function quickPick(type) {
    if (!quickAddPending) return;
    const pt = screenToCanvas(quickAddPending.clientX, quickAddPending.clientY);
    const created = createStep(type, pt.x - 20, pt.y - 30);
    assignConnection(quickAddPending.fromNodeId, quickAddPending.branchKey, created.id);
    hideQuickAdd();
    renderAll();
    selectNode(created.id);
  }

  function assignConnection(fromNodeId, branchKey, targetId) {
    if (fromNodeId === 'START') {
      startNext = targetId === 'END' ? '' : targetId;
      return;
    }
    const st = steps.find(x => x.id === fromNodeId);
    if (!st) return;
    if (branchKey.startsWith('choice:')) {
      const ci = +branchKey.split(':')[1];
      if (st.choices && st.choices[ci]) st.choices[ci].next = targetId;
    } else {
      st[branchKey] = targetId;
    }
  }

  /* ---------------- Render Nodes & Smooth Bezier Wires ---------------- */
  function renderAll() {
    renderNodes();
    requestAnimationFrame(renderWires);
    if (selectedId) renderInspector(selectedId);
  }

  function summarizeStep(s) {
    if (s.type === 'send_message') {
      const fname = s.media_url ? String(s.media_url).split('/').pop().split('?')[0] : '';
      const att = fname ? `<div style="font-size:11px;font-weight:600;color:#0369a1;margin-bottom:4px">📎 ${esc(fname)}</div>` : '';
      return `<div class="wf-wa-preview">${att}<div class="wf-wa-bubble">${esc(s.text || 'Click to write message…')}</div></div>`;
    }
    if (s.type === 'buttons' || s.type === 'question') {
      return `<div class="wf-wa-preview"><div class="wf-wa-bubble">${esc(s.text || 'Click to write message…')}</div></div>`;
    }
    if (s.type === 'catalog') {
      return s.category
        ? `<div class="muted">🛍️ Sends <b>${esc(s.category)}</b> catalog + free-delivery nudge</div>`
        : `<div class="muted">🛍️ Sends interactive product catalog + free-delivery nudge</div>`;
    }
    if (s.type === 'wa_flow') return `<div class="muted">📋 Opens <b>${s.flow_kind === 'b2b_qualifier' ? 'B2B Wholesale Qualifier' : 'Delivery Address'}</b> popup form</div>`;
    if (s.type === 'payment_link') return `<div class="muted">💳 Sends order summary + Razorpay UPI Link &amp; COD buttons</div>`;
    if (s.type === 'condition') return `<div>If <code>${esc(s.field)} ${esc(s.operator)} ${esc(s.value)}</code></div>`;
    if (s.type === 'wait') {
      const m = +(s.wait_minutes || 120);
      const lbl = m >= 1440 ? (Math.round(m / 144) / 10) + ' day(s)' : (m >= 60 ? (Math.round(m / 6) / 10) + ' hour(s)' : m + ' min');
      return `<div>⏱️ Pause for <b>${lbl}</b></div>`;
    }
    if (s.type === 'tag_update') {
      const bits = [];
      if (s.add_tag) bits.push('+Tag: ' + s.add_tag);
      if (s.customer_type) bits.push(s.customer_type.toUpperCase());
      if (s.lead_stage) bits.push('Stage → ' + s.lead_stage);
      return `<div>${esc(bits.join(' · ') || 'Update contact tags & attributes')}</div>`;
    }
    if (s.type === 'connect') return `<div>📊 Append row to <b>Google Sheets (${esc(s.sheet_kind || 'leads')})</b>${s.capi_lead ? ' + Meta CAPI' : ''}</div>`;
    if (s.type === 'handoff') return `<div>🙋 Assign to agent, pause bot 24h &amp; alert Sales Rep</div>`;
    return '';
  }

  function renderBranchesHtml(s) {
    if (s.type === 'buttons') {
      const ch = s.choices || [];
      return `<div class="wf-branches">` + ch.map((c, ci) => `
        <div class="wf-branch-row">
          <span class="wf-branch-pill">🔘 ${esc(c.title || 'Button ' + (ci + 1))}</span>
          <span class="wf-port wf-port-out" data-node-id="${esc(s.id)}" data-branch="choice:${ci}" title="Drag to connect"></span>
        </div>`).join('') + `</div>`;
    }
    if (s.type === 'condition') {
      return `<div class="wf-branches">
        <div class="wf-branch-row"><span class="wf-branch-pill yes">✓ Yes (Matches)</span><span class="wf-port wf-port-out" data-node-id="${esc(s.id)}" data-branch="true_next"></span></div>
        <div class="wf-branch-row"><span class="wf-branch-pill no">✕ No (Otherwise)</span><span class="wf-port wf-port-out" data-node-id="${esc(s.id)}" data-branch="false_next"></span></div>
      </div>`;
    }
    if (s.type === 'wait') {
      return `<div class="wf-branches">
        <div class="wf-branch-row"><span class="wf-branch-pill">⏱️ Timer Completed</span><span class="wf-port wf-port-out" data-node-id="${esc(s.id)}" data-branch="next"></span></div>
        ${s.stop_on_reply ? '' : `<div class="wf-branch-row"><span class="wf-branch-pill yes">💬 Customer Replied Early</span><span class="wf-port wf-port-out" data-node-id="${esc(s.id)}" data-branch="reply_next"></span></div>`}
      </div>`;
    }
    if (s.type === 'handoff') return '';
    return `<span class="wf-port wf-port-out single" data-node-id="${esc(s.id)}" data-branch="next" title="Drag to connect next step"></span>`;
  }

  function renderNodes() {
    const trigSummary = {
      keyword: trigger.value ? `Keywords: <b>${esc(trigger.value)}</b>` : 'Any incoming keyword',
      ctwa_ad: trigger.value ? `Meta Ad matching: <b>${esc(trigger.value)}</b>` : 'Any Click-to-WhatsApp Ad',
      broadcast_reply: 'When customer replies to a Broadcast',
      tag_added: trigger.value ? `When tag <b>${esc(trigger.value)}</b> is added` : 'When a tag is added',
      manual: 'Triggered from Inbox or Automation',
    }[trigger.type] || trigger.type;

    let html = `
      <div class="wf-node start-node ${selectedId === 'START' ? 'selected' : ''}" id="wfnode-START" data-id="START" style="left:60px;top:170px">
        <div class="wf-node-head" style="background:#f0fdf4">
          <span class="wf-node-ico" style="background:#dcfce7;color:#15803d">⚡</span>
          <span class="wf-node-title">When Flow Starts</span>
        </div>
        <div class="wf-node-body">${trigSummary}</div>
        <span class="wf-port wf-port-out single" data-node-id="START" data-branch="next" title="Drag to first step"></span>
      </div>`;

    steps.forEach(s => {
      const m = META[s.type] || META.send_message;
      const st = (cfg.stats && cfg.stats[s.id]) || { entered: 0, completed: 0, dropped: 0 };
      html += `
        <div class="wf-node ${selectedId === s.id ? 'selected' : ''}" id="wfnode-${esc(s.id)}" data-id="${esc(s.id)}" style="left:${s.x}px;top:${s.y}px">
          <span class="wf-port wf-port-in" data-node-id="${esc(s.id)}" title="Drop wire here"></span>
          <div class="wf-node-head" data-drag="${esc(s.id)}">
            <span class="wf-node-ico" style="background:${m.bg};color:${m.fg}">${m.ico}</span>
            <span class="wf-node-title">${esc(s.label || m.title)}</span>
            <button type="button" class="wf-node-del" data-del="${esc(s.id)}" title="Delete step">✕</button>
          </div>
          <div class="wf-node-body">${summarizeStep(s)}</div>
          ${renderBranchesHtml(s)}
          <div class="wf-node-stats">
            <span>In <b>${st.entered || 0}</b></span>
            <span>Done <b>${st.completed || 0}</b></span>
            <span>Drop <b>${st.dropped || 0}</b></span>
          </div>
        </div>`;
    });

    nodesLayer.innerHTML = html;

    // Bind node selection, dragging, deleting, and output-port wire drawing
    nodesLayer.querySelectorAll('.wf-node').forEach(el => {
      el.addEventListener('mousedown', e => {
        if (e.target.closest('.wf-port') || e.target.closest('.wf-node-del')) return;
        const id = el.dataset.id;
        selectNode(id);
        if (id !== 'START' && e.target.closest('.wf-node-head')) {
          const st = steps.find(x => x.id === id);
          const pt = screenToCanvas(e.clientX, e.clientY);
          dragNode = { step: st, el, offX: pt.x - st.x, offY: pt.y - st.y };
          e.stopPropagation();
        }
      });
    });

    nodesLayer.querySelectorAll('.wf-node-del').forEach(btn => {
      btn.addEventListener('click', e => {
        e.stopPropagation();
        deleteStep(btn.dataset.del);
      });
    });

    nodesLayer.querySelectorAll('.wf-port-out').forEach(port => {
      port.addEventListener('mousedown', e => {
        e.stopPropagation();
        const pos = portCenter(port);
        wireDrag = {
          fromNodeId: port.dataset.nodeId,
          branchKey: port.dataset.branch,
          startX: pos.x,
          startY: pos.y,
          curX: pos.x,
          curY: pos.y,
        };
      });
    });
  }

  function portCenter(portEl) {
    const r = portEl.getBoundingClientRect();
    return screenToCanvas(r.left + r.width / 2, r.top + r.height / 2);
  }

  function bezierPath(x1, y1, x2, y2) {
    const dx = Math.max(60, Math.abs(x2 - x1) * 0.5);
    return `M ${x1} ${y1} C ${x1 + dx} ${y1}, ${x2 - dx} ${y2}, ${x2} ${y2}`;
  }

  function renderWires() {
    const edges = [];
    if (startNext && startNext !== 'END') {
      edges.push({ from: 'START', branch: 'next', to: startNext, color: '#16a34a' });
    }
    steps.forEach(s => {
      if (s.type === 'buttons') {
        (s.choices || []).forEach((c, ci) => {
          if (c.next && c.next !== 'END') edges.push({ from: s.id, branch: 'choice:' + ci, to: c.next });
        });
      } else if (s.type === 'condition') {
        if (s.true_next && s.true_next !== 'END') edges.push({ from: s.id, branch: 'true_next', to: s.true_next, color: '#16a34a' });
        if (s.false_next && s.false_next !== 'END') edges.push({ from: s.id, branch: 'false_next', to: s.false_next, color: '#dc2626' });
      } else if (s.type === 'wait') {
        if (s.next && s.next !== 'END') edges.push({ from: s.id, branch: 'next', to: s.next });
        if (!s.stop_on_reply && s.reply_next && s.reply_next !== 'END') edges.push({ from: s.id, branch: 'reply_next', to: s.reply_next, color: '#16a34a' });
      } else if (s.type !== 'handoff' && s.next && s.next !== 'END') {
        edges.push({ from: s.id, branch: 'next', to: s.next });
      }
    });

    let svg = '';
    edges.forEach((ed, idx) => {
      const outEl = nodesLayer.querySelector(`.wf-port-out[data-node-id="${ed.from}"][data-branch="${ed.branch}"]`);
      const inEl = nodesLayer.querySelector(`.wf-port-in[data-node-id="${ed.to}"]`);
      if (!outEl || !inEl) return;
      const p1 = portCenter(outEl);
      const p2 = portCenter(inEl);
      const d = bezierPath(p1.x, p1.y, p2.x, p2.y);
      const mx = (p1.x + p2.x) / 2;
      const my = (p1.y + p2.y) / 2;
      svg += `<g class="wf-wire-group" data-from="${esc(ed.from)}" data-branch="${esc(ed.branch)}">
        <path class="wf-wire-hit" d="${d}"></path>
        <path class="wf-wire" d="${d}" ${ed.color ? ` style="stroke:${ed.color}"` : ''}></path>
        <g class="wf-wire-del" transform="translate(${mx},${my})">
          <circle r="10" fill="#fff" stroke="#ef4444" stroke-width="1.5"></circle>
          <text x="0" y="3.5" text-anchor="middle" font-size="11" fill="#ef4444" font-weight="700">✕</text>
        </g>
      </g>`;
    });

    if (wireDrag) {
      svg += `<path class="wf-wire-temp" d="${bezierPath(wireDrag.startX, wireDrag.startY, wireDrag.curX, wireDrag.curY)}"></path>`;
    }

    wiresSvg.innerHTML = svg;
    wiresSvg.querySelectorAll('.wf-wire-group').forEach(g => {
      g.addEventListener('click', e => {
        e.stopPropagation();
        assignConnection(g.dataset.from, g.dataset.branch, 'END');
        renderAll();
      });
    });
  }

  function deleteStep(id) {
    if (steps.length <= 1) { alert('A workflow needs at least one step.'); return; }
    steps = steps.filter(s => s.id !== id);
    if (startNext === id) startNext = steps[0]?.id || '';
    steps.forEach(s => {
      if (s.next === id) s.next = 'END';
      if (s.true_next === id) s.true_next = 'END';
      if (s.false_next === id) s.false_next = 'END';
      if (s.reply_next === id) s.reply_next = 'END';
      (s.choices || []).forEach(c => { if (c.next === id) c.next = 'END'; });
    });
    if (selectedId === id) selectedId = 'START';
    renderAll();
  }

  /* ---------------- Right Slide-In Inspector ---------------- */
  function selectNode(id) {
    selectedId = id;
    nodesLayer.querySelectorAll('.wf-node').forEach(n => n.classList.toggle('selected', n.dataset.id === id));
    inspector.classList.remove('closed');
    renderInspector(id);
  }

  function varChipsHtml(targetInputId) {
    const vars = [
      ['First Name', '{first_name}'],
      ['City', '{city}'],
      ['Ad Headline', '{ad_headline}'],
      ['Basket Total', '{cart_total}'],
      ['Free Ship Threshold', '{free_shipping_threshold}'],
      ['Business Name', '{brand}'],
    ];
    return `<div class="wf-var-chips">` + vars.map(([lbl, tok]) =>
      `<button type="button" class="wf-var-chip" onclick="FlowStudio.insertVar('${targetInputId}','${tok}')">+ ${lbl}</button>`
    ).join('') + `</div>`;
  }

  function insertVar(inputId, tok) {
    const el = document.getElementById(inputId);
    if (!el) return;
    const start = el.selectionStart ?? el.value.length;
    const end = el.selectionEnd ?? el.value.length;
    el.value = el.value.slice(0, start) + tok + el.value.slice(end);
    el.dispatchEvent(new Event('input'));
    el.focus();
  }

  function renderInspector(id) {
    if (id === 'START') {
      inspTitle.textContent = '⚡ Start Trigger';
      inspBody.innerHTML = `
        <label>When should this chatbot start?
          <select id="in-trig-type">
            <option value="keyword" ${trigger.type==='keyword'?'selected':''}>Customer sends a Keyword (e.g. HI, ORDER)</option>
            <option value="ctwa_ad" ${trigger.type==='ctwa_ad'?'selected':''}>Customer clicks a Meta / Instagram Ad</option>
            <option value="broadcast_reply" ${trigger.type==='broadcast_reply'?'selected':''}>Customer replies to a Broadcast</option>
            <option value="tag_added" ${trigger.type==='tag_added'?'selected':''}>A Tag is added to Contact</option>
            <option value="manual" ${trigger.type==='manual'?'selected':''}>Started manually from Inbox or Automation</option>
          </select>
        </label>
        <label>${trigger.type==='ctwa_ad' ? 'Match Ad Headline, Pre-filled Text, or Ad ID (empty = ALL ads)' : 'Matching Keywords or Phrases (comma-separated)'}
          <input id="in-trig-val" value="${esc(trigger.value)}" placeholder="${trigger.type==='ctwa_ad' ? 'e.g. Festive Masala, sample kit' : 'e.g. WHOLESALE, RATE CARD, ORDER, HI'}">
        </label>
        <hr style="border:0;border-top:1px solid var(--line);margin:16px 0">
        <label>Safe Test WhatsApp Number (for "Test on my number" mode)
          <input id="in-test-ph" value="${esc(trigger.test_phone)}" placeholder="91 98765 43210">
        </label>
        <p class="muted small">Tip: Drag a wire from the green <b>●</b> dot on the Start card to whichever step should run first.</p>`;
      document.getElementById('in-trig-type').onchange = e => { trigger.type = e.target.value; renderNodes(); renderWires(); renderInspector('START'); };
      document.getElementById('in-trig-val').oninput = e => { trigger.value = e.target.value; renderNodes(); renderWires(); };
      document.getElementById('in-test-ph').oninput = e => { trigger.test_phone = e.target.value; };
      return;
    }

    const s = steps.find(x => x.id === id);
    if (!s) return;
    const m = META[s.type] || META.send_message;
    inspTitle.textContent = m.ico + ' ' + m.title;

    let html = `<label>Card title <input id="in-lbl" value="${esc(s.label || m.title)}"></label>`;

    if (s.type === 'send_message') {
      html += `<label>WhatsApp message <textarea id="in-txt" rows="4">${esc(s.text || '')}</textarea></label>
        ${varChipsHtml('in-txt')}
        <label>Attach PDF / Image / MP4 (sent natively in WhatsApp)
          <input id="in-media" value="${esc(s.media_url || '')}" placeholder="Upload below or paste /uploads/tpl/...">
        </label>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:-4px 0 10px">
          <input type="file" id="in-media-file" accept=".pdf,.jpg,.jpeg,.png,.webp,.mp4" style="display:none">
          <button type="button" class="btn sm" id="in-media-upload">📎 Upload PDF / Image</button>
          ${s.media_url ? '<button type="button" class="btn sm" id="in-media-clear">Clear</button>' : ''}
          <span id="in-media-status" class="muted small"></span>
        </div>
        <label>If 24-hour window is closed, send approved Template instead:
          <select id="in-tpl"><option value="0">None</option>${(cfg.templates || []).map(t => `<option value="${t.id}" ${+s.template_id===+t.id?'selected':''}>${esc(t.name)} (${esc(t.category)})</option>`).join('')}</select>
        </label>`;
    } else if (s.type === 'buttons') {
      const ch = s.choices || [];
      html += `<label>Message shown above buttons <textarea id="in-txt" rows="3">${esc(s.text || '')}</textarea></label>
        ${varChipsHtml('in-txt')}
        <label>Interactive Buttons / Menu Items <small class="muted">(1–3 = Reply Buttons, 4–10 = List Menu)</small></label>
        <div id="in-choices">
          ${ch.map((c, ci) => `<div class="wf-choice-item">
            <input value="${esc(c.title || '')}" maxlength="24" placeholder="Button text (max 20 chars)" data-ci="${ci}">
            <button type="button" class="btn sm danger" data-delci="${ci}">✕</button>
          </div>`).join('')}
        </div>
        <button type="button" class="btn sm" id="in-addchoice" style="margin-top:4px">+ Add button branch</button>
        <p class="muted small" style="margin-top:12px">Each button creates its own <b>●</b> dot on the card—drag a wire from each button to its destination card!</p>`;
    } else if (s.type === 'question') {
      html += `<label>Question to ask customer <textarea id="in-txt" rows="3">${esc(s.text || '')}</textarea></label>
        ${varChipsHtml('in-txt')}
        <label>Save customer's reply into field
          <select id="in-savefld">
            ${[['name','Customer Name'],['city','City'],['pincode','Pincode'],['address','Delivery Address'],['email','Email'],['custom.business_name','Business / Shop Name'],['custom.products_needed','Products Needed'],['custom.monthly_volume','Monthly Volume']].map(([k,l]) => `<option value="${k}" ${s.save_field===k?'selected':''}>${l} (${k})</option>`).join('')}
          </select>
        </label>`;
    } else if (s.type === 'catalog') {
      const catOpts = (cfg.categories || []).map(c => `<option value="${esc(c)}">`).join('');
      html += `<label>Filter by Product Category <small class="muted">(optional — leave blank for all)</small>
          <input id="in-cat" list="wf-cat-list" value="${esc(s.category || '')}" placeholder="All products (or e.g. Spices, Dry Fruits)">
          <datalist id="wf-cat-list">${catOpts}</datalist>
        </label>
        <label>Message shown with product catalog <textarea id="in-txt" rows="3">${esc(s.text || '')}</textarea></label>
        <p class="muted small">Automatically shows matching in-stock products, merges selected items into the customer's basket, suggests a 1-tap add-on if below your Free-Delivery threshold, and moves along the wire once they tap <b>Proceed to Checkout</b>.</p>`;
    } else if (s.type === 'wa_flow') {
      html += `<label>Form type
          <select id="in-fkind">
            <option value="address" ${s.flow_kind!=='b2b_qualifier'?'selected':''}>Delivery Address Form (Name, Street, Pincode, Landmark)</option>
            <option value="b2b_qualifier" ${s.flow_kind==='b2b_qualifier'?'selected':''}>B2B Wholesale Qualifier (Shop, City, Items, Volume)</option>
          </select>
        </label>
        <label>Specific published WhatsApp Flow (optional)
          <select id="in-fid"><option value="0">Auto-select (with smart chat fallback)</option>${(cfg.waFlows || []).map(f => `<option value="${f.id}" ${+s.flow_id===+f.id?'selected':''}>${esc(f.name)} (${esc(f.status)})</option>`).join('')}</select>
        </label>
        <label>Prompt text <textarea id="in-txt" rows="2">${esc(s.text || '')}</textarea></label>`;
    } else if (s.type === 'condition') {
      html += `<label>Check this value
          <select id="in-cfield">
            ${[['cart_subtotal','Basket Subtotal (₹)'],['customer_type','Customer Type (b2c / b2b)'],['city','City'],['pincode','Pincode'],['tags','Contact Tags'],['ad_headline','Ad Headline'],['business_open','Within Business Hours']].map(([k,l])=>`<option value="${k}" ${s.field===k?'selected':''}>${l}</option>`).join('')}
          </select>
        </label>
        <label>Comparison
          <select id="in-cop">
            ${[['>=','is at least (>=)'],['<','is less than (<)'],['=','equals (=)'],['!=','does not equal (!=)'],['contains','contains word'],['starts_with','starts with']].map(([k,l])=>`<option value="${k}" ${s.operator===k?'selected':''}>${l}</option>`).join('')}
          </select>
        </label>
        <label>Target value <input id="in-cval" value="${esc(s.value || '')}" placeholder="e.g. 999 or 500"></label>
        <p class="muted small">Connect the green <b>✓ Yes</b> dot and red <b>✕ No</b> dot on the card to different paths.</p>`;
    } else if (s.type === 'wait') {
      html += `<label>Wait duration (in minutes)
          <input type="number" id="in-wait" min="1" value="${+(s.wait_minutes || 120)}">
        </label>
        <div class="wf-var-chips">
          <button type="button" class="wf-var-chip" onclick="document.getElementById('in-wait').value=120;document.getElementById('in-wait').dispatchEvent(new Event('input'))">2 Hours</button>
          <button type="button" class="wf-var-chip" onclick="document.getElementById('in-wait').value=1440;document.getElementById('in-wait').dispatchEvent(new Event('input'))">24 Hours</button>
          <button type="button" class="wf-var-chip" onclick="document.getElementById('in-wait').value=2880;document.getElementById('in-wait').dispatchEvent(new Event('input'))">2 Days</button>
          <button type="button" class="wf-var-chip" onclick="document.getElementById('in-wait').value=7200;document.getElementById('in-wait').dispatchEvent(new Event('input'))">5 Days</button>
        </div>
        <label class="check"><input type="checkbox" id="in-stoprep" ${s.stop_on_reply ? 'checked' : ''}> Stop sequence immediately if customer replies</label>`;
    } else if (s.type === 'tag_update') {
      html += `<label>Add Tag <input id="in-addtag" value="${esc(s.add_tag || '')}" placeholder="e.g. b2b-qualified"></label>
        <label>Remove Tag <input id="in-remtag" value="${esc(s.remove_tag || '')}"></label>
        <label>Set Customer Type
          <select id="in-ctype"><option value="">Keep current</option><option value="b2c" ${s.customer_type==='b2c'?'selected':''}>B2C (Household)</option><option value="b2b" ${s.customer_type==='b2b'?'selected':''}>B2B (Wholesale / Business)</option></select>
        </label>
        <label>Move Lead Pipeline Stage
          <select id="in-stage"><option value="">Keep current</option>${['new','contacted','qualified','site_visit','won','lost','junk'].map(st=>`<option value="${st}" ${s.lead_stage===st?'selected':''}>${st.replace('_',' ').toUpperCase()}</option>`).join('')}</select>
        </label>`;
    } else if (s.type === 'payment_link') {
      html += `<p class="muted small">Automatically calculates basket + shipping, offers <b>Pay Online (Razorpay UPI / Card)</b> and/or <b>Cash on Delivery</b>, confirms the order on payment, and continues along the wire.</p>`;
    } else if (s.type === 'connect') {
      html += `<label>Google Sheet tab
          <select id="in-shkind"><option value="leads" ${s.sheet_kind!=='orders'?'selected':''}>Leads tab</option><option value="orders" ${s.sheet_kind==='orders'?'selected':''}>Orders tab</option></select>
        </label>
        <label>Custom Webhook URL (leave blank to use workspace Google Sheet)
          <input id="in-whurl" value="${esc(s.webhook_url || '')}" placeholder="https://...">
        </label>
        <label class="check"><input type="checkbox" id="in-capi" ${s.capi_lead ? 'checked' : ''}> Send conversion event to Meta Ads (CAPI)</label>`;
    } else if (s.type === 'handoff') {
      html += `<label>Message sent to customer when handing over <textarea id="in-txt" rows="3">${esc(s.text || '')}</textarea></label>
        <p class="muted small">Assigns chat to your team (Round-Robin), pauses automated bots for 24h, and sends an instant WhatsApp alert to your Sales Rep number.</p>`;
    }

    inspBody.innerHTML = html;

    // Wire live inspector bindings -> immediately refresh visual card on canvas!
    const refreshCard = () => { renderNodes(); renderWires(); };
    if (document.getElementById('in-lbl')) document.getElementById('in-lbl').oninput = e => { s.label = e.target.value; refreshCard(); };
    if (document.getElementById('in-txt')) document.getElementById('in-txt').oninput = e => { s.text = e.target.value; refreshCard(); };
    if (document.getElementById('in-media')) document.getElementById('in-media').oninput = e => { s.media_url = e.target.value; refreshCard(); };
    if (document.getElementById('in-media-upload')) {
      const fileInp = document.getElementById('in-media-file');
      const statusEl = document.getElementById('in-media-status');
      document.getElementById('in-media-upload').onclick = () => fileInp?.click();
      fileInp.onchange = async () => {
        const f = fileInp.files && fileInp.files[0];
        if (!f) return;
        const fd = new FormData();
        fd.append('_csrf', document.querySelector('meta[name="csrf"]')?.content || '');
        fd.append('file', f);
        if (statusEl) statusEl.textContent = 'Uploading…';
        try {
          const r = await fetch('api/workflow_media.php', { method: 'POST', body: fd });
          const j = await r.json().catch(() => ({}));
          if (!r.ok || !j.ok) {
            if (statusEl) statusEl.textContent = j.error || 'Upload failed';
            return;
          }
          s.media_url = j.url;
          const mInp = document.getElementById('in-media');
          if (mInp) mInp.value = j.url;
          refreshCard();
          renderInspector(s.id);
          const st2 = document.getElementById('in-media-status');
          if (st2) st2.textContent = 'Uploaded ' + j.filename;
        } catch (err) {
          if (statusEl) statusEl.textContent = 'Network error uploading file';
        }
      };
    }
    if (document.getElementById('in-media-clear')) {
      document.getElementById('in-media-clear').onclick = () => {
        s.media_url = '';
        refreshCard();
        renderInspector(s.id);
      };
    }
    if (document.getElementById('in-cat')) document.getElementById('in-cat').oninput = e => { s.category = e.target.value; refreshCard(); };
    if (document.getElementById('in-tpl')) document.getElementById('in-tpl').onchange = e => { s.template_id = +e.target.value || 0; };
    if (document.getElementById('in-savefld')) document.getElementById('in-savefld').onchange = e => { s.save_field = e.target.value; };
    if (document.getElementById('in-fkind')) document.getElementById('in-fkind').onchange = e => { s.flow_kind = e.target.value; refreshCard(); };
    if (document.getElementById('in-fid')) document.getElementById('in-fid').onchange = e => { s.flow_id = +e.target.value || 0; };
    if (document.getElementById('in-cfield')) document.getElementById('in-cfield').onchange = e => { s.field = e.target.value; refreshCard(); };
    if (document.getElementById('in-cop')) document.getElementById('in-cop').onchange = e => { s.operator = e.target.value; refreshCard(); };
    if (document.getElementById('in-cval')) document.getElementById('in-cval').oninput = e => { s.value = e.target.value; refreshCard(); };
    if (document.getElementById('in-wait')) document.getElementById('in-wait').oninput = e => { s.wait_minutes = Math.max(1, +e.target.value || 60); refreshCard(); };
    if (document.getElementById('in-stoprep')) document.getElementById('in-stoprep').onchange = e => { s.stop_on_reply = e.target.checked ? 1 : 0; refreshCard(); };
    if (document.getElementById('in-addtag')) document.getElementById('in-addtag').oninput = e => { s.add_tag = e.target.value; refreshCard(); };
    if (document.getElementById('in-remtag')) document.getElementById('in-remtag').oninput = e => { s.remove_tag = e.target.value; };
    if (document.getElementById('in-ctype')) document.getElementById('in-ctype').onchange = e => { s.customer_type = e.target.value; refreshCard(); };
    if (document.getElementById('in-stage')) document.getElementById('in-stage').onchange = e => { s.lead_stage = e.target.value; refreshCard(); };
    if (document.getElementById('in-shkind')) document.getElementById('in-shkind').onchange = e => { s.sheet_kind = e.target.value; refreshCard(); };
    if (document.getElementById('in-whurl')) document.getElementById('in-whurl').oninput = e => { s.webhook_url = e.target.value; };
    if (document.getElementById('in-capi')) document.getElementById('in-capi').onchange = e => { s.capi_lead = e.target.checked ? 1 : 0; refreshCard(); };

    if (s.type === 'buttons') {
      inspBody.querySelectorAll('input[data-ci]').forEach(inp => {
        inp.oninput = () => { s.choices[+inp.dataset.ci].title = inp.value; refreshCard(); };
      });
      inspBody.querySelectorAll('button[data-delci]').forEach(btn => {
        btn.onclick = () => { s.choices.splice(+btn.dataset.delci, 1); refreshCard(); renderInspector(s.id); };
      });
      document.getElementById('in-addchoice').onclick = () => {
        (s.choices = s.choices || []).push({ title: 'New Option', next: 'END' });
        refreshCard();
        renderInspector(s.id);
      };
    }
  }

  return { init, zoomBy, fitView, autoLayout, quickPick, insertVar, META };
})();

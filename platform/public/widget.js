// AI Sales embed widget. No secrets: public_id only, tenant resolved server-side.
(function () {
  var script = document.currentScript;
  var publicId = script.dataset.publicId;
  var api = (script.dataset.apiBase || new URL(script.src).origin) + '/api/widget/' + publicId;
  var tokenKey = 'aisales:' + publicId;
  var state = JSON.parse(localStorage.getItem(tokenKey) || 'null');
  var lastId = 0, seen = {}, pollTimer = null;
  var box = document.createElement('div');
  box.style.cssText = 'position:fixed;right:16px;bottom:16px;width:min(320px,calc(100vw - 32px));box-sizing:border-box;font-family:sans-serif;z-index:99999';
  box.innerHTML = '<button type="button" aria-label="Open chat" style="width:100%;padding:10px;box-sizing:border-box">Chat with us</button>' +
    '<div style="display:none;background:#fff;border:1px solid #ccc;padding:8px;box-sizing:border-box">' +
    '<div class="msgs" aria-live="polite" style="height:200px;overflow:auto;overflow-x:hidden;word-break:break-word"></div>' +
    '<div style="display:flex;gap:4px"><input aria-label="Message" style="flex:1;min-width:0;box-sizing:border-box" placeholder="Ask about a product…">' +
    '<button type="button" class="send">Send</button></div></div>';
  document.body.appendChild(box);
  var panel = box.children[1], msgs = panel.querySelector('.msgs'), input = panel.querySelector('input');
  function render(m) {
    if (seen[m.id]) return;
    seen[m.id] = true;
    if (m.id > lastId) lastId = m.id;
    var d = document.createElement('div');
    d.textContent = (m.role === 'visitor' ? 'You: ' : 'Shop: ') + m.body;
    msgs.appendChild(d);
    msgs.scrollTop = msgs.scrollHeight;
  }
  async function poll() {
    if (!state) return;
    try {
      var r = await fetch(api + '/conversations/' + state.conversation_id + '/messages?after_id=' + lastId,
        { headers: { 'X-Visitor-Token': state.visitor_token } });
      if (!r.ok) return;
      var d = await r.json();
      (d.messages || []).forEach(render);
    } catch (e) { /* next poll retries; cursor prevents duplicates */ }
  }
  async function ensure() {
    if (state) return state;
    await fetch(api + '/bootstrap');
    var r = await fetch(api + '/conversations', { method: 'POST' });
    state = await r.json(); localStorage.setItem(tokenKey, JSON.stringify(state)); return state;
  }
  box.children[0].onclick = function () {
    var open = panel.style.display === 'none';
    panel.style.display = open ? '' : 'none';
    if (open) { ensure().then(poll); pollTimer = setInterval(poll, 5000); }
    else if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
  };
  panel.querySelector('.send').onclick = async function () {
    var body = input.value.trim(); if (!body) return; input.value = '';
    var s = await ensure();
    var r = await fetch(api + '/conversations/' + s.conversation_id + '/messages', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ visitor_token: s.visitor_token, client_message_id: crypto.randomUUID(), body: body }) });
    var d = await r.json();
    if (d.message) render(d.message);
    if (d.reply) render(d.reply);
    poll();
  };
})();

// AI Sales embed widget. No secrets: public_id only, tenant resolved server-side.
(function () {
  var script = document.currentScript;
  var publicId = script.dataset.publicId;
  var api = (script.dataset.apiBase || new URL(script.src).origin) + '/api/widget/' + publicId;
  var tokenKey = 'aisales:' + publicId;
  var state = JSON.parse(localStorage.getItem(tokenKey) || 'null');
  var box = document.createElement('div');
  box.style.cssText = 'position:fixed;right:16px;bottom:16px;width:300px;font-family:sans-serif;z-index:99999';
  box.innerHTML = '<button style="width:100%;padding:10px">Chat with us</button>' +
    '<div style="display:none;background:#fff;border:1px solid #ccc;padding:8px">' +
    '<div class="msgs" style="height:200px;overflow:auto"></div>' +
    '<input style="width:75%" placeholder="Ask about a product"><button class="send">Send</button></div>';
  document.body.appendChild(box);
  var panel = box.children[1], msgs = panel.querySelector('.msgs'), input = panel.querySelector('input');
  function show(t) { var d = document.createElement('div'); d.textContent = t; msgs.appendChild(d); }
  box.children[0].onclick = function () { panel.style.display = panel.style.display ? '' : 'none'; };
  async function ensure() {
    if (state) return state;
    await fetch(api + '/bootstrap');
    var r = await fetch(api + '/conversations', { method: 'POST' });
    state = await r.json(); localStorage.setItem(tokenKey, JSON.stringify(state)); return state;
  }
  panel.querySelector('.send').onclick = async function () {
    var body = input.value.trim(); if (!body) return; input.value = ''; show('You: ' + body);
    var s = await ensure();
    var r = await fetch(api + '/conversations/' + s.conversation_id + '/messages', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ visitor_token: s.visitor_token, client_message_id: crypto.randomUUID(), body: body }) });
    var d = await r.json();
    show(d.reply ? 'Shop: ' + d.reply.body : 'Shop: message saved, please retry.');
  };
})();

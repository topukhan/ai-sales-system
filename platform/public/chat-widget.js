// The chat box for a shop's own website. One line on the page:
//   <script src="https://THIS-SERVER/chat-widget.js" data-widget="PUBLIC-ID" async></script>
// Everything that comes from the server or the visitor is put on the page as text, never as HTML.
(() => {
  'use strict';
  const script = document.currentScript;
  const widget = script && script.dataset.widget;
  if (!widget || document.querySelector('shop-chat')) return;

  const api = `${new URL(script.src).origin}/widget/${encodeURIComponent(widget)}`;
  const storageKey = `shop-chat:${widget}`;
  const POLL = { open: 3000, quiet: 10000, closed: 20000, longestRetry: 30000 };
  const PAGE = 100;

  // What a reload must not lose: the visitor's token, unsent messages and how far the chat was on the screen.
  let memory = null; // Used when the browser keeps nothing for us.
  const read = () => {
    let saved = memory;
    try { saved = JSON.parse(localStorage.getItem(storageKey)) || memory; } catch (e) { /* memory */ }
    return { token: null, outbox: [], shown: 0, pressed: null, ...saved };
  };
  const update = (change) => {
    const state = read();
    change(state);
    memory = state;
    try { localStorage.setItem(storageKey, JSON.stringify(state)); } catch (e) { /* memory */ }
    return state;
  };

  const el = (tag, props = {}, ...children) => {
    const node = Object.assign(document.createElement(tag), props);
    node.append(...children);
    return node;
  };
  const button = (text, className, onclick) => el('button', { type: 'button', textContent: text, className, onclick });

  const title = script.dataset.title || 'Chat with us';
  const launcher = button('Chat', 'launcher primary', () => setOpen(true));
  const endButton = button('End chat', 'end', () => askToEnd());
  const messages = el('div', { className: 'messages' });
  const outbox = el('div', { className: 'outbox' });
  const log = el('div', { className: 'log', tabIndex: 0 }, messages, outbox);
  log.setAttribute('role', 'log');
  log.setAttribute('aria-live', 'polite');
  const status = el('div', { className: 'status', hidden: true });
  status.setAttribute('role', 'status');
  const input = el('textarea', { rows: 1, maxLength: 4000, placeholder: 'Write a message…' });
  input.setAttribute('aria-label', 'Message');
  const form = el('form', {}, input, el('button', { type: 'submit', className: 'primary', textContent: 'Send' }));
  const endedText = el('span');
  const endedBar = el('div', { className: 'ended-bar ended', hidden: true },
    endedText, button('Start a new chat', 'primary', () => startAnew()));
  const close = button('✕', 'close', () => setOpen(false));
  close.setAttribute('aria-label', 'Close chat');
  const panel = el('div', { className: 'panel', hidden: true },
    el('header', {}, el('b', { textContent: title }), endButton, close), log, status, form, endedBar);
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-label', title);

  // Set on the element itself and as important, so the shop's own styles cannot hide or restyle the chat.
  const host = el('shop-chat');
  host.style.cssText = 'all: initial !important; display: block !important; position: fixed !important;' +
    'z-index: 2147483647 !important; width: 0 !important; height: 0 !important;';
  const shadow = host.attachShadow({ mode: 'open' });
  const root = el('div', { className: 'root', hidden: true }, launcher, panel);
  // Nothing is shown before the looks have arrived.
  const sheet = el('link', { rel: 'stylesheet', href: new URL('chat-widget.css', script.src).href });
  sheet.onload = () => { root.hidden = false; };
  shadow.append(sheet, root);
  document.documentElement.append(host);

  // What is on the screen now.
  let token = null; // The chat that is drawn.
  let list = []; // Its messages, oldest first.
  let keys = new Set(); // The visitor's own messages that the server shows.
  let ended = null; // 'closed' or 'gone'.
  let acknowledged = 0;

  let drawn = ''; // Redrawing only on a change keeps the focus on a button and a screen reader quiet.
  const draw = () => {
    const state = read();
    const newest = list[list.length - 1];
    // A total keeps its Confirm under itself, also after more has been written.
    const total = list.findLast((m) => m.from === 'shop' && m.buttons.some(isTotal));
    launcher.classList.toggle('unread', list.some((m) => m.from === 'shop' && m.id > state.shown));
    const now = JSON.stringify([state.token, state.outbox, lastId(), ended]);
    if (now === drawn) return;
    drawn = now;
    for (const node of messages.querySelectorAll('.choices')) node.remove();
    for (const message of ended ? [] : new Set([total, newest])) {
      if (!message || message.from !== 'shop') continue;
      const open = message.buttons.filter((choice) => choice.payload !== state.pressed);
      if (!open.length) continue;
      messages.children[list.indexOf(message)].append(el('div', { className: 'choices' }, ...open.map((choice) => {
        const node = button(choice.title, 'primary', () => queue({ button: choice.payload, label: choice.title }));
        node.disabled = state.outbox.length > 0;
        return node;
      })));
    }
    outbox.replaceChildren(...state.outbox.map((entry) => row('customer', entry.text || entry.label,
      entry.key ? 'Received' : 'Sending…')));
    endButton.hidden = !state.token;
    form.hidden = Boolean(ended);
    endedBar.hidden = !ended;
    endedText.textContent = ended === 'closed' ? 'This chat is closed.' : 'This chat has ended.';
  };
  const isTotal = (choice) => choice.payload.startsWith('total:');
  const row = (from, text, note) => el('div', { className: `row ${from}` },
    el('div', { className: 'bubble', dir: 'auto', textContent: text }),
    ...(note ? [el('span', { className: 'note', textContent: note })] : []));
  const atBottom = () => log.scrollHeight - log.scrollTop - log.clientHeight < 40;
  // The newest stays in view, also when text grows after it is drawn, until the visitor scrolls up.
  let follow = true;
  let lastTop = 0;
  const stick = () => { if (follow) log.scrollTop = log.scrollHeight; };
  const sizes = new ResizeObserver(stick);
  for (const node of [log, messages, outbox]) sizes.observe(node);
  log.onscroll = () => {
    const end = atBottom();
    if (end || log.scrollTop < lastTop) follow = end;
    lastTop = log.scrollTop;
    if (end) tick();
  };
  const say = (text) => { status.textContent = text; status.hidden = !text; };

  // Another chat, here or in another tab: nothing of the old one stays on the screen.
  const show = (next) => {
    if (next === token) return;
    token = next;
    list = [];
    keys = new Set();
    ended = null;
    acknowledged = 0;
    messages.replaceChildren();
  };
  const forget = () => {
    update((state) => { Object.assign(state, { token: null, outbox: [], shown: 0, pressed: null }); });
    show(null);
    say('');
    endButton.textContent = 'End chat';
    draw();
  };
  const startAnew = () => {
    // What was never accepted goes back into the box.
    const unsent = read().outbox.filter((e) => !e.key && e.text).map((e) => e.text);
    input.value = [input.value, ...unsent].filter(Boolean).join('\n');
    forget();
    input.focus();
  };
  const askToEnd = () => {
    if (endButton.textContent === 'End chat') {
      endButton.textContent = 'Tap again to end';
      setTimeout(() => { endButton.textContent = 'End chat'; }, 4000);
    } else {
      forget();
    }
  };

  const call = async (method, path, body) => {
    const abort = new AbortController();
    const timer = setTimeout(() => abort.abort(), 20000);
    const headers = {};
    if (token) headers.Authorization = `Bearer ${token}`;
    if (body) headers['Content-Type'] = 'application/json';
    try {
      const response = await fetch(api + path,
        { method, headers, body: body && JSON.stringify(body), credentials: 'omit', signal: abort.signal });
      const data = response.status === 204 ? {} : await response.json();
      return { status: response.status, data };
    } finally {
      clearTimeout(timer);
    }
  };
  const fail = (status) => { throw Object.assign(new Error('retry'), { status }); };

  const drop = (id) => update((state) => { state.outbox = state.outbox.filter((e) => e.id !== id); });

  // A message is sent with the same client_id until the server has answered, so it cannot arrive twice.
  const send = async (entry) => {
    let mine = token;
    // The visitor may end this chat, here or in another tab, while we wait for an answer.
    const left = () => token !== mine || read().token !== mine;
    if (!token) {
      const session = await call('POST', '/sessions');
      if (session.status !== 201) fail(session.status);
      if (left() || !read().outbox.some((e) => e.id === entry.id)) return;
      // The message stays in the outbox of this new chat.
      update((state) => { state.token = session.data.token; });
      token = mine = session.data.token;
    }
    const answer = await call('POST', '/messages', {
      client_id: entry.id, seen_through: entry.seen_through,
      ...(entry.button ? { button: entry.button } : { text: entry.text }),
    });
    if (left()) return;
    if (answer.status === 202) {
      update((state) => {
        for (const e of state.outbox) if (e.id === entry.id) e.key = answer.data.key;
        state.outbox = state.outbox.filter((e) => !keys.has(e.key));
      });
    } else if (answer.status === 404 || answer.status === 422) {
      const chat = answer.status === 404 ? null : await call('GET', `/messages?after=${lastId()}`);
      ended = answer.status === 404 ? 'gone' : chat.data.chat === 'closed' ? 'closed' : null;
      // Not accepted: the words go back into the box, so that nothing the visitor wrote is lost.
      if (entry.text) input.value = [input.value, entry.text].filter(Boolean).join('\n');
      drop(entry.id);
      if (entry.button) update((state) => { state.pressed = null; });
      if (!ended) say(answer.data.message || 'That message could not be sent.');
    } else {
      fail(answer.status);
    }
  };

  const lastId = () => (list.length ? list[list.length - 1].id : 0);

  const pull = async () => {
    const mine = token;
    let page;
    do {
      const answer = await call('GET', `/messages?after=${lastId()}`);
      if (token !== mine || read().token !== mine) return;
      if (answer.status === 404) { ended = 'gone'; return; }
      if (answer.status !== 200) fail(answer.status);
      page = answer.data.messages;
      for (const message of page.filter((m) => m.id > lastId())) {
        list.push(message);
        messages.append(row(message.from, message.text));
        if (message.key) keys.add(message.key);
        quietSince = Date.now();
      }
      ended = answer.data.chat === 'closed' ? 'closed' : null;
    } while (page.length === PAGE);
    update((state) => { state.outbox = state.outbox.filter((e) => !keys.has(e.key)); });
  };

  // "Seen" is said only for what really is on the screen: chat open, page visible, scrolled to the end.
  const onScreen = () => !panel.hidden && !document.hidden && atBottom() && token && lastId() > acknowledged;
  const acknowledge = async () => {
    if (panel.hidden || document.hidden) return;
    // Let the browser lay out and paint first.
    await new Promise((done) => { requestAnimationFrame(() => setTimeout(done)); });
    if (!onScreen()) return;
    const through = lastId();
    update((state) => { state.shown = through; });
    launcher.classList.remove('unread');
    const answer = await call('POST', '/seen', { through });
    if (answer.status !== 204) fail(answer.status);
    acknowledged = through;
  };

  let timer = null;
  let running = false;
  let again = false;
  let failures = 0;
  let quietSince = Date.now();

  // One round at a time: send what waits, fetch what is new, say what was shown.
  const tick = async () => {
    clearTimeout(timer);
    if (running) { again = true; return; }
    running = true;
    try {
      show(read().token);
      for (const entry of read().outbox.filter((e) => !e.key)) {
        if (ended === 'gone') break;
        await send(entry);
        draw();
      }
      if (token && ended !== 'gone') await pull();
      draw();
      await acknowledge();
      if (failures) say('');
      failures = 0;
    } catch (error) {
      failures += 1;
      say(error.status === 429 ? 'Too many messages just now. Trying again shortly…'
        : error.status === 403 ? 'This chat is not available right now.'
          : 'Connection lost. Trying again…');
      draw();
    }
    running = false;
    schedule();
  };
  const schedule = () => {
    clearTimeout(timer);
    const waiting = read().outbox.some((e) => !e.key);
    const immediately = again;
    again = false;
    if (document.hidden || ended === 'gone' || (!read().token && !waiting)) return;
    let delay = panel.hidden ? POLL.closed : Date.now() - quietSince > 120000 ? POLL.quiet : POLL.open;
    if (failures) delay = Math.min(POLL.open * 2 ** (failures - 1), POLL.longestRetry);
    timer = setTimeout(tick, immediately ? 0 : delay);
  };

  const queue = (message) => {
    const id = Array.from(crypto.getRandomValues(new Uint8Array(16)), (n) => n.toString(16).padStart(2, '0')).join('');
    update((state) => {
      state.outbox.push({ id, seen_through: state.shown, ...message });
      if (message.button && isTotal({ payload: message.button })) state.pressed = message.button;
    });
    say('');
    quietSince = Date.now();
    draw();
    follow = true;
    stick();
    tick();
  };

  const setOpen = (open) => {
    panel.hidden = !open;
    launcher.hidden = open;
    if (!open) { launcher.focus(); schedule(); return; }
    quietSince = Date.now();
    draw();
    follow = true;
    stick();
    // On a phone the keyboard would cover the chat at once.
    if (matchMedia('(pointer: fine)').matches) input.focus();
    tick();
  };

  form.onsubmit = (event) => {
    event.preventDefault();
    const text = input.value.trim();
    if (!text) return;
    input.value = '';
    queue({ text });
  };
  input.onkeydown = (event) => {
    // On a phone, Enter makes a new line. While a word is still being composed it is left alone.
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && matchMedia('(pointer: fine)').matches) {
      event.preventDefault();
      form.requestSubmit();
    }
  };
  // Keys typed in the chat are not for the shop's page and its shortcuts.
  panel.onkeydown = (event) => { event.stopPropagation(); if (event.key === 'Escape') setOpen(false); };

  document.addEventListener('visibilitychange', () => (document.hidden ? clearTimeout(timer) : tick()));
  window.addEventListener('online', tick);
  window.addEventListener('storage', (event) => { if (event.key === storageKey) tick(); });

  show(read().token);
  draw();
  if (token || read().outbox.length) tick();
})();

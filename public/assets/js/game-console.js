// Game server console (Pterodactyl/Wings) through the panel's console proxy.
// The page asks the panel for a single-use session URL; the proxy holds the
// Pterodactyl credentials and filters the messages, so this script only sees
// console output, status and stats. Output is inserted with textContent;
// ANSI colours become CSS classes, other escape sequences are removed.

const root = document.querySelector('[data-game-console]');

const MAX_LINES = 1000;
const ANSI_COLORS = { 30: 'black', 31: 'red', 32: 'green', 33: 'yellow', 34: 'blue', 35: 'magenta', 36: 'cyan', 37: 'white',
  90: 'gray', 91: 'red', 92: 'green', 93: 'yellow', 94: 'blue', 95: 'magenta', 96: 'cyan', 97: 'white' };

/** Splits a line into [text, classes] parts; SGR colours/bold become classes, other escapes are dropped. */
export function ansiParts(line) {
  const parts = [];
  let classes = [];
  const clean = String(line).replace(/\r/g, '').replace(/\x1b\][^\x07\x1b]*(?:\x07|\x1b\\)/g, '');
  const pattern = /\x1b\[([0-9;?]*)([A-Za-z])/g;
  let last = 0;
  let match;
  while ((match = pattern.exec(clean)) !== null) {
    if (match.index > last) { parts.push([clean.slice(last, match.index), classes.slice()]); }
    last = pattern.lastIndex;
    if (match[2] !== 'm') { continue; }
    const codes = match[1] === '' ? [0] : match[1].split(';').map((code) => parseInt(code, 10) || 0);
    codes.forEach((code) => {
      if (code === 0) { classes = []; }
      else if (code === 1) { classes = classes.filter((c) => c !== 'ansi-bold').concat('ansi-bold'); }
      else if (code === 22) { classes = classes.filter((c) => c !== 'ansi-bold'); }
      else if (code === 39) { classes = classes.filter((c) => c.indexOf('ansi-fg-') !== 0); }
      else if (ANSI_COLORS[code]) {
        classes = classes.filter((c) => c.indexOf('ansi-fg-') !== 0).concat('ansi-fg-' + ANSI_COLORS[code] + (code >= 90 ? '-bright' : ''));
      }
    });
  }
  if (last < clean.length) { parts.push([clean.slice(last), classes.slice()]); }
  // Remaining control characters (bell, backspace, …) are not shown.
  return parts.map(([text, cls]) => [text.replace(/[\x00-\x08\x0b-\x1f\x7f]/g, ''), cls]).filter(([text]) => text !== '');
}

if (root) {
  const log = root.querySelector('[data-console-log]');
  const state = root.querySelector('[data-console-state]');
  const server = root.querySelector('[data-console-server]');
  const connectButton = root.querySelector('[data-console-connect]');
  const form = root.querySelector('[data-console-form]');
  const input = form ? form.querySelector('input') : null;
  const powerButtons = root.querySelectorAll('[data-signal]');
  const text = (key) => root.dataset['text' + key] || key;

  let socket = null;
  let wanted = false;
  let attempts = 0;
  let retryTimer = null;
  const history = [];
  let historyIndex = 0;

  const setState = (key) => { state.textContent = text(key); };
  const connectLabel = connectButton.textContent;
  const setReady = (ready) => {
    if (input) { input.disabled = !ready; form.querySelector('button').disabled = !ready; }
    powerButtons.forEach((button) => { button.disabled = !ready; });
    connectButton.textContent = wanted ? text('Disconnect') : connectLabel;
  };

  const append = (line, kind) => {
    const atBottom = log.scrollTop + log.clientHeight >= log.scrollHeight - 8;
    const row = document.createElement('div');
    row.className = 'game-console-line' + (kind ? ' game-console-' + kind : '');
    ansiParts(line).forEach(([part, classes]) => {
      const span = document.createElement('span');
      if (classes.length) { span.className = classes.join(' '); }
      span.textContent = part;
      row.appendChild(span);
    });
    log.appendChild(row);
    while (log.childNodes.length > MAX_LINES) { log.removeChild(log.firstChild); }
    if (atBottom) { log.scrollTop = log.scrollHeight; }
  };

  const showServerState = (value) => {
    const key = { running: 'StateRunning', offline: 'StateOffline', starting: 'StateStarting', stopping: 'StateStopping' }[value];
    server.hidden = !key;
    server.textContent = key ? text(key) : '';
    server.className = 'badge ' + ({ running: 'badge-success', offline: 'badge-danger' }[value] || 'badge-warning');
  };

  const send = (event, args) => {
    if (socket && socket.readyState === WebSocket.OPEN) { socket.send(JSON.stringify({ event, args })); }
  };

  const scheduleReconnect = () => {
    if (!wanted || attempts >= 5) { setState('Disconnected'); wanted = false; setReady(false); return; }
    attempts += 1;
    setState('Reconnecting');
    retryTimer = window.setTimeout(connect, Math.min(15000, 1000 * 2 ** attempts));
  };

  async function connect() {
    retryTimer = null;
    setState('Connecting');
    try {
      const body = new FormData();
      body.append('_token', root.dataset.csrf);
      const response = await fetch(root.dataset.sessionUrl, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } });
      const data = await response.json();
      if (!response.ok || typeof data.url !== 'string') { throw new Error(data.error || 'failed'); }
      socket = new WebSocket(data.url);
    } catch (error) {
      setState('Failed');
      socket = null;
      scheduleReconnect();
      return;
    }
    socket.addEventListener('message', (event) => {
      let message;
      try { message = JSON.parse(event.data); } catch (e) { return; }
      const args = Array.isArray(message.args) ? message.args : [];
      switch (message.event) {
        case 'auth success':
          attempts = 0;
          setState('Connected');
          setReady(root.dataset.canCommand === '1');
          if (!log.childNodes.length) { send('send logs', [null]); }
          break;
        case 'console output':
        case 'install output':
          append(args[0] || '');
          break;
        case 'daemon message':
          append(args[0] || '', 'daemon');
          break;
        case 'daemon error':
          // Customers get no details (only staff sessions carry them).
          append(args[0] || text('DaemonError'), 'error');
          break;
        case 'status':
          showServerState(args[0]);
          break;
        case 'panel': {
          const notice = { read_only: 'ReadOnly', invalid: 'Invalid', rate_limited: 'RateLimited', auth_failed: 'AuthFailed',
            read_only_now: 'ReadOnlyNow', access_revoked: 'AccessRevoked', session_expired: 'SessionExpired' }[args[0]];
          if (notice) { append(text(notice), 'notice'); }
          if (args[0] === 'read_only_now') {
            // The manage permission was withdrawn while the console was open.
            root.dataset.canCommand = '0';
            setReady(false);
          } else if (args[0] === 'access_revoked') {
            wanted = false;
          } else if (args[0] === 'session_expired') {
            // Maximum duration reached: reconnect with a new session right away.
            attempts = 0;
          }
          break;
        }
        default:
          break;
      }
    });
    socket.addEventListener('close', () => {
      socket = null;
      setReady(false);
      scheduleReconnect();
    });
  }

  connectButton.addEventListener('click', () => {
    if (socket || retryTimer) {
      wanted = false;
      if (retryTimer) { window.clearTimeout(retryTimer); retryTimer = null; }
      if (socket) { socket.close(); }
      setState('Disconnected');
      setReady(false);
      return;
    }
    wanted = true;
    attempts = 0;
    setReady(false);
    connect();
  });

  if (form) {
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      const command = input.value.trim();
      if (!command) { return; }
      send('send command', [command]);
      history.push(command);
      historyIndex = history.length;
      input.value = '';
    });
    input.addEventListener('keydown', (event) => {
      if (event.key === 'ArrowUp' && historyIndex > 0) { historyIndex -= 1; input.value = history[historyIndex]; event.preventDefault(); }
      if (event.key === 'ArrowDown') { historyIndex = Math.min(history.length, historyIndex + 1); input.value = history[historyIndex] || ''; event.preventDefault(); }
    });
  }
  powerButtons.forEach((button) => {
    button.addEventListener('click', () => {
      const confirmText = button.getAttribute('data-confirm-text');
      if (confirmText && !window.confirm(confirmText)) { return; }
      send('set state', [button.getAttribute('data-signal')]);
    });
  });
  window.addEventListener('pagehide', () => { wanted = false; if (socket) { socket.close(); } });

  // Connect right away; the button disconnects and reconnects.
  wanted = true;
  setReady(false);
  connect();
}

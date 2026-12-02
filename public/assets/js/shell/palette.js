/*
 * Nebrix – command palette (Ctrl+K / Cmd+K, "/" or the search field in the
 * top bar). Pages come from the side menu (already filtered by the server),
 * commands from data-actions, everything else from the JSON search endpoint
 * (scoped on the server). All text is rendered with textContent.
 */
(function () {
  'use strict';

  var dialog = document.querySelector('[data-palette]');
  if (!dialog || typeof dialog.showModal !== 'function') { return; }

  var input = dialog.querySelector('[data-cp-input]');
  var results = dialog.querySelector('[data-cp-results]');
  var statusEl = dialog.querySelector('[data-cp-status]');
  var chip = dialog.querySelector('[data-cp-chip]');
  var endpoint = dialog.getAttribute('data-endpoint') || '';
  var defaultPlaceholder = input.getAttribute('placeholder') || '';
  var storageKey = 'nx.palette.' + (dialog.getAttribute('data-user') || '0');
  var texts = parse(dialog.getAttribute('data-texts'), {});
  var actions = parse(dialog.getAttribute('data-actions'), []).map(function (a) {
    return { title: a.label, href: a.href || '', pick: a.pick || '', run: a.run || '', keywords: a.keywords || '', icon: a.icon || 'arrow-right' };
  });
  var fallback = parse(dialog.getAttribute('data-fallback'), null);
  var pages = collectPages();

  var mode = 'search';
  var pickAction = null;
  var options = [];
  var active = -1;
  var seq = 0;
  var timer = 0;
  var controller = null;
  var cache = new Map();
  var lastFocus = null;
  var itemsById = {};

  function parse(value, fallbackValue) {
    if (!value) { return fallbackValue; }
    try { return JSON.parse(value); } catch (e) { return fallbackValue; }
  }

  function t(key, replace) {
    var text = texts[key] || '';
    Object.keys(replace || {}).forEach(function (name) { text = text.split(':' + name).join(String(replace[name])); });
    return text;
  }

  function fold(value) {
    return String(value || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
  }

  // Menu entries of the side bar (the server only renders what the user may open).
  function collectPages() {
    var seen = {};
    var list = [];
    document.querySelectorAll('.p-nav a[href], [data-palette-pages] a[href]').forEach(function (link) {
      var title = link.textContent.replace(/\s+/g, ' ').trim();
      var href = link.getAttribute('href');
      if (!title || !href || seen[href + '|' + title]) { return; }
      seen[href + '|' + title] = true;
      var svg = link.querySelector('svg');
      list.push({ title: title, href: href, icon: 'arrow-right', svg: svg ? svg.cloneNode(true) : null, keywords: '' });
    });
    return list;
  }

  // ------------------------------------------------------------ recent items
  function recent() {
    try {
      var list = JSON.parse(window.localStorage.getItem(storageKey) || '[]');
      return Array.isArray(list) ? list.filter(function (i) { return i && typeof i.href === 'string' && i.href.charAt(0) === '/' && i.href.charAt(1) !== '/'; }) : [];
    } catch (e) { return []; }
  }

  // Staff palette: only menu pages and commands are remembered, never search results
  // (they carry customer names, e-mails and other personal data).
  var staffArea = endpoint.indexOf('/admin/') === 0;

  function remember(item) {
    if (!item.href || item.pick || item.run) { return; }
    if (staffArea && !actions.concat(pages).some(function (i) { return i.href === item.href; })) { return; }
    try {
      var list = recent().filter(function (i) { return i.href !== item.href; });
      list.unshift({ title: item.title, subtitle: '', href: item.href, icon: item.icon || 'arrow-right' });
      window.localStorage.setItem(storageKey, JSON.stringify(list.slice(0, 6)));
    } catch (e) { /* storage unavailable: recent items are optional */ }
  }

  // Recent items are per browser; they are removed when the user signs out, when the
  // session is gone (401/403 from the search) and on the sign-in page (see app.js).
  function forgetAll() {
    try {
      Object.keys(window.localStorage).forEach(function (key) { if (key.indexOf('nx.palette.') === 0) { window.localStorage.removeItem(key); } });
    } catch (e) { /* ignore */ }
  }
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (form instanceof HTMLFormElement && /\/logout$/.test(form.getAttribute('action') || '')) { forgetAll(); }
  });

  // ----------------------------------------------------------------- matching
  function score(item, query) {
    var hay = fold(item.title + ' ' + (item.keywords || ''));
    var words = fold(query).split(/\s+/).filter(Boolean);
    var total = 0;
    for (var i = 0; i < words.length; i++) {
      var at = hay.indexOf(words[i]);
      if (at < 0) { return -1; }
      total += at === 0 ? 3 : (/\s|-/.test(hay.charAt(at - 1)) ? 2 : 1);
    }
    return total;
  }

  function localMatches(query) {
    return actions.concat(pages)
      .map(function (item) { return { item: item, score: score(item, query) }; })
      .filter(function (m) { return m.score >= 0; })
      .sort(function (a, b) { return b.score - a.score; })
      .slice(0, 6)
      .map(function (m) { return m.item; });
  }

  // ---------------------------------------------------------------- rendering
  function iconFor(item) {
    var holder = document.createElement('span');
    holder.className = 'cp-item-icon';
    if (item.svg) {
      holder.appendChild(item.svg.cloneNode(true));
    } else {
      var name = item.icon || 'arrow-right';
      var template = document.querySelector('template[data-icon="' + name + '"]') || dialog.querySelector('template[data-cp-icon="' + name + '"]') || document.querySelector('template[data-icon="arrow-right"]');
      if (template) { holder.appendChild(template.content.cloneNode(true)); }
    }
    return holder;
  }

  function option(item) {
    var el = document.createElement('a');
    el.className = 'cp-item';
    el.id = 'cp-option-' + (++seq);
    el.setAttribute('role', 'option');
    el.setAttribute('aria-selected', 'false');
    el.tabIndex = -1;
    itemsById[el.id] = item;
    el.href = item.href && !item.pick && !item.run ? item.href : '#';
    el.appendChild(iconFor(item));
    var text = document.createElement('span');
    text.className = 'cp-item-text';
    var title = document.createElement('span');
    title.className = 'cp-item-title';
    title.textContent = item.title;
    text.appendChild(title);
    if (item.subtitle) {
      var sub = document.createElement('span');
      sub.className = 'cp-item-sub';
      sub.textContent = item.subtitle;
      text.appendChild(sub);
    }
    el.appendChild(text);
    var hint = document.createElement('span');
    hint.className = 'cp-item-hint';
    hint.setAttribute('aria-hidden', 'true');
    hint.textContent = '↵';
    el.appendChild(hint);
    el.addEventListener('click', function (event) {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.button === 1) {
        if (item.href && !item.pick && !item.run) { remember(item); }
        return; // new tab/window: default link behaviour
      }
      event.preventDefault();
      activate(item);
    });
    el.addEventListener('mousemove', function () {
      var index = options.indexOf(el);
      if (index >= 0 && index !== active) { setActive(index, false); }
    });
    return el;
  }

  function group(label, items, key) {
    var box = document.createElement('div');
    box.className = 'cp-group';
    box.setAttribute('role', 'group');
    if (key) { box.setAttribute('data-group', key); }
    var heading = document.createElement('div');
    heading.className = 'cp-group-label';
    heading.id = 'cp-group-' + (++seq);
    heading.textContent = label;
    box.setAttribute('aria-labelledby', heading.id);
    box.appendChild(heading);
    items.forEach(function (item) { box.appendChild(option(item)); });
    return box;
  }

  function message(text) {
    var p = document.createElement('p');
    p.className = 'cp-message';
    p.textContent = text;
    return p;
  }

  function skeleton() {
    var box = document.createElement('div');
    box.className = 'cp-group';
    box.setAttribute('aria-hidden', 'true');
    for (var i = 0; i < 3; i++) {
      var row = document.createElement('div');
      row.className = 'nx-skeleton-row';
      var icon = document.createElement('span');
      icon.className = 'nx-skeleton nx-skeleton-icon';
      var lines = document.createElement('span');
      lines.className = 'nx-skeleton-lines';
      var a = document.createElement('span');
      a.className = 'nx-skeleton nx-skeleton-line';
      var b = document.createElement('span');
      b.className = 'nx-skeleton nx-skeleton-line is-short';
      lines.appendChild(a);
      lines.appendChild(b);
      row.appendChild(icon);
      row.appendChild(lines);
      box.appendChild(row);
    }
    return box;
  }

  function query() { return input.value.replace(/\s+/g, ' ').trim(); }

  function render() {
    results.textContent = '';
    itemsById = {};
    var q = query();
    if (mode === 'pick') {
      var slot = document.createElement('div');
      slot.setAttribute('data-remote', '');
      results.appendChild(slot);
      remote(q, slot);
      refreshOptions(0);
      return;
    }
    if (q === '') {
      var last = recent();
      if (last.length) { results.appendChild(group(t('recent'), last, 'recent')); }
      if (actions.length) { results.appendChild(group(t('actions'), actions, 'actions')); }
      if (pages.length) { results.appendChild(group(t('pages'), pages.slice(0, 8), 'pages')); }
      refreshOptions(0);
      announce('');
      return;
    }
    var local = localMatches(q);
    if (local.length) { results.appendChild(group(t('local'), local, 'local')); }
    var remoteSlot = document.createElement('div');
    remoteSlot.setAttribute('data-remote', '');
    results.appendChild(remoteSlot);
    if (q.length >= 2) {
      remote(q, remoteSlot);
    } else if (!local.length) {
      remoteSlot.appendChild(message(t('short')));
    }
    if (fallback && fallback.href) {
      var href = fallback.href.split(':query').join(encodeURIComponent(q));
      results.appendChild(group(t('more'), [{ title: fallback.label.split(':query').join(q), href: href, icon: 'search' }], 'fallback'));
    }
    refreshOptions(0);
  }

  function remote(q, slot) {
    var key = (mode === 'pick' ? 'pick:' : 'q:') + q;
    window.clearTimeout(timer);
    if (cache.has(key)) {
      fill(slot, cache.get(key), q);
      return;
    }
    slot.appendChild(skeleton());
    timer = window.setTimeout(function () { load(q, key); }, 180);
  }

  function load(q, key) {
    if (controller) { controller.abort(); }
    controller = typeof AbortController === 'function' ? new AbortController() : null;
    var url = endpoint + '?q=' + encodeURIComponent(q) + (mode === 'pick' ? '&pick=' + encodeURIComponent(pickAction.pick) : '');
    fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller ? controller.signal : undefined })
      .then(function (response) {
        return response.json().then(function (data) { return { status: response.status, data: data }; });
      })
      .then(function (res) {
        if (res.status === 401 || res.status === 403) { forgetAll(); }
        if (res.status === 429) { return current(key, function (slot) { slot.textContent = ''; slot.appendChild(message(t('limited'))); }); }
        if (res.status !== 200 || !res.data || !Array.isArray(res.data.groups)) { throw new Error('search failed'); }
        cache.set(key, res.data.groups);
        current(key, function (slot) { fill(slot, res.data.groups, q); });
      })
      .catch(function (error) {
        if (error && error.name === 'AbortError') { return; }
        current(key, function (slot) { slot.textContent = ''; slot.appendChild(message(t('failed'))); });
      });
  }

  // Runs the callback only while the result still belongs to the typed query.
  function current(key, callback) {
    if (!dialog.open || ((mode === 'pick' ? 'pick:' : 'q:') + query()) !== key) { return; }
    var slot = results.querySelector('[data-remote]');
    if (!slot) { return; }
    var selected = options[active];
    callback(slot);
    refreshOptions(selected && document.contains(selected) ? options.indexOf(selected) : 0);
  }

  function fill(slot, groups, q) {
    slot.textContent = '';
    var count = 0;
    groups.forEach(function (g) {
      if (!g || !Array.isArray(g.items) || !g.items.length) { return; }
      var items = g.items.filter(function (i) { return i && typeof i.href === 'string' && i.href.charAt(0) === '/' && i.href.charAt(1) !== '/'; })
        .map(function (i) { return { title: String(i.title || ''), subtitle: String(i.subtitle || ''), href: i.href, icon: String(i.icon || 'arrow-right') }; });
      count += items.length;
      slot.appendChild(group(String(g.label || ''), items, String(g.key || '')));
    });
    if (!count && !results.querySelector('[data-group="local"]')) {
      slot.appendChild(message(t('empty', { query: q })));
    }
    announce(count ? t('results', { n: count }) : t('empty', { query: q }));
  }

  function announce(text) {
    statusEl.textContent = text;
  }

  function refreshOptions(index) {
    options = Array.prototype.slice.call(results.querySelectorAll('[role="option"]'));
    setActive(Math.min(Math.max(index, 0), options.length - 1), false);
  }

  function setActive(index, scroll) {
    options.forEach(function (el, i) { el.setAttribute('aria-selected', i === index ? 'true' : 'false'); });
    active = index;
    if (index >= 0 && options[index]) {
      input.setAttribute('aria-activedescendant', options[index].id);
      if (scroll !== false) { options[index].scrollIntoView({ block: 'nearest' }); }
    } else {
      input.removeAttribute('aria-activedescendant');
    }
  }

  // ------------------------------------------------------------------ actions
  function activate(item, newTab) {
    if (item.run === 'theme') {
      var toggle = document.querySelector('[data-theme-toggle]');
      close();
      if (window.NebrixShell) { window.NebrixShell.toggleTheme(); } else if (toggle) { toggle.click(); }
      return;
    }
    if (item.pick) {
      mode = 'pick';
      pickAction = item;
      chip.textContent = item.title;
      chip.classList.remove('hidden');
      input.value = '';
      input.setAttribute('placeholder', t('pick'));
      render();
      input.focus();
      return;
    }
    if (!item.href) { return; }
    remember(item);
    if (newTab) {
      window.open(item.href, '_blank', 'noopener');
      return;
    }
    close();
    window.location.assign(item.href);
  }

  function leavePick() {
    mode = 'search';
    pickAction = null;
    chip.classList.add('hidden');
    chip.textContent = '';
    input.setAttribute('placeholder', defaultPlaceholder);
    input.value = '';
    render();
  }

  function open(initial) {
    if (dialog.open) { input.focus(); return; }
    lastFocus = document.activeElement;
    mode = 'search';
    pickAction = null;
    chip.classList.add('hidden');
    input.setAttribute('placeholder', defaultPlaceholder);
    input.value = initial || '';
    dialog.showModal();
    input.focus();
    render();
  }

  function close() {
    if (dialog.open) { dialog.close(); }
  }

  dialog.addEventListener('close', function () {
    window.clearTimeout(timer);
    if (controller) { controller.abort(); controller = null; }
    if (lastFocus && document.contains(lastFocus) && typeof lastFocus.focus === 'function') {
      lastFocus.focus({ preventScroll: true });
    }
  });

  // Escape first leaves "choose a server", then closes.
  dialog.addEventListener('cancel', function (event) {
    if (mode === 'pick') {
      event.preventDefault();
      leavePick();
    }
  });

  // A click on the backdrop closes the palette.
  dialog.addEventListener('click', function (event) {
    if (event.target === dialog) { close(); }
  });
  dialog.querySelector('[data-cp-close]').addEventListener('click', close);

  input.addEventListener('input', function () {
    render();
  });

  input.addEventListener('keydown', function (event) {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (!options.length) { return; }
      var step = event.key === 'ArrowDown' ? 1 : -1;
      setActive((active + step + options.length) % options.length);
    } else if (event.key === 'Enter') {
      event.preventDefault();
      var el = options[active];
      if (!el) { return; }
      var item = itemsById[el.id];
      if (item) { activate(item, event.ctrlKey || event.metaKey); }
    } else if (event.key === 'Backspace' && mode === 'pick' && input.value === '') {
      event.preventDefault();
      leavePick();
    }
  });

  // ----------------------------------------------------------------- triggers
  var isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent || '');

  document.querySelectorAll('[data-palette-trigger]').forEach(function (form) {
    var field = form.querySelector('input');
    if (!field) { return; }
    var placeholder = field.getAttribute('data-palette-placeholder');
    if (placeholder) { field.setAttribute('placeholder', placeholder); }
    field.setAttribute('aria-haspopup', 'dialog');
    var kbd = form.querySelector('[data-palette-kbd]');
    if (kbd) {
      kbd.textContent = isMac ? '⌘ K' : 'Ctrl K';
      kbd.hidden = false;
    }
    field.addEventListener('click', function () { open(field.value); });
    field.addEventListener('input', function () {
      var value = field.value;
      field.value = '';
      open(value);
    });
    // Enter without JS-free typing (e.g. autofill) still opens the palette.
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      open(field.value);
    });
  });

  document.querySelectorAll('[data-palette-open]').forEach(function (button) {
    button.addEventListener('click', function () { open(''); });
  });

  document.addEventListener('keydown', function (event) {
    var key = (event.key || '').toLowerCase();
    if ((event.ctrlKey || event.metaKey) && !event.altKey && key === 'k') {
      event.preventDefault();
      if (dialog.open) { close(); } else { open(''); }
      return;
    }
    if (key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey && !dialog.open) {
      var target = event.target;
      var typing = target && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName));
      if (!typing) {
        event.preventDefault();
        open('');
      }
    }
  });

  // "Restart server" leads to the management actions of the service page.
  if (window.location.hash === '#service-actions') {
    var form = document.querySelector('form[action$="/action"]');
    if (form) {
      var box = form.closest('.card') || form;
      box.scrollIntoView({ block: 'center' });
      var button = form.querySelector('button');
      if (button) { button.focus({ preventScroll: true }); }
      box.classList.add('nx-highlight');
    }
  }
})();

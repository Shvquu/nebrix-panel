/*
 * Nebrix – notification center (bell) in the top bars. Without JavaScript the
 * bell is a link to the list page; here it becomes a dropdown that loads the
 * latest entries as JSON (rendered with textContent), marks entries as read
 * (POST with the CSRF token) and keeps the unread badge up to date.
 */
(function () {
  'use strict';

  var root = document.querySelector('[data-bell]');
  if (!root || !window.fetch) { return; }

  var toggle = root.querySelector('[data-bell-toggle]');
  var panel = root.querySelector('[data-bell-panel]');
  var list = root.querySelector('[data-bell-list]');
  var badge = root.querySelector('[data-bell-badge]');
  var label = root.querySelector('[data-bell-label]');
  var readAll = root.querySelector('[data-bell-read-all]');
  var base = root.getAttribute('data-base') || '';
  var csrf = root.getAttribute('data-csrf') || '';
  var texts = {};
  try { texts = JSON.parse(root.getAttribute('data-texts') || '{}'); } catch (e) { texts = {}; }
  var lastLoad = Date.now();

  toggle.setAttribute('role', 'button');
  toggle.setAttribute('aria-expanded', 'false');

  function setUnread(count) {
    count = Math.max(0, parseInt(count, 10) || 0);
    badge.textContent = count > 99 ? '99+' : String(count);
    badge.hidden = count === 0;
    label.textContent = (texts.label || '') + (count > 0 ? ' (' + String(texts.unread || ':n').split(':n').join(String(count)) + ')' : '');
    readAll.disabled = count === 0;
  }

  function post(url) {
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      keepalive: true,
      headers: { Accept: 'application/json', 'X-CSRF-Token': csrf, 'Content-Type': 'application/x-www-form-urlencoded' },
      body: '_token=' + encodeURIComponent(csrf)
    }).then(function (response) {
      if (!response.ok) { throw new Error('request failed'); }
      return response.json();
    });
  }

  function skeleton() {
    list.textContent = '';
    list.setAttribute('aria-busy', 'true');
    for (var i = 0; i < 3; i++) {
      var row = document.createElement('div');
      row.className = 'nx-skeleton-row';
      row.setAttribute('aria-hidden', 'true');
      var icon = document.createElement('span');
      icon.className = 'nx-skeleton nx-skeleton-icon';
      var lines = document.createElement('span');
      lines.className = 'nx-skeleton-lines';
      ['', ' is-short'].forEach(function (extra) {
        var line = document.createElement('span');
        line.className = 'nx-skeleton nx-skeleton-line' + extra;
        lines.appendChild(line);
      });
      row.appendChild(icon);
      row.appendChild(lines);
      list.appendChild(row);
    }
  }

  function message(text) {
    var p = document.createElement('p');
    p.className = 'nx-bell-empty';
    p.textContent = text;
    return p;
  }

  function icon(name) {
    var template = document.querySelector('template[data-icon="' + name + '"]') || root.querySelector('template[data-bell-icon="' + name + '"]') || document.querySelector('template[data-icon="bell"]');
    var holder = document.createElement('span');
    holder.className = 'nx-bell-item-icon';
    if (template) { holder.appendChild(template.content.cloneNode(true)); }
    return holder;
  }

  function item(entry) {
    var href = typeof entry.href === 'string' && entry.href.charAt(0) === '/' && entry.href.charAt(1) !== '/' ? entry.href : '';
    var el = document.createElement(href ? 'a' : 'div');
    el.className = 'nx-bell-item' + (entry.read ? '' : ' is-unread');
    if (href) { el.href = href; }
    el.appendChild(icon(String(entry.icon || 'bell')));
    var body = document.createElement('span');
    body.className = 'nx-bell-item-body';
    var title = document.createElement('span');
    title.className = 'nx-bell-item-title';
    title.textContent = String(entry.title || '');
    var time = document.createElement('span');
    time.className = 'nx-bell-item-time';
    time.textContent = String(entry.time || '');
    body.appendChild(title);
    body.appendChild(time);
    el.appendChild(body);
    if (!entry.read) {
      var dot = document.createElement('span');
      dot.className = 'nx-bell-dot';
      dot.setAttribute('aria-hidden', 'true');
      el.appendChild(dot);
    }
    if (href && !entry.read) {
      // Mark as read on the way to the page (keepalive survives the navigation).
      el.addEventListener('click', function () {
        post(base + '/' + encodeURIComponent(entry.id) + '/read').catch(function () { /* the next load shows it again */ });
      });
    }
    return el;
  }

  function load() {
    skeleton();
    lastLoad = Date.now();
    return fetch(base + '/feed', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (response) {
        if (!response.ok) { throw new Error('request failed'); }
        return response.json();
      })
      .then(function (data) {
        list.textContent = '';
        list.setAttribute('aria-busy', 'false');
        setUnread(data.unread);
        var items = Array.isArray(data.items) ? data.items : [];
        if (!items.length) {
          list.appendChild(message(texts.empty || ''));
          return;
        }
        items.forEach(function (entry) { list.appendChild(item(entry)); });
      })
      .catch(function () {
        list.textContent = '';
        list.setAttribute('aria-busy', 'false');
        list.appendChild(message(texts.failed || ''));
      });
  }

  function open() {
    panel.hidden = false;
    toggle.setAttribute('aria-expanded', 'true');
    root.classList.add('is-open');
    load();
  }

  function close(focusToggle) {
    if (panel.hidden) { return; }
    panel.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
    root.classList.remove('is-open');
    if (focusToggle) { toggle.focus(); }
  }

  toggle.addEventListener('click', function (event) {
    if (event.ctrlKey || event.metaKey || event.shiftKey) { return; } // open the list page in a new tab
    event.preventDefault();
    if (panel.hidden) { open(); } else { close(false); }
  });
  toggle.addEventListener('keydown', function (event) {
    if (event.key === ' ') { event.preventDefault(); toggle.click(); }
  });

  readAll.addEventListener('click', function () {
    readAll.disabled = true;
    post(base + '/read-all').then(function () {
      setUnread(0);
      list.querySelectorAll('.is-unread').forEach(function (el) { el.classList.remove('is-unread'); });
      list.querySelectorAll('.nx-bell-dot').forEach(function (el) { el.parentNode.removeChild(el); });
    }).catch(function () {
      readAll.disabled = false;
      if (window.NebrixToast) { window.NebrixToast.show('error', texts.failed || ''); }
    });
  });

  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && !panel.hidden) { close(true); }
  });
  document.addEventListener('click', function (event) {
    if (!panel.hidden && !root.contains(event.target)) { close(false); }
  });
  root.addEventListener('focusout', function (event) {
    if (!panel.hidden && event.relatedTarget && !root.contains(event.relatedTarget)) { close(false); }
  });

  // Refresh the badge when the user comes back to the tab (at most once a minute).
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState !== 'visible' || Date.now() - lastLoad < 60000) { return; }
    lastLoad = Date.now();
    fetch(base + '/feed', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (response) { return response.ok ? response.json() : null; })
      .then(function (data) { if (data) { setUnread(data.unread); } })
      .catch(function () { /* badge stays as it is */ });
  });

  readAll.disabled = badge.hidden;
})();

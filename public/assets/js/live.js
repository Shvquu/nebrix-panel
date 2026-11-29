/*
 * Nebrix – live status of services (server-sent events with a polling
 * fallback). Elements opt in with data-live-service="<id>" and
 * data-live-field="status|power|tasks"; the server renders the initial
 * state, so pages work without JavaScript. Texts arrive translated and are
 * inserted with textContent only.
 */
(function () {
  'use strict';

  var script = document.currentScript;
  if (!script || window.nxLive) { return; }

  var config = {
    stream: script.getAttribute('data-live-stream') || '/live/stream',
    status: script.getAttribute('data-live-status') || '/live/status',
    sse: script.getAttribute('data-live-sse') === '1',
    interval: Math.max(10, parseInt(script.getAttribute('data-live-interval') || '30', 10) || 30),
    reloadText: script.getAttribute('data-live-reload-text') || 'Reload'
  };

  var renderers = {};
  window.nxLive = { config: config, renderers: renderers };

  function start() {
    // A page may point the stream elsewhere (admin service page): <div data-live-config data-live-stream="…" data-live-status="…">
    var override = document.querySelector('[data-live-config]');
    if (override) {
      config.stream = override.getAttribute('data-live-stream') || config.stream;
      config.status = override.getAttribute('data-live-status') || config.status;
    }
    if (!document.querySelector('[data-live-service]')) { return; }

    var tab = null;
    try {
      tab = window.sessionStorage.getItem('nxLiveTab');
      if (!tab) {
        tab = Math.random().toString(36).slice(2, 12) + Date.now().toString(36);
        window.sessionStorage.setItem('nxLiveTab', tab);
      }
    } catch (e) {
      tab = Math.random().toString(36).slice(2, 12) + Date.now().toString(36);
    }
    tab = tab.replace(/[^A-Za-z0-9_-]/g, '').slice(0, 32);

    var pollTimer = null;
    var source = null;

    function poll() {
      fetch(config.status, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (response) { return response.ok ? response.json() : null; })
        .then(function (data) {
          if (data && data.services) { apply(data.services); }
          if (data && data.poll_seconds) { config.interval = Math.max(10, data.poll_seconds); }
        })
        .catch(function () { /* next attempt on the next interval */ })
        .then(function () { pollTimer = window.setTimeout(poll, config.interval * 1000); });
    }

    function fallback() {
      if (source) { source.close(); source = null; }
      if (!pollTimer) { pollTimer = window.setTimeout(poll, 1000); }
    }

    var retried = false;

    function connect() {
      source = new EventSource(config.stream + (config.stream.indexOf('?') === -1 ? '?' : '&') + 'tab=' + encodeURIComponent(tab));
      source.addEventListener('open', function () { retried = false; });
      source.addEventListener('services', function (event) {
        try { apply(JSON.parse(event.data).services || []); } catch (e) { /* ignore a broken event */ }
      });
      source.addEventListener('error', function () {
        // CLOSED: the server refused the stream (limits, disabled, signed out).
        if (!source || source.readyState !== EventSource.CLOSED) { return; }
        if (retried) { fallback(); return; }
        // Try once more after a few seconds (a reload of this tab may still hold its slot), then poll.
        retried = true;
        source.close();
        source = null;
        window.setTimeout(function () { if (!pollTimer) { connect(); } }, 6000);
      });
    }

    if (config.sse && window.EventSource) {
      connect();
    } else {
      fallback();
    }
    window.addEventListener('pagehide', function () { if (source) { source.close(); } });
  }

  function apply(services) {
    services.forEach(function (service) {
      document.querySelectorAll('[data-live-service="' + String(service.id).replace(/[^0-9]/g, '') + '"]').forEach(function (element) {
        var field = element.getAttribute('data-live-field') || 'status';
        if (renderers[field]) { renderers[field](element, service); }
      });
    });
  }

  renderers.status = function (element, service) {
    element.textContent = service.status_label;
    Array.prototype.slice.call(element.classList).forEach(function (name) {
      if (name.indexOf('badge-') === 0 && name !== 'badge-sentence') { element.classList.remove(name); }
    });
    element.classList.add(service.status_class);
    element.setAttribute('data-status', service.status);
  };

  renderers.power = function (element, service) {
    element.classList.toggle('hidden', !service.power);
    element.setAttribute('data-power', service.power || '');
    element.setAttribute('aria-label', service.power_label || '');
    element.setAttribute('title', service.power_label || '');
  };

  renderers.tasks = function (element, service) {
    var tasks = service.tasks || [];
    var before = element.querySelectorAll('.live-task').length;
    while (element.firstChild) { element.removeChild(element.firstChild); }
    tasks.forEach(function (task) {
      element.appendChild((renderers.task || defaultTask)(task));
    });
    element.classList.toggle('hidden', tasks.length === 0);

    // The page shows a setup state that is over, or a task ended: show the new page.
    var shown = element.getAttribute('data-live-reload');
    if (shown !== null && (service.status !== shown || tasks.length < before)) {
      reloadSoon();
    }
  };

  // Same markup as resources/views/live/_tasks.twig: label, phase · percent, native <progress>.
  function defaultTask(task) {
    var active = ['queued', 'running', 'finishing'].indexOf(task.state) !== -1;
    var hasPercent = typeof task.percent === 'number';
    var row = document.createElement('div');
    row.className = 'live-task';
    row.setAttribute('data-kind', task.kind);
    row.setAttribute('data-state', task.state);

    var head = document.createElement('div');
    head.className = 'live-task-head';
    var label = document.createElement('span');
    label.className = 'live-task-label';
    label.textContent = task.label + (active ? ' …' : '');
    head.appendChild(label);
    if (task.phase || hasPercent) {
      var meta = document.createElement('span');
      meta.className = 'live-task-meta';
      meta.textContent = (task.phase || '') + (task.phase && hasPercent ? ' · ' : '') + (hasPercent ? task.percent + ' %' : '');
      head.appendChild(meta);
    }
    row.appendChild(head);

    if (active) {
      var bar = document.createElement('progress');
      bar.className = 'live-progress';
      bar.max = 100;
      bar.setAttribute('aria-label', task.label);
      if (hasPercent) {
        bar.value = task.percent;
        bar.textContent = task.percent + ' %';
      }
      row.appendChild(bar);
    }
    return row;
  }

  var reloadPending = false;
  function reloadSoon() {
    if (reloadPending) { return; }
    reloadPending = true;
    var active = document.activeElement;
    var typing = active && /^(INPUT|TEXTAREA|SELECT)$/.test(active.tagName);
    if (!typing) {
      window.setTimeout(function () { window.location.reload(); }, 800);
      return;
    }
    // Do not discard what the user is typing: offer the reload instead.
    var notice = document.createElement('div');
    notice.className = 'alert alert-info live-reload';
    notice.setAttribute('role', 'status');
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-sm btn-outline';
    button.textContent = config.reloadText;
    button.addEventListener('click', function () { window.location.reload(); });
    notice.appendChild(button);
    var main = document.querySelector('main') || document.body;
    main.insertBefore(notice, main.firstChild);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();

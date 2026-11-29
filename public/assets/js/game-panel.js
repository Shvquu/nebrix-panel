/*
 * Nebrix – "Play now" section of game servers: players and version from
 * the panel's status query (/services/{id}/play-status, cached 30 s on the
 * server). Values are inserted with textContent; refreshed every 30 s while
 * the page is visible.
 */
(function () {
  'use strict';

  document.querySelectorAll('[data-play-status]').forEach(function (box) {
    var url = box.getAttribute('data-play-status');
    var motd = document.querySelector('[data-play-field="motd"]');
    var field = function (name) { return box.querySelector('[data-play-field="' + name + '"]'); };

    function badge(text, className) {
      var span = document.createElement('span');
      span.className = 'badge ' + className;
      span.textContent = text;
      return span;
    }

    function show(data) {
      var state = field('state');
      while (state.firstChild) { state.removeChild(state.firstChild); }
      if (data && data.reachable) {
        state.appendChild(badge(box.getAttribute('data-text-reachable'), 'badge-success'));
        field('players').textContent = data.players + ' / ' + data.max_players;
        field('version').textContent = data.version || '–';
        field('latency').textContent = data.latency_ms + ' ms';
      } else {
        state.appendChild(badge(box.getAttribute('data-text-unreachable'), 'badge-neutral'));
        ['players', 'version', 'latency'].forEach(function (name) { field(name).textContent = '–'; });
      }
      if (motd) {
        var text = data && data.reachable ? (data.motd || data.name || '') : '';
        motd.textContent = text;
        motd.classList.toggle('hidden', text === '');
      }
    }

    function load() {
      if (document.visibilityState === 'hidden') { return; }
      fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (response) { return response.ok ? response.json() : null; })
        .then(function (data) { if (data) { show(data); } })
        .catch(function () { /* next attempt on the next interval */ });
    }

    load();
    window.setInterval(load, 30000);
  });
})();

/*
 * Service cards (service list and dashboard): copy buttons and the
 * card/table toggle of the service list. No inline code (CSP); texts come
 * from data attributes rendered by the server.
 */
(function () {
  'use strict';

  var live = document.querySelector('[data-dash-live]');
  var VIEW_KEY = 'nx.services.view';

  function announce(text) {
    if (!live || !text) { return; }
    live.textContent = '';
    // A new text node after a short delay is announced again by screen readers.
    window.setTimeout(function () { live.textContent = text; }, 50);
  }

  // ------------------------------------------------------------ copy buttons
  function fallbackCopy(text) {
    var area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.className = 'sr-only';
    document.body.appendChild(area);
    area.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    document.body.removeChild(area);
    return ok;
  }

  function copied(button) {
    button.classList.add('is-copied');
    announce(live ? live.getAttribute('data-copied') : '');
    window.setTimeout(function () { button.classList.remove('is-copied'); }, 1600);
  }

  function failed() {
    announce(live ? live.getAttribute('data-copy-failed') : '');
  }

  document.addEventListener('click', function (event) {
    var button = event.target instanceof Element ? event.target.closest('[data-copy-text]') : null;
    if (!button) { return; }
    event.preventDefault();
    var text = button.getAttribute('data-copy-text') || '';
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(function () { copied(button); }, function () {
        if (fallbackCopy(text)) { copied(button); } else { failed(); }
      });
    } else if (fallbackCopy(text)) {
      copied(button);
    } else {
      failed();
    }
  });

  // ------------------------------------------------------- card/table toggle
  var toggle = document.querySelector('[data-view-toggle]');
  if (!toggle) { return; }

  function stored() {
    try { return window.localStorage.getItem(VIEW_KEY); } catch (e) { return null; }
  }

  function remember(view) {
    try { window.localStorage.setItem(VIEW_KEY, view); } catch (e) { /* storage unavailable: the choice is not remembered */ }
  }

  function show(view) {
    document.querySelectorAll('[data-view-panel]').forEach(function (panel) {
      var active = panel.getAttribute('data-view-panel') === view;
      panel.classList.toggle('hidden', !active);
      // Form fields of the hidden view are not submitted (bulk selection).
      panel.querySelectorAll('input, select, button').forEach(function (field) {
        if (field.hasAttribute('data-view-field')) { field.disabled = !active; }
      });
    });
    toggle.querySelectorAll('[data-view]').forEach(function (button) {
      button.setAttribute('aria-pressed', button.getAttribute('data-view') === view ? 'true' : 'false');
    });
    document.dispatchEvent(new CustomEvent('nx:services-view', { detail: { view: view } }));
  }

  toggle.hidden = false;
  toggle.querySelectorAll('[data-view]').forEach(function (button) {
    button.addEventListener('click', function () {
      var view = button.getAttribute('data-view');
      show(view);
      remember(view);
    });
  });
  var initial = stored();
  if (initial === 'table' || initial === 'cards') { show(initial); }
})();

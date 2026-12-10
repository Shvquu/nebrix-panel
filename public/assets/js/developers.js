/*
 * Developer documentation (/developers): endpoint search, tabs and copy
 * buttons. Progressive enhancement – without JavaScript every tab panel is
 * shown and the code can be selected by hand.
 */
(function () {
  'use strict';

  // ---------------------------------------------------------------- search
  function initSearch() {
    var input = document.getElementById('dev-search');
    if (!input) return;
    var empty = document.getElementById('dev-search-empty');
    var items = Array.prototype.slice.call(document.querySelectorAll('[data-dev-item]'));
    var groups = Array.prototype.slice.call(document.querySelectorAll('[data-dev-group]'));

    function apply() {
      var terms = input.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
      var visible = 0;
      items.forEach(function (item) {
        var text = item.getAttribute('data-dev-search') || '';
        var match = terms.every(function (term) { return text.indexOf(term) !== -1; });
        item.hidden = !match;
        if (match && item.tagName === 'ARTICLE') visible++;
      });
      groups.forEach(function (group) {
        var any = group.querySelector('[data-dev-item]:not([hidden])');
        group.hidden = !any;
        if (terms.length > 0 && any && group.tagName === 'DETAILS') group.open = true;
      });
      if (empty) empty.hidden = visible > 0 || terms.length === 0;
    }

    // Small screens: the contents start collapsed, so the guide stays in view.
    if (window.matchMedia && window.matchMedia('(max-width: 900px)').matches) {
      groups.forEach(function (group) { if (group.tagName === 'DETAILS') group.open = false; });
    }

    input.addEventListener('input', apply);
    input.addEventListener('keydown', function (event) {
      if (event.key === 'Escape') { input.value = ''; apply(); }
      if (event.key === 'Enter') {
        var first = document.querySelector('article[data-dev-item]:not([hidden])');
        if (first) { event.preventDefault(); location.hash = first.id; }
      }
    });
    document.addEventListener('keydown', function (event) {
      var target = event.target;
      var typing = target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.isContentEditable);
      if (event.key === '/' && !typing && !event.ctrlKey && !event.metaKey) {
        event.preventDefault();
        input.focus();
      }
    });
  }

  // ---------------------------------------------------------------- tabs
  function initTabs() {
    Array.prototype.forEach.call(document.querySelectorAll('[data-dev-tabs]'), function (container) {
      var tabs = Array.prototype.slice.call(container.querySelectorAll('[data-dev-tab]'));
      var panels = Array.prototype.slice.call(container.querySelectorAll('[data-dev-panel]'));
      if (tabs.length === 0) return;

      function select(name, focus) {
        tabs.forEach(function (tab) {
          var active = tab.getAttribute('data-dev-tab') === name;
          tab.setAttribute('aria-selected', active ? 'true' : 'false');
          tab.tabIndex = active ? 0 : -1;
          if (active && focus) tab.focus();
        });
        panels.forEach(function (panel) {
          panel.classList.toggle('is-active', panel.getAttribute('data-dev-panel') === name);
        });
      }

      tabs.forEach(function (tab, index) {
        tab.addEventListener('click', function () { select(tab.getAttribute('data-dev-tab'), false); });
        tab.addEventListener('keydown', function (event) {
          var next = null;
          if (event.key === 'ArrowRight') next = tabs[(index + 1) % tabs.length];
          if (event.key === 'ArrowLeft') next = tabs[(index - 1 + tabs.length) % tabs.length];
          if (next) { event.preventDefault(); select(next.getAttribute('data-dev-tab'), true); }
        });
      });
      container.classList.add('dev-tabs-ready');
      // Windows visitors see the Windows tab first.
      var preferred = /Windows/.test(navigator.userAgent) && container.querySelector('[data-dev-tab="windows"]') ? 'windows' : tabs[0].getAttribute('data-dev-tab');
      select(preferred, false);
    });
  }

  // ---------------------------------------------------------------- copy
  function initCopy() {
    var canCopy = !!(navigator.clipboard && window.isSecureContext);
    Array.prototype.forEach.call(document.querySelectorAll('[data-dev-copy]'), function (button) {
      if (!canCopy) { button.hidden = true; return; }
      var label = button.textContent;
      button.addEventListener('click', function () {
        var pre = button.parentNode.querySelector('pre');
        if (!pre) return;
        navigator.clipboard.writeText(pre.textContent).then(function () {
          button.textContent = button.getAttribute('data-copied') || label;
          setTimeout(function () { button.textContent = label; }, 1600);
        });
      });
    });
  }

  function init() { initSearch(); initTabs(); initCopy(); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();

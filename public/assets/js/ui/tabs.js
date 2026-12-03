/*
 * Nebrix – tabs (DOCUMENTATION/COMPONENT_ARCHITECTURE.md "Tabs", JavaScript mode).
 * Markup: <nav class="ui-tabs" data-ui-tabs> with <a href="#panel-id"> links and
 * <section class="ui-tabpanel" id="panel-id"> panels anywhere on the page.
 * Without JavaScript every section stays visible and the links jump to them (plain links,
 * no tab roles). With it, the tablist / tab / tabpanel roles are set here and one
 * panel is shown at a time: click, ArrowLeft/ArrowRight, Home and End switch with a roving
 * tabindex; the active key is kept in the URL hash (data-tabs-hash) so a reload and links
 * such as /services/1#addons open the right tab.
 */
(function () {
  'use strict';

  document.querySelectorAll('[data-ui-tabs]').forEach(function (list) {
    var tabs = Array.prototype.slice.call(list.querySelectorAll('a[href^="#"]'));
    var panels = tabs.map(function (tab) {
      var href = tab.getAttribute('href') || '';
      return href.charAt(0) === '#' ? document.getElementById(href.slice(1)) : null;
    });
    if (tabs.length < 2 || panels.indexOf(null) !== -1) { return; }
    var useHash = list.hasAttribute('data-tabs-hash');
    list.setAttribute('role', 'tablist');

    function select(index, focus, updateHash) {
      tabs.forEach(function (tab, i) {
        var active = i === index;
        tab.setAttribute('aria-selected', active ? 'true' : 'false');
        tab.setAttribute('tabindex', active ? '0' : '-1');
        tab.classList.toggle('is-active', active);
        panels[i].hidden = !active;
      });
      if (focus) { tabs[index].focus(); }
      if (useHash && updateHash && window.history && window.history.replaceState) {
        window.history.replaceState(null, '', '#' + panels[index].id);
      }
    }

    tabs.forEach(function (tab, index) {
      var panel = panels[index];
      if (!tab.id) { tab.id = panel.id + '-tab'; }
      tab.setAttribute('role', 'tab');
      panel.setAttribute('role', 'tabpanel');
      tab.setAttribute('aria-controls', panel.id);
      panel.setAttribute('aria-labelledby', tab.id);
      if (!panel.hasAttribute('tabindex')) { panel.setAttribute('tabindex', '0'); }
      tab.addEventListener('click', function (event) {
        event.preventDefault();
        select(index, false, true);
      });
      tab.addEventListener('keydown', function (event) {
        var next = null;
        if (event.key === 'ArrowRight') { next = (index + 1) % tabs.length; }
        else if (event.key === 'ArrowLeft') { next = (index - 1 + tabs.length) % tabs.length; }
        else if (event.key === 'Home') { next = 0; }
        else if (event.key === 'End') { next = tabs.length - 1; }
        if (next === null) { return; }
        event.preventDefault();
        select(next, true, true);
      });
    });

    // Initial tab: the hash (a panel id, or an element inside a panel), else the first tab.
    var initial = 0;
    var hash = window.location.hash ? window.location.hash.slice(1) : '';
    if (hash) {
      var target = document.getElementById(hash);
      panels.forEach(function (panel, i) {
        if (target && (panel === target || panel.contains(target))) { initial = i; }
      });
    }
    select(initial, false, false);
    window.addEventListener('hashchange', function () {
      var id = window.location.hash.slice(1);
      var element = id ? document.getElementById(id) : null;
      panels.forEach(function (panel, i) {
        if (element && (panel === element || panel.contains(element))) { select(i, false, false); }
      });
    });
  });
})();

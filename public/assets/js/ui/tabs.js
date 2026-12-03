/*
 * Nebrix – tabs (DOCUMENTATION/COMPONENT_ARCHITECTURE.md "Tabs", JavaScript mode).
 * One script for both kinds of markup that carry data-ui-tabs:
 *
 *  - Link tabs: <nav class="ui-tabs" data-ui-tabs> with <a href="#panel-id"> links and
 *    <section class="ui-tabpanel" id="panel-id"> panels anywhere on the page. Without
 *    JavaScript every section stays visible and the links jump to them (plain links, no
 *    tab roles). With it, the tablist / tab / tabpanel roles are set here and one panel
 *    is shown at a time; the active panel is kept in the URL hash (data-tabs-hash) so a
 *    reload and links such as /services/1#tab-addons open the right tab.
 *  - Button tabs inside a card: <div role="tablist" data-ui-tabs> with [role="tab"]
 *    buttons that name their panel in aria-controls; the server renders the selected
 *    tab (aria-selected="true") and hides the other panels with the hidden attribute.
 *
 * Click selects; arrow keys, Home and End move between the tabs (roving tabindex).
 * Distinct from the older [data-tabs] contract of app.js. No inline code (CSP).
 */
(function () {
  'use strict';

  document.querySelectorAll('[data-ui-tabs]').forEach(function (list) {
    var buttons = Array.prototype.filter.call(list.querySelectorAll('[role="tab"]'), function (tab) { return tab.getAttribute('aria-controls'); });
    var links = buttons.length ? [] : Array.prototype.slice.call(list.querySelectorAll('a[href^="#"]'));
    var linkMode = buttons.length === 0;
    var tabs = linkMode ? links : buttons;
    var panels = tabs.map(function (tab) {
      return document.getElementById(linkMode ? (tab.getAttribute('href') || '').slice(1) : tab.getAttribute('aria-controls'));
    });
    if (tabs.length === 0 || (linkMode && (tabs.length < 2 || panels.indexOf(null) !== -1))) { return; }
    var useHash = linkMode && list.hasAttribute('data-tabs-hash');

    function select(index, focus, updateHash) {
      tabs.forEach(function (tab, i) {
        var active = i === index;
        tab.setAttribute('aria-selected', active ? 'true' : 'false');
        tab.tabIndex = active ? 0 : -1;
        if (linkMode) { tab.classList.toggle('is-active', active); }
        if (panels[i]) { panels[i].hidden = !active; }
      });
      if (focus) { tabs[index].focus(); }
      if (useHash && updateHash && window.history && window.history.replaceState) {
        window.history.replaceState(null, '', '#' + panels[index].id);
      }
    }

    function panelOf(id) {
      var element = id ? document.getElementById(id) : null;
      var found = -1;
      panels.forEach(function (panel, i) {
        if (element && panel && (panel === element || panel.contains(element))) { found = i; }
      });
      return found;
    }

    var initial = 0;
    tabs.forEach(function (tab, index) {
      var panel = panels[index];
      if (linkMode) {
        if (!tab.id) { tab.id = panel.id + '-tab'; }
        tab.setAttribute('role', 'tab');
        tab.setAttribute('aria-controls', panel.id);
        panel.setAttribute('role', 'tabpanel');
        panel.setAttribute('aria-labelledby', tab.id);
        if (!panel.hasAttribute('tabindex')) { panel.setAttribute('tabindex', '0'); }
      } else if (tab.getAttribute('aria-selected') === 'true') {
        initial = index;
      }
      tab.addEventListener('click', function (event) {
        if (linkMode) { event.preventDefault(); }
        select(index, false, true);
      });
      tab.addEventListener('keydown', function (event) {
        var next = null;
        if (event.key === 'ArrowRight' || event.key === 'ArrowDown') { next = (index + 1) % tabs.length; }
        else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') { next = (index - 1 + tabs.length) % tabs.length; }
        else if (event.key === 'Home') { next = 0; }
        else if (event.key === 'End') { next = tabs.length - 1; }
        if (next === null) { return; }
        event.preventDefault();
        select(next, true, true);
      });
    });

    if (linkMode) {
      list.setAttribute('role', 'tablist');
      // Initial tab: the hash (a panel id, or an element inside a panel), else the first tab.
      var fromHash = panelOf(window.location.hash ? window.location.hash.slice(1) : '');
      if (fromHash !== -1) { initial = fromHash; }
      window.addEventListener('hashchange', function () {
        var index = panelOf(window.location.hash.slice(1));
        if (index !== -1) { select(index, false, false); }
      });
    }
    select(initial, false, false);
  });
})();

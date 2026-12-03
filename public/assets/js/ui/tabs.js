/*
 * Nebrix – tabs inside a card (macros/ui.twig style): <div role="tablist"
 * data-ui-tabs> with [role="tab"] buttons that name their panel in
 * aria-controls; the server renders the selected tab (aria-selected="true")
 * and hides the other panels with the hidden attribute. Click selects;
 * arrow keys, Home and End move between the tabs (roving tabindex). Distinct
 * from the older [data-tabs] contract of app.js. No inline code (CSP).
 */
(function () {
  'use strict';

  document.querySelectorAll('[data-ui-tabs]').forEach(function (list) {
    var tabs = Array.prototype.filter.call(list.querySelectorAll('[role="tab"]'), function (tab) { return tab.getAttribute('aria-controls'); });
    if (tabs.length === 0) { return; }

    function select(tab, focus) {
      tabs.forEach(function (other) {
        var active = other === tab;
        other.setAttribute('aria-selected', active ? 'true' : 'false');
        other.tabIndex = active ? 0 : -1;
        var panel = document.getElementById(other.getAttribute('aria-controls'));
        if (panel) { panel.hidden = !active; }
      });
      if (focus) { tab.focus(); }
    }

    tabs.forEach(function (tab, index) {
      tab.tabIndex = tab.getAttribute('aria-selected') === 'true' ? 0 : -1;
      tab.addEventListener('click', function () { select(tab, false); });
      tab.addEventListener('keydown', function (event) {
        var target = null;
        if (event.key === 'ArrowRight' || event.key === 'ArrowDown') { target = tabs[(index + 1) % tabs.length]; }
        else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') { target = tabs[(index - 1 + tabs.length) % tabs.length]; }
        else if (event.key === 'Home') { target = tabs[0]; }
        else if (event.key === 'End') { target = tabs[tabs.length - 1]; }
        if (target) { event.preventDefault(); select(target, true); }
      });
    });
  });
})();

/*
 * Nebrix – dropdown menus (macros/ui.twig ui.menu): <div data-menu> with a
 * [data-menu-toggle] button (aria-haspopup="menu", aria-expanded) and a
 * [role="menu"] panel of menuitem / menuitemradio entries. Click, Enter, Space,
 * ArrowDown (first entry) and ArrowUp (last entry) open; arrow keys, Home and End
 * move; Escape closes and returns the focus; Tab, a click outside or the focus
 * leaving the menu close it. Entries close the menu when activated unless they
 * carry data-menu-keep. One menu is open at a time.
 */
(function () {
  'use strict';

  var open = null;

  function entries(menu) {
    return Array.prototype.filter.call(menu.panel.querySelectorAll('[role^="menuitem"]'), function (item) {
      return !item.hidden && !item.disabled && item.closest('[hidden]') === null;
    });
  }

  function show(menu, index) {
    if (open && open !== menu) { hide(open, false); }
    menu.panel.hidden = false;
    menu.toggle.setAttribute('aria-expanded', 'true');
    open = menu;
    var list = entries(menu);
    if (typeof index === 'number' && list.length) {
      list[(index + list.length) % list.length].focus();
    }
  }

  function hide(menu, focusToggle) {
    if (menu.panel.hidden) { return; }
    menu.panel.hidden = true;
    menu.toggle.setAttribute('aria-expanded', 'false');
    if (open === menu) { open = null; }
    if (focusToggle) { menu.toggle.focus(); }
  }

  document.querySelectorAll('[data-menu]').forEach(function (root) {
    var toggle = root.querySelector('[data-menu-toggle]');
    var panel = root.querySelector('[role="menu"]');
    if (!toggle || !panel) { return; }
    var menu = { root: root, toggle: toggle, panel: panel };
    panel.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
    root.setAttribute('data-menu-ready', '');

    toggle.addEventListener('click', function () {
      if (panel.hidden) { show(menu, 0); } else { hide(menu, false); }
    });
    toggle.addEventListener('keydown', function (event) {
      if (event.key === 'ArrowDown') { event.preventDefault(); show(menu, 0); }
      else if (event.key === 'ArrowUp') { event.preventDefault(); show(menu, -1); }
    });
    panel.addEventListener('keydown', function (event) {
      var list = entries(menu);
      var index = list.indexOf(document.activeElement);
      if (!list.length) { return; }
      switch (event.key) {
        case 'ArrowDown': event.preventDefault(); list[(index + 1) % list.length].focus(); break;
        case 'ArrowUp': event.preventDefault(); list[(index - 1 + list.length) % list.length].focus(); break;
        case 'Home': event.preventDefault(); list[0].focus(); break;
        case 'End': event.preventDefault(); list[list.length - 1].focus(); break;
        case 'Escape': event.preventDefault(); hide(menu, true); break;
        case 'Tab': hide(menu, false); break;
        default: break;
      }
    });
    panel.addEventListener('click', function (event) {
      var item = event.target.closest('[role^="menuitem"]');
      if (!item || item.hasAttribute('data-menu-keep')) { return; }
      // Links navigate, submit buttons post their form; other entries return the focus to the button.
      hide(menu, item.tagName !== 'A' && item.type !== 'submit');
    });
  });

  document.addEventListener('click', function (event) {
    if (open && !open.root.contains(event.target)) { hide(open, false); }
  });
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && open) { hide(open, true); }
  });
  document.addEventListener('focusin', function (event) {
    if (open && !open.root.contains(event.target)) { hide(open, false); }
  });
})();

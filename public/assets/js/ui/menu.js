/*
 * Nebrix – dropdown menus (macros/ui.twig ui.menu): <div data-menu> with a
 * [data-menu-toggle] button (aria-haspopup="menu", aria-expanded) and a
 * [role="menu"] panel of menuitem / menuitemradio entries. Click, Enter, Space,
 * ArrowDown (first entry) and ArrowUp (last entry) open; arrow keys, Home and End
 * move; Escape closes and returns the focus; Tab, a click outside or the focus
 * leaving the menu close it. Entries close the menu when activated unless they
 * carry data-menu-keep. One menu is open at a time.
 *
 * A panel that a scrolling or clipping ancestor (table wrapper, card) or the
 * viewport would cut off is taken out of that box: it becomes fixed
 * (data-menu-fixed), is placed at the button – above it when there is no room
 * below – and closes when the page scrolls or resizes.
 */
(function () {
  'use strict';

  var open = null;
  var placedAt = 0;

  function entries(menu) {
    return Array.prototype.filter.call(menu.panel.querySelectorAll('[role^="menuitem"]'), function (item) {
      return !item.hidden && !item.disabled && item.closest('[hidden]') === null;
    });
  }

  function clipBox(element) {
    for (var node = element.parentElement; node && node !== document.body; node = node.parentElement) {
      var style = window.getComputedStyle(node);
      if (style.position === 'fixed') { return null; }
      if (style.overflowX !== 'visible' || style.overflowY !== 'visible') { return node.getBoundingClientRect(); }
    }
    return null;
  }

  function unplace(panel) {
    if (!panel.hasAttribute('data-menu-fixed')) { return; }
    panel.removeAttribute('data-menu-fixed');
    panel.style.removeProperty('top');
    panel.style.removeProperty('left');
  }

  function place(menu) {
    var panel = menu.panel;
    unplace(panel);
    if (window.getComputedStyle(panel).position === 'fixed') { return; }
    var width = panel.offsetWidth;
    var height = panel.offsetHeight;
    var rect = panel.getBoundingClientRect();
    var left = rect.left + (rect.width - width) / 2;
    var top = rect.top + (rect.height - height) / 2;
    var viewW = document.documentElement.clientWidth;
    var viewH = document.documentElement.clientHeight;
    // The fixed bars of the shell cover the page: the room for a panel lies between them.
    var bar = document.querySelector('.ui-topbar');
    var dock = document.querySelector('.nx-bottom-nav');
    var viewTop = bar ? Math.max(0, bar.getBoundingClientRect().bottom) : 0;
    if (dock && dock.offsetHeight) { viewH = Math.min(viewH, dock.getBoundingClientRect().top); }
    var box = clipBox(panel);
    var fits = left >= 0 && left + width <= viewW && top >= viewTop && top + height <= viewH
      && (!box || (left >= box.left && left + width <= box.right && top >= box.top && top + height <= box.bottom));
    if (fits) { return; }
    var button = menu.toggle.getBoundingClientRect();
    var gap = 6;
    var below = button.bottom + gap;
    if (below + height > viewH && button.top - gap - height >= viewTop) { below = button.top - gap - height; }
    panel.setAttribute('data-menu-fixed', '');
    placedAt = Date.now();
    panel.style.setProperty('top', Math.max(viewTop + gap, Math.min(below, viewH - height - gap)) + 'px');
    panel.style.setProperty('left', Math.max(gap, Math.min(left, viewW - width - gap)) + 'px');
  }

  function show(menu, index) {
    if (open && open !== menu) { hide(open, false); }
    menu.panel.hidden = false;
    place(menu);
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
    unplace(menu.panel);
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
  // A fixed panel does not follow its button: close it instead of leaving it behind.
  function closeFixed(event) {
    if (!open || !open.panel.hasAttribute('data-menu-fixed')) { return; }
    if (event.type === 'scroll' && event.target instanceof Node && open.panel.contains(event.target)) { return; }
    // Scroll events are delivered a frame late: one from before the panel was placed says nothing about it.
    if (event.type === 'scroll' && Date.now() - placedAt < 150) { return; }
    hide(open, false);
  }
  window.addEventListener('scroll', closeFixed, { capture: true, passive: true });
  window.addEventListener('resize', closeFixed);
})();

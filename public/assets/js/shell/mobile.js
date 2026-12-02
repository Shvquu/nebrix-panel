/*
 * Nebrix – the side menu as a drawer on screens below 1024 px: the menu button of
 * the top bar ([data-sidebar-toggle]) and "Menu" of the bottom navigation
 * ([data-sheet-toggle]) open it (focus moves into it, the page behind is inert,
 * Escape / the backdrop / the buttons close it and return the focus). Without
 * JavaScript "Menu" is an anchor to #portal-sidebar, which CSS shows with :target.
 */
(function () {
  'use strict';

  var sheet = document.getElementById('portal-sidebar');
  var backdrop = document.querySelector('[data-sheet-backdrop]');
  var main = document.querySelector('[data-shell-main]');
  var toggles = Array.prototype.slice.call(document.querySelectorAll('[data-sheet-toggle], [data-sidebar-toggle]'));
  if (!sheet || !backdrop || !toggles.length) { return; }

  var mobile = window.matchMedia('(max-width: 1023px)');
  var opener = null;
  toggles.forEach(function (toggle) {
    if (toggle.tagName === 'A') { toggle.setAttribute('role', 'button'); }
    toggle.setAttribute('aria-expanded', 'false');
  });

  function isOpen() { return sheet.classList.contains('is-open'); }

  function open(toggle) {
    opener = toggle;
    sheet.classList.add('is-open');
    sheet.setAttribute('role', 'dialog');
    sheet.setAttribute('aria-modal', 'true');
    backdrop.hidden = false;
    toggles.forEach(function (t) { t.setAttribute('aria-expanded', 'true'); });
    document.documentElement.classList.add('nx-sheet-open');
    if (main) { main.inert = true; }
    var current = sheet.querySelector('.p-nav a.is-active') || sheet.querySelector('.p-nav a');
    if (current) {
      current.focus({ preventScroll: true });
      sheet.scrollTop = Math.max(0, current.offsetTop - sheet.clientHeight / 3);
    }
  }

  function close(returnFocus) {
    if (!isOpen()) { return; }
    sheet.classList.remove('is-open');
    sheet.removeAttribute('role');
    sheet.removeAttribute('aria-modal');
    backdrop.hidden = true;
    toggles.forEach(function (t) { t.setAttribute('aria-expanded', 'false'); });
    document.documentElement.classList.remove('nx-sheet-open');
    if (main) { main.inert = false; }
    if (returnFocus && opener) { opener.focus({ preventScroll: true }); }
  }

  toggles.forEach(function (toggle) {
    toggle.addEventListener('click', function (event) {
      if (!mobile.matches) { return; }
      event.preventDefault();
      if (isOpen()) { close(true); } else { open(toggle); }
    });
    toggle.addEventListener('keydown', function (event) {
      if (event.key === ' ' && toggle.tagName === 'A') { event.preventDefault(); toggle.click(); }
    });
  });
  backdrop.addEventListener('click', function () { close(true); });
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && isOpen()) { close(true); }
  });
  // Leaving the small layout (rotation, resize) closes the drawer.
  var onChange = function () { if (!mobile.matches) { close(false); } };
  if (typeof mobile.addEventListener === 'function') { mobile.addEventListener('change', onChange); }

  // Keep the keyboard inside the open drawer (the buttons that close it stay reachable).
  document.addEventListener('focusin', function (event) {
    if (!isOpen() || sheet.contains(event.target)) { return; }
    if (toggles.some(function (t) { return t.contains(event.target); }) || (event.target.closest && event.target.closest('[data-bottom-nav]'))) { return; }
    var first = sheet.querySelector('a, button');
    if (first) { first.focus({ preventScroll: true }); }
  });
})();

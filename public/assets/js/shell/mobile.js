/*
 * Nebrix – bottom navigation of the customer area on small screens: "Menu"
 * opens the side menu as a sheet (focus moves into it, the page behind is
 * inert, Escape / the backdrop / "Menu" close it and return the focus).
 */
(function () {
  'use strict';

  var toggle = document.querySelector('[data-sheet-toggle]');
  var sheet = document.getElementById('portal-sidebar');
  var backdrop = document.querySelector('[data-sheet-backdrop]');
  var main = document.querySelector('.app > .main');
  if (!toggle || !sheet || !backdrop) { return; }

  var mobile = window.matchMedia('(max-width: 768px)');
  toggle.setAttribute('role', 'button');
  toggle.setAttribute('aria-expanded', 'false');

  function isOpen() { return sheet.classList.contains('is-open'); }

  function open() {
    sheet.classList.add('is-open', 'is-sheet');
    sheet.setAttribute('role', 'dialog');
    sheet.setAttribute('aria-modal', 'true');
    sheet.setAttribute('aria-label', toggle.textContent.replace(/\s+/g, ' ').trim());
    backdrop.hidden = false;
    toggle.setAttribute('aria-expanded', 'true');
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
    sheet.removeAttribute('aria-label');
    backdrop.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
    document.documentElement.classList.remove('nx-sheet-open');
    if (main) { main.inert = false; }
    if (returnFocus) { toggle.focus({ preventScroll: true }); }
  }

  toggle.addEventListener('click', function (event) {
    if (!mobile.matches) { return; }
    event.preventDefault();
    if (isOpen()) { close(true); } else { open(); }
  });
  toggle.addEventListener('keydown', function (event) {
    if (event.key === ' ') { event.preventDefault(); toggle.click(); }
  });
  backdrop.addEventListener('click', function () { close(true); });
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && isOpen()) { close(true); }
  });
  // Leaving the small layout (rotation, resize) closes the sheet.
  var onChange = function () { if (!mobile.matches) { close(false); sheet.classList.remove('is-sheet'); } };
  if (typeof mobile.addEventListener === 'function') { mobile.addEventListener('change', onChange); }

  // Keep the keyboard inside the open sheet (the bottom bar stays reachable to close it).
  document.addEventListener('focusin', function (event) {
    if (isOpen() && !sheet.contains(event.target) && !toggle.contains(event.target) && !(event.target.closest && event.target.closest('[data-bottom-nav]'))) {
      var first = sheet.querySelector('a, button');
      if (first) { first.focus({ preventScroll: true }); }
    }
  });
})();

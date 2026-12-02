/*
 * Nebrix – application shell: theme selection (Light / Dark / System written to the
 * nx_theme cookie the server reads; "system" deletes it) and the collapsible menu
 * rail on wide screens (html[data-sidebar="collapsed"], remembered in localStorage
 * and the nx_sidebar cookie so the server renders it without a flash). The drawer on
 * small screens is shell/mobile.js. No inline scripts (strict CSP).
 * Other scripts: window.NebrixShell.toggleTheme() / setTheme(name) / setCollapsed(bool).
 */
(function () {
  'use strict';

  var root = document.documentElement;
  var desktop = window.matchMedia('(min-width: 1024px)');
  var YEAR = 31536000;

  function cookie(name, value, maxAge) {
    document.cookie = name + '=' + value + '; path=/; max-age=' + maxAge + '; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
  }

  // ------------------------------------------------------------------- theme
  function effectiveTheme() {
    var theme = root.getAttribute('data-theme');
    if (theme === 'light' || theme === 'dark') { return theme; }
    return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  }

  function setTheme(theme) {
    if (theme !== 'light' && theme !== 'dark') { theme = 'system'; }
    root.setAttribute('data-theme', theme);
    if (theme === 'system') { cookie('nx_theme', '', 0); } else { cookie('nx_theme', theme, YEAR); }
    document.querySelectorAll('[data-theme-set]').forEach(function (item) {
      item.setAttribute('aria-checked', item.getAttribute('data-theme-set') === theme ? 'true' : 'false');
    });
    document.querySelectorAll('[data-menu-toggle][aria-controls="ui-theme-menu"]').forEach(function (button) {
      var current = button.querySelector('.icon');
      var template = document.querySelector('[data-theme-set="' + theme + '"] .icon');
      if (current && template) { button.replaceChild(template.cloneNode(true), current); }
    });
  }

  function toggleTheme() {
    setTheme(effectiveTheme() === 'dark' ? 'light' : 'dark');
  }

  document.addEventListener('click', function (event) {
    var set = event.target.closest('[data-theme-set]');
    if (set) { setTheme(set.getAttribute('data-theme-set')); return; }
    if (event.target.closest('[data-theme-toggle]')) { toggleTheme(); }
  });

  // ----------------------------------------------------------- collapsed rail
  function collapsed() { return root.getAttribute('data-sidebar') === 'collapsed'; }

  function setCollapsed(state) {
    if (state) { root.setAttribute('data-sidebar', 'collapsed'); } else { root.removeAttribute('data-sidebar'); }
    try { window.localStorage.setItem('nx.sidebar', state ? 'collapsed' : 'expanded'); } catch (e) { /* storage unavailable */ }
    if (state) { cookie('nx_sidebar', 'collapsed', YEAR); } else { cookie('nx_sidebar', '', 0); }
    document.querySelectorAll('[data-sidebar-collapse]').forEach(function (button) {
      button.setAttribute('aria-expanded', state ? 'false' : 'true');
    });
  }

  document.querySelectorAll('[data-sidebar-collapse]').forEach(function (button) {
    button.setAttribute('aria-expanded', collapsed() ? 'false' : 'true');
    button.addEventListener('click', function () {
      setCollapsed(!collapsed());
      button.focus();
    });
  });
  // The top bar button collapses the rail on wide screens; below 1024 px mobile.js opens the drawer.
  document.querySelectorAll('[data-sidebar-toggle]').forEach(function (button) {
    button.addEventListener('click', function () {
      if (desktop.matches) { setCollapsed(!collapsed()); }
    });
  });

  window.NebrixShell = { setTheme: setTheme, toggleTheme: toggleTheme, setCollapsed: setCollapsed };
})();

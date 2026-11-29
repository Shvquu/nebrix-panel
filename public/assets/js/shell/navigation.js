/*
 * Nebrix – app-like navigation in the customer and admin areas:
 *  - prefetch of safe pages when a link is hovered, focused or touched
 *    (speculation rules; Chromium-based browsers),
 *  - toasts for flash messages (window.NebrixToast.show(type, text) for other scripts).
 * Cross-document view transitions are pure CSS (shell.css).
 */
(function () {
  'use strict';

  var shell = document.querySelector('[data-shell]');

  // ------------------------------------------------------------------ prefetch
  // Only pages that are safe to load in the background: GET pages without side
  // effects and without calls to integrations (service pages ask the servers for
  // their live status, so they are not prefetched).
  var ALLOW = [
    /^\/(dashboard|services|invoices|tickets|orders|transactions|store|cart|help|status|notifications)$/,
    /^\/(invoices|tickets)\/\d+$/,
    /^\/tickets\/create$/,
    /^\/store\/[a-z0-9-]+$/,
    /^\/help\/[a-z0-9-]+(\/[a-z0-9-]+)?$/,
    /^\/account\/(profile|security|team|notifications|ssh-keys|api-tokens|communication|referrals|gift-cards|partner|payment-methods)$/,
    /^\/admin(\/[a-z-]+){0,3}$/,
    /^\/admin\/(customers|invoices|orders|tickets|products|addons|bundles|coupons|sales|games|cancellations|partners|roles|integrations|ip-pools)\/\d+(\/edit)?$/
  ];
  var DENY = /(^|\/)(logout|export|download|pdf|xml|csv|console|credentials|setup|connect|callback|return|preview|confirm|unsubscribe|verify|invitations|sso|search|suggest|feed\.xml|sitemap\.xml)(\/|$)|\.[a-z0-9]{2,4}$/i;
  var MAX_PREFETCHES = 25;
  var prefetched = {};
  var count = 0;
  var hoverTimer = 0;

  function prefetchAllowed() {
    if (!shell || shell.getAttribute('data-prefetch') !== 'on') { return false; }
    if (!window.HTMLScriptElement || typeof HTMLScriptElement.supports !== 'function' || !HTMLScriptElement.supports('speculationrules')) { return false; }
    var connection = navigator.connection;
    return !(connection && (connection.saveData || /(^|-)2g$/.test(connection.effectiveType || '')));
  }

  function eligible(link) {
    if (!link || !link.href || link.hasAttribute('download') || link.hasAttribute('data-no-prefetch') || link.closest('[data-no-prefetch]')) { return null; }
    var target = link.getAttribute('target');
    if (target && target !== '_self') { return null; }
    if (/(^|\s)(nofollow|external)(\s|$)/.test(link.getAttribute('rel') || '')) { return null; }
    var url;
    try { url = new URL(link.href, window.location.href); } catch (e) { return null; }
    if (url.origin !== window.location.origin || (url.protocol !== 'https:' && url.protocol !== 'http:')) { return null; }
    if (url.pathname === window.location.pathname && url.search === window.location.search) { return null; }
    if (DENY.test(url.pathname)) { return null; }
    var allowed = ALLOW.some(function (pattern) { return pattern.test(url.pathname); });
    return allowed ? url.pathname + url.search : null;
  }

  function prefetch(link) {
    var url = eligible(link);
    if (!url || prefetched[url] || count >= MAX_PREFETCHES) { return; }
    prefetched[url] = true;
    count++;
    var rules = document.createElement('script');
    rules.type = 'speculationrules';
    rules.textContent = JSON.stringify({ prefetch: [{ source: 'list', urls: [url] }] });
    document.head.appendChild(rules);
  }

  if (prefetchAllowed()) {
    document.addEventListener('mouseover', function (event) {
      var link = event.target instanceof Element ? event.target.closest('a[href]') : null;
      if (!link) { return; }
      window.clearTimeout(hoverTimer);
      hoverTimer = window.setTimeout(function () { prefetch(link); }, 80);
    });
    document.addEventListener('mouseout', function () { window.clearTimeout(hoverTimer); });
    document.addEventListener('focusin', function (event) {
      var link = event.target instanceof Element ? event.target.closest('a[href]') : null;
      if (link) { prefetch(link); }
    });
    document.addEventListener('touchstart', function (event) {
      var link = event.target instanceof Element ? event.target.closest('a[href]') : null;
      if (link) { prefetch(link); }
    }, { passive: true });
  }

  // A view transition that the browser skips (e.g. reload, other tab) rejects its
  // promises; nothing to handle, but keep the console clean.
  window.addEventListener('pagereveal', function (event) {
    var transition = event.viewTransition;
    if (transition) {
      transition.ready.catch(function () {});
      transition.finished.catch(function () {});
    }
  });

  // -------------------------------------------------------------------- toasts
  var DURATION = { success: 6000, info: 8000, warning: 12000 };
  var region = document.querySelector('[data-toasts]');
  var closeLabel = region ? region.getAttribute('data-close-label') : '';

  function ensureRegion() {
    if (!region) {
      region = document.createElement('div');
      region.className = 'nx-toasts';
      region.setAttribute('data-toasts', '');
      region.setAttribute('role', 'region');
      document.body.appendChild(region);
    }
    return region;
  }

  function dismiss(toast) {
    if (toast.getAttribute('data-leaving') === '1') { return; }
    toast.setAttribute('data-leaving', '1');
    toast.classList.add('is-leaving');
    var remove = function () { if (toast.parentNode) { toast.parentNode.removeChild(toast); } };
    toast.addEventListener('animationend', remove);
    window.setTimeout(remove, 400);
  }

  function manage(toast) {
    var type = toast.getAttribute('data-toast') || 'info';
    toast.classList.add('is-managed');
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'nx-toast-close';
    button.setAttribute('aria-label', closeLabel || 'Close');
    button.textContent = '✕';
    button.addEventListener('click', function () { dismiss(toast); });
    toast.appendChild(button);
    toast.addEventListener('keydown', function (event) {
      if (event.key === 'Escape') { dismiss(toast); }
    });

    // Errors stay until they are closed; the others hide after a while,
    // but not while the pointer or the keyboard focus is on them.
    var duration = DURATION[type];
    if (!duration) { return; }
    var remaining = duration;
    var started = 0;
    var timer = 0;
    var start = function () {
      started = Date.now();
      timer = window.setTimeout(function () { dismiss(toast); }, remaining);
    };
    var pause = function () {
      window.clearTimeout(timer);
      remaining = Math.max(1500, remaining - (Date.now() - started));
    };
    toast.addEventListener('mouseenter', pause);
    toast.addEventListener('mouseleave', start);
    toast.addEventListener('focusin', pause);
    toast.addEventListener('focusout', start);
    start();
  }

  // Screen-reader announcements: two visually hidden live regions that exist
  // before their content changes (polite for messages, assertive for errors).
  var live = {};
  ['polite', 'assertive'].forEach(function (mode) {
    var el = document.createElement('div');
    el.className = 'sr-only';
    el.setAttribute('aria-live', mode);
    el.setAttribute('aria-atomic', 'true');
    document.body.appendChild(el);
    live[mode] = el;
  });

  function announce(type, text) {
    var el = live[type === 'error' ? 'assertive' : 'polite'];
    window.setTimeout(function () {
      el.textContent = '';
      window.setTimeout(function () { el.textContent = text; }, 50);
    }, 100);
  }

  function show(type, text) {
    type = ['success', 'error', 'warning', 'info'].indexOf(type) >= 0 ? type : 'info';
    var toast = document.createElement('div');
    toast.className = 'nx-toast nx-toast-' + type;
    toast.setAttribute('data-toast', type);
    var icon = document.createElement('span');
    icon.className = 'nx-toast-icon nx-toast-glyph';
    icon.setAttribute('aria-hidden', 'true');
    icon.textContent = type === 'success' ? '\u2713' : (type === 'error' ? '!' : 'i');
    var p = document.createElement('p');
    p.className = 'nx-toast-text';
    p.textContent = String(text);
    toast.appendChild(icon);
    toast.appendChild(p);
    ensureRegion().appendChild(toast);
    manage(toast);
    announce(type, String(text));
    return toast;
  }

  window.NebrixToast = { show: show };

  // Server-rendered flash messages: the roles are only for pages without
  // JavaScript; with it, the messages are announced once through the live
  // regions above (live regions do not announce content present at load).
  if (region) {
    Array.prototype.slice.call(region.querySelectorAll('[data-toast]')).forEach(function (toast) {
      var text = toast.querySelector('.nx-toast-text');
      toast.removeAttribute('role');
      manage(toast);
      if (text) { announce(toast.getAttribute('data-toast') || 'info', text.textContent); }
    });
  }
})();

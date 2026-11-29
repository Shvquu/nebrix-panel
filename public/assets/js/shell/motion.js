/*
 * Nebrix – micro-animations of the panels. KPI values count up when they
 * come into view: <div data-count-to="1234">1.234</div> or, with decimals,
 * <div data-count-to="53.5" data-count-decimals="2">53,50 €</div>. The server
 * renders the final value; the script animates only the number inside it
 * (prefix/suffix stay), keeps the width and leaves the final text for screen
 * readers. Nothing moves with prefers-reduced-motion.
 */
(function () {
  'use strict';

  var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
  var DURATION = 750;
  var lang = document.documentElement.getAttribute('lang') || 'en';

  function formatters(decimals) {
    var options = { minimumFractionDigits: decimals, maximumFractionDigits: decimals };
    var list = [];
    try {
      list.push(new Intl.NumberFormat(lang, options));
      list.push(new Intl.NumberFormat(lang, Object.assign({ useGrouping: false }, options)));
    } catch (e) { /* unknown locale: no animation */ }
    return list;
  }

  function prepare(el) {
    var target = parseFloat(el.getAttribute('data-count-to'));
    var decimals = Math.max(0, Math.min(4, parseInt(el.getAttribute('data-count-decimals') || '0', 10) || 0));
    // Only plain text values are animated (child elements such as links or icons stay untouched).
    if (!isFinite(target) || target === 0 || el.children.length) { return null; }
    var text = el.textContent;
    var formatter = null;
    var formatted = '';
    formatters(decimals).some(function (f) {
      var candidate = f.format(target);
      if (text.indexOf(candidate) >= 0) { formatter = f; formatted = candidate; return true; }
      return false;
    });
    if (!formatter) { return null; }
    var at = text.indexOf(formatted);
    return { target: target, formatter: formatter, before: text.slice(0, at), after: text.slice(at + formatted.length) };
  }

  function run(el) {
    var plan = prepare(el);
    if (!plan) { return; }
    var finalText = el.textContent;
    el.style.minWidth = el.getBoundingClientRect().width + 'px';
    // Screen readers get the final value only.
    var visible = document.createElement('span');
    visible.setAttribute('aria-hidden', 'true');
    var hidden = document.createElement('span');
    hidden.className = 'sr-only';
    hidden.textContent = finalText.trim();
    el.textContent = '';
    el.appendChild(visible);
    el.appendChild(hidden);
    el.classList.add('nx-counting');
    var start = null;
    function frame(now) {
      if (start === null) { start = now; }
      var progress = Math.min(1, (now - start) / DURATION);
      var eased = 1 - Math.pow(1 - progress, 3);
      visible.textContent = plan.before + plan.formatter.format(plan.target * eased) + plan.after;
      if (progress < 1) {
        window.requestAnimationFrame(frame);
      } else {
        el.textContent = finalText;
        el.classList.remove('nx-counting');
        el.style.minWidth = '';
      }
    }
    window.requestAnimationFrame(frame);
  }

  var elements = Array.prototype.slice.call(document.querySelectorAll('[data-count-to]'));
  if (!elements.length || reduced.matches || !window.requestAnimationFrame) { return; }

  if ('IntersectionObserver' in window) {
    var observer = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          observer.unobserve(entry.target);
          run(entry.target);
        }
      });
    }, { threshold: 0.4 });
    elements.forEach(function (el) { observer.observe(el); });
  } else {
    elements.forEach(run);
  }
})();

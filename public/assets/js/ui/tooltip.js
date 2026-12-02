/*
 * Nebrix – tooltips for [data-tooltip="text"] elements (collapsed menu rail, icon
 * buttons). One <div role="tooltip"> is positioned next to the element on hover and
 * keyboard focus (fixed, so scroll containers do not clip it; the position is set
 * through the CSSOM, which the CSP allows) and linked with aria-describedby.
 * Elements whose [data-tooltip-label] text is visible get no tooltip.
 */
(function () {
  'use strict';

  var tip = null;
  var current = null;

  function element() {
    if (!tip) {
      tip = document.createElement('div');
      tip.id = 'ui-tooltip';
      tip.className = 'ui-tooltip';
      tip.setAttribute('role', 'tooltip');
      tip.hidden = true;
      document.body.appendChild(tip);
    }
    return tip;
  }

  function show(target) {
    var text = target.getAttribute('data-tooltip');
    if (!text) { return; }
    var label = target.querySelector('[data-tooltip-label]');
    if (label && window.getComputedStyle(label).display !== 'none') { hide(); return; }
    var box = element();
    box.textContent = text;
    box.hidden = false;
    var rect = target.getBoundingClientRect();
    var size = box.getBoundingClientRect();
    var top;
    var left;
    if (target.getAttribute('data-tooltip-side') === 'bottom') {
      top = rect.bottom + 8;
      left = rect.left + rect.width / 2 - size.width / 2;
    } else {
      top = rect.top + rect.height / 2 - size.height / 2;
      left = rect.right + 10;
    }
    left = Math.max(8, Math.min(left, window.innerWidth - size.width - 8));
    top = Math.max(8, Math.min(top, window.innerHeight - size.height - 8));
    box.style.setProperty('top', top + 'px');
    box.style.setProperty('left', left + 'px');
    target.setAttribute('aria-describedby', 'ui-tooltip');
    current = target;
  }

  function hide() {
    if (tip) { tip.hidden = true; }
    if (current) { current.removeAttribute('aria-describedby'); current = null; }
  }

  document.addEventListener('mouseover', function (event) {
    var target = event.target.closest('[data-tooltip]');
    if (target && target !== current) { show(target); }
    else if (!target && current) { hide(); }
  });
  document.addEventListener('mouseout', function (event) {
    if (current && !current.contains(event.relatedTarget)) { hide(); }
  });
  document.addEventListener('focusin', function (event) {
    var target = event.target.closest('[data-tooltip]');
    if (target) { show(target); } else { hide(); }
  });
  document.addEventListener('focusout', hide);
  document.addEventListener('keydown', function (event) { if (event.key === 'Escape') { hide(); } });
  window.addEventListener('scroll', hide, true);
  window.addEventListener('resize', hide);
})();

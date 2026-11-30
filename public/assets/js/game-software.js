/*
 * Nebrix – server software select of game server cards and configurators
 * (website). Shows the description of the chosen software and, in a
 * configurator, keeps the memory slider at or above the minimum of the
 * chosen software. Only a preview: the order checks everything again on
 * the server. No inline scripts (strict CSP).
 */
(function () {
  'use strict';

  document.querySelectorAll('[data-software-select]').forEach(function (select) {
    var scope = select.closest('[data-software-scope]');
    var description = scope ? scope.querySelector('[data-software-description]') : null;
    var memorySelector = select.getAttribute('data-software-memory');
    var memory = memorySelector ? document.querySelector(memorySelector) : null;

    var floor = function () {
      var option = select.options[select.selectedIndex];
      return option ? parseInt(option.getAttribute('data-min-memory'), 10) || 0 : 0;
    };
    // Raises the memory to the minimum of the software (whole steps above the slider's own minimum).
    var clamp = function () {
      if (!memory) { return; }
      var min = parseInt(memory.min, 10) || 0;
      var step = parseInt(memory.step, 10) || 1;
      var lowest = Math.max(min, floor());
      lowest = min + Math.ceil((lowest - min) / step) * step;
      if ((parseInt(memory.value, 10) || min) < lowest && lowest <= (parseInt(memory.max, 10) || lowest)) {
        memory.value = String(lowest);
        memory.dispatchEvent(new Event('input', { bubbles: true }));
      }
    };
    var update = function () {
      var option = select.options[select.selectedIndex];
      if (description) { description.textContent = option ? option.getAttribute('data-description') || '' : ''; }
      clamp();
    };

    select.addEventListener('change', update);
    if (memory) {
      memory.addEventListener('input', function () {
        if ((parseInt(memory.value, 10) || 0) < floor()) { clamp(); }
      });
    }
    update();
  });
})();

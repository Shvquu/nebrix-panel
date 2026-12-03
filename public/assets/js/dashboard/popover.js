/*
 * Small popovers built on <details data-popover>: Escape closes the open
 * popover and returns the focus to its summary, a click outside closes it,
 * and opening one closes the others. Without JavaScript the <details>
 * element still opens and closes on its own.
 */
(function () {
  'use strict';

  var popovers = Array.prototype.slice.call(document.querySelectorAll('details[data-popover]'));
  if (popovers.length === 0) { return; }

  function close(popover, refocus) {
    if (!popover.open) { return; }
    popover.open = false;
    var summary = popover.querySelector('summary');
    if (refocus && summary) { summary.focus(); }
  }

  popovers.forEach(function (popover) {
    popover.addEventListener('toggle', function () {
      if (!popover.open) { return; }
      popovers.forEach(function (other) { if (other !== popover) { close(other, false); } });
    });
    popover.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && popover.open) {
        event.preventDefault();
        event.stopPropagation();
        close(popover, true);
      }
    });
  });
  document.addEventListener('click', function (event) {
    popovers.forEach(function (popover) {
      if (popover.open && !(event.target instanceof Node && popover.contains(event.target))) { close(popover, false); }
    });
  });
})();

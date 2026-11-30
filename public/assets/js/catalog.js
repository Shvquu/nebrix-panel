/*
 * Nebrix – bulk selection in Admin → Products: a "select all shown" box in
 * the table header (also partly checked), Shift+click to tick a range, the
 * number of selected products and the delete button enabled only with a
 * selection within the limit. Only a convenience: without JavaScript the
 * boxes and the button work as plain form fields, and the confirmation
 * page checks everything again. No inline scripts (strict CSP).
 */
(function () {
  'use strict';

  var form = document.querySelector('[data-bulk]');
  if (!form) { return; }
  var all = document.querySelector('[data-bulk-all]');
  var items = Array.prototype.slice.call(document.querySelectorAll('[data-bulk-item]'));
  var count = form.querySelector('[data-bulk-count]');
  var submit = form.querySelector('[data-bulk-submit]');
  var limit = parseInt(form.getAttribute('data-bulk-limit'), 10) || 200;
  var last = null;

  // "singular|plural" with :n, as the server-side plural forms.
  var label = function (n) {
    if (n === 0) { return form.getAttribute('data-label-none') || ''; }
    var forms = (form.getAttribute('data-label-count') || ':n').split('|');
    var text = (n === 1 ? forms[0] : forms[forms.length - 1]).replace(':n', String(n));
    return n > limit ? text + ' – ' + (form.getAttribute('data-label-limit') || '') : text;
  };

  var update = function () {
    var checked = items.filter(function (box) { return box.checked; }).length;
    if (all) {
      all.checked = checked > 0 && checked === items.length;
      all.indeterminate = checked > 0 && checked < items.length;
    }
    if (count) { count.textContent = label(checked); }
    if (submit) { submit.disabled = checked === 0 || checked > limit; }
  };

  if (all) {
    all.hidden = false;
    all.addEventListener('change', function () {
      items.forEach(function (box) { box.checked = all.checked; });
      update();
    });
  }

  items.forEach(function (box) {
    box.addEventListener('click', function (event) {
      // Shift+click ticks (or clears) every box between the last one clicked and this one.
      if (event.shiftKey && last !== null && last !== box) {
        var from = items.indexOf(last);
        var to = items.indexOf(box);
        var start = Math.min(from, to);
        var end = Math.max(from, to);
        for (var i = start; i <= end; i++) { items[i].checked = box.checked; }
      }
      last = box;
      update();
    });
    box.addEventListener('change', update);
  });

  update();
})();

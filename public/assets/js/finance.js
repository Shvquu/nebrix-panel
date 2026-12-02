/*
 * Finance pages (wallet, invoices): small progressive enhancements. Every
 * form works without this file; the server validates each request again.
 *  - [data-switch-form]: a switch submits its form on change, the "Save"
 *    button ([data-switch-save]) is hidden while JavaScript runs.
 *  - [data-bulk-form]: the bulk payment bar is compact (.is-idle) until an
 *    invoice is selected; the selection itself is handled by dashboard/bulk.js.
 */
(function () {
  'use strict';

  document.querySelectorAll('[data-switch-form]').forEach(function (form) {
    var save = form.querySelector('[data-switch-save]');
    if (save) { save.classList.add('hidden'); }
    var pending = false;
    form.querySelectorAll('[data-switch-submit]').forEach(function (input) {
      input.addEventListener('change', function () {
        if (pending) { return; } // one submission per change
        pending = true;
        if (typeof form.requestSubmit === 'function') { form.requestSubmit(); } else { form.submit(); }
      });
    });
  });

  document.querySelectorAll('[data-bulk-form]').forEach(function (form) {
    var id = form.getAttribute('id');
    if (!id) { return; }
    var update = function () {
      var any = Array.prototype.some.call(document.querySelectorAll('[data-bulk-item][form="' + id + '"]'), function (item) { return item.checked && !item.disabled; });
      form.classList.toggle('is-idle', !any);
    };
    document.addEventListener('change', function (event) {
      var target = event.target;
      if (target instanceof HTMLInputElement && (target.getAttribute('form') === id || form.contains(target))) { update(); }
    });
    update();
  });
})();

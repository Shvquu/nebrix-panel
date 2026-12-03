/*
 * Bulk selection of the service list and the invoice overview: counts the
 * selected items, keeps the card and table checkboxes of an item in sync,
 * "select all", confirmations and (invoices) the selected total. The server
 * checks every item again; this file only improves the form.
 */
(function () {
  'use strict';

  var results = document.querySelector('[data-bulk-results]');
  if (results) { results.focus(); }

  document.querySelectorAll('[data-bulk-form]').forEach(function (form) {
    var id = form.getAttribute('id');
    var items = function () {
      return Array.prototype.slice.call(document.querySelectorAll('[data-bulk-item][form="' + id + '"]'));
    };
    var count = form.querySelector('[data-bulk-count]');
    var all = form.querySelector('[data-bulk-all]');
    var allWrap = form.querySelector('[data-bulk-all-wrap]');
    var total = form.querySelector('[data-bulk-total]');
    var warning = form.querySelector('[data-bulk-warning]');
    var balance = parseInt(form.getAttribute('data-balance') || '0', 10);
    var currency = form.getAttribute('data-currency') || 'EUR';
    var money = function (minor) {
      try {
        return new Intl.NumberFormat(document.documentElement.lang || undefined, { style: 'currency', currency: currency }).format(minor / 100);
      } catch (e) {
        return (minor / 100).toFixed(2) + ' ' + currency;
      }
    };

    function selected() {
      var values = {};
      items().forEach(function (item) {
        if (!item.disabled && item.checked) { values[item.value] = parseInt(item.getAttribute('data-amount') || '0', 10); }
      });
      return values;
    }

    function update() {
      var chosen = selected();
      var keys = Object.keys(chosen);
      if (count) {
        count.textContent = keys.length === 0 ? count.getAttribute('data-none') : (count.getAttribute('data-some') || '').replace(':count', String(keys.length));
      }
      form.querySelectorAll('[data-bulk-action]').forEach(function (button) { button.disabled = keys.length === 0; });
      if (form.hasAttribute('data-bulk-collapse')) { form.classList.toggle('is-collapsed', keys.length === 0); }
      var enabled = items().filter(function (item) { return !item.disabled; });
      if (all) {
        all.checked = enabled.length > 0 && enabled.every(function (item) { return item.checked; });
        all.indeterminate = keys.length > 0 && !all.checked;
      }
      if (total) {
        var sum = keys.reduce(function (carry, key) { return carry + chosen[key]; }, 0);
        total.textContent = money(sum);
        if (warning) { warning.classList.toggle('hidden', sum <= balance); }
      }
    }

    document.addEventListener('change', function (event) {
      var item = event.target;
      if (!(item instanceof HTMLInputElement) || !item.hasAttribute('data-bulk-item') || item.getAttribute('form') !== id) { return; }
      // The same service in the other view (cards/table).
      items().forEach(function (other) { if (other !== item && other.value === item.value) { other.checked = item.checked; } });
      update();
    });
    if (all) {
      if (allWrap) { allWrap.hidden = false; }
      all.addEventListener('change', function () {
        items().forEach(function (item) { if (!item.disabled) { item.checked = all.checked; } });
        items().forEach(function (item) {
          if (item.disabled) { item.checked = items().some(function (o) { return !o.disabled && o.value === item.value && o.checked; }); }
        });
        update();
      });
    }
    form.addEventListener('submit', function (event) {
      var submitter = event.submitter;
      var question = submitter ? submitter.getAttribute('data-confirm-action') : null;
      if (question && !window.confirm(question)) {
        event.preventDefault();
        event.stopPropagation(); // no double-submit lock (app.js) for a cancelled submission
      }
    });
    document.addEventListener('nx:services-view', update);
    update();
  });
})();

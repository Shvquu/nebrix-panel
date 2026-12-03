/*
 * Service labels: the dialog to edit nickname, color and tags of a service
 * (one <dialog> per page, filled from the data attributes of the card's
 * button) and the instant text filter of the service list. The server
 * validates and authorizes every change; this file only improves the UI.
 */
(function () {
  'use strict';

  // ------------------------------------------------------------------ dialog
  var dialog = document.querySelector('[data-label-dialog]');
  if (dialog && typeof dialog.showModal === 'function') {
    var form = dialog.querySelector('[data-label-form]');
    var opener = null;

    var open = function (button) {
      opener = button;
      form.setAttribute('action', button.getAttribute('data-action'));
      dialog.querySelector('[data-label-service]').textContent = button.getAttribute('data-service') || '';
      form.elements.nickname.value = button.getAttribute('data-nickname') || '';
      form.elements.tags.value = button.getAttribute('data-tags') || '';
      var color = button.getAttribute('data-color') || '';
      Array.prototype.forEach.call(form.querySelectorAll('input[name="color"]'), function (radio) {
        radio.checked = radio.value === color;
      });
      dialog.showModal();
      form.elements.nickname.focus();
    };

    document.querySelectorAll('[data-label-edit]').forEach(function (button) {
      button.hidden = false;
      button.addEventListener('click', function () { open(button); });
    });
    dialog.querySelectorAll('[data-dialog-close]').forEach(function (button) {
      button.addEventListener('click', function () { dialog.close(); });
    });
    // Escape closes the dialog natively ("cancel"); focus returns to the button that opened it.
    dialog.addEventListener('close', function () {
      if (!opener) { return; }
      // Opened from a row menu: the entry is hidden again by now, so the menu button takes the focus.
      var menu = opener.closest('[data-menu]');
      var target = menu && opener.closest('[hidden]') ? menu.querySelector('[data-menu-toggle]') : opener;
      (target || opener).focus();
    });
    // A click on the backdrop closes the dialog as well.
    dialog.addEventListener('click', function (event) {
      if (event.target === dialog) { dialog.close(); }
    });
  }

  // ------------------------------------------------------ instant text filter
  var search = document.querySelector('[data-service-search]');
  if (!search) { return; }
  var status = document.querySelector('[data-filter-status]');
  var noMatch = document.querySelector('[data-no-match]');
  var timer = null;

  var apply = function () {
    var needle = search.value.trim().toLowerCase();
    var shown = 0;
    document.querySelectorAll('[data-service-card][data-search], [data-service-row][data-search]').forEach(function (element) {
      var match = needle === '' || (element.getAttribute('data-search') || '').indexOf(needle) !== -1;
      element.classList.toggle('hidden', !match);
      if (match && element.hasAttribute('data-service-card')) { shown++; }
    });
    if (noMatch) { noMatch.classList.toggle('hidden', shown > 0 || needle === ''); }
    window.clearTimeout(timer);
    timer = window.setTimeout(function () {
      if (status) { status.textContent = (status.getAttribute('data-message') || '').replace(':count', String(shown)); }
    }, 400);
  };
  search.addEventListener('input', apply);
})();

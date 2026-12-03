/*
 * Nebrix – confirmation dialog (partials/ui/confirm.twig). Forms with data-confirm="…"
 * are intercepted before app.js sees them (capture phase) and confirmed in the shared
 * <dialog>; on "Confirm" the form is submitted again with the attribute removed for that
 * one submission, so app.js never asks a second time. Optional data-confirm-title,
 * data-confirm-ok and data-confirm-tone="danger" (role="alertdialog", red button).
 * Other scripts: window.NebrixConfirm.ask(text, {title, ok, tone}) → Promise<boolean>.
 * Escape, the backdrop, × and "Cancel" resolve false; the focus returns to the opener.
 * Browsers without <dialog>.showModal keep the window.confirm() branch of app.js.
 */
(function () {
  'use strict';

  var dialog = document.querySelector('[data-confirm-dialog]');
  if (!dialog || typeof dialog.showModal !== 'function') { return; }
  var text = dialog.querySelector('[data-confirm-text]');
  var title = dialog.querySelector('[data-confirm-title]');
  var ok = dialog.querySelector('[data-confirm-ok]');
  var resolver = null;
  var opener = null;

  function ask(message, options) {
    options = options || {};
    return new Promise(function (resolve) {
      if (resolver) { resolver(false); }
      resolver = resolve;
      opener = document.activeElement;
      var danger = options.tone === 'danger';
      text.textContent = String(message);
      title.textContent = options.title || title.getAttribute('data-default');
      ok.textContent = options.ok || ok.getAttribute('data-default');
      ok.className = 'ui-btn ' + (danger ? 'ui-btn--danger' : 'ui-btn--primary');
      dialog.setAttribute('role', danger ? 'alertdialog' : 'dialog');
      dialog.showModal();
      var cancel = dialog.querySelector('[data-confirm-focus]');
      if (cancel) { cancel.focus(); }
    });
  }

  function settle(result) {
    var resolve = resolver;
    resolver = null;
    if (dialog.open) { dialog.close(); }
    if (opener && typeof opener.focus === 'function' && document.contains(opener)) { opener.focus(); }
    opener = null;
    if (resolve) { resolve(result); }
  }

  ok.addEventListener('click', function () { settle(true); });
  dialog.querySelectorAll('[data-confirm-cancel]').forEach(function (button) {
    button.addEventListener('click', function () { settle(false); });
  });
  dialog.addEventListener('cancel', function (event) { event.preventDefault(); settle(false); }); // Escape
  dialog.addEventListener('click', function (event) { if (event.target === dialog) { settle(false); } }); // backdrop
  dialog.addEventListener('close', function () { if (resolver) { settle(false); } });

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement)) { return; }
    var message = form.getAttribute('data-confirm');
    if (!message || form.dataset.submitted === '1') { return; }
    event.preventDefault();
    event.stopImmediatePropagation();
    var submitter = event.submitter && form.contains(event.submitter) ? event.submitter : null;
    ask(message, { title: form.getAttribute('data-confirm-title'), ok: form.getAttribute('data-confirm-ok'), tone: form.getAttribute('data-confirm-tone') }).then(function (confirmed) {
      if (!confirmed) { return; }
      form.removeAttribute('data-confirm');
      if (typeof form.requestSubmit === 'function') {
        if (submitter) { form.requestSubmit(submitter); } else { form.requestSubmit(); }
      } else {
        form.submit();
      }
      form.setAttribute('data-confirm', message);
    });
  }, true);

  window.NebrixConfirm = { ask: ask };
})();

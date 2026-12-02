/*
 * Nebrix – confirmation dialog (partials/ui/confirm.twig). Every
 * <form data-confirm="Question"> opens the shared <dialog data-confirm-dialog>
 * instead of window.confirm(); once confirmed, the form is submitted again with
 * form.requestSubmit() (guard data-confirmed="1", so app.js only applies its
 * double-submission lock). Optional attributes on the form: data-confirm-title,
 * data-confirm-ok (button label, default: the submit button's text) and
 * data-confirm-tone="danger" (also taken from a .btn-danger submit button).
 * Other modules call window.NebrixConfirm.ask(text, {title, ok, tone}) and get a
 * Promise<boolean>. Escape, the Cancel button and a click on the backdrop answer
 * "no"; the focus returns to the element that opened the dialog. The dialog is
 * modal (showModal: native focus trap, inert page); the danger tone announces it
 * as an alertdialog. Without JavaScript the forms submit directly; without
 * <dialog>.showModal() app.js keeps using window.confirm().
 */
(function () {
  'use strict';

  var dialog = document.querySelector('[data-confirm-dialog]');
  if (!dialog || typeof dialog.showModal !== 'function') { return; }
  var title = dialog.querySelector('[data-confirm-title]');
  var text = dialog.querySelector('[data-confirm-text]');
  var ok = dialog.querySelector('[data-confirm-ok]');
  var cancel = dialog.querySelector('[data-confirm-cancel]');
  if (!title || !text || !ok || !cancel) { return; }
  var defaults = { title: title.textContent, ok: ok.textContent };
  var pending = null;

  function settle(answer) {
    if (!pending) { return; }
    var current = pending;
    pending = null;
    if (dialog.open) { dialog.close(); }
    current.resolve(answer);
    var opener = current.opener;
    if (opener && typeof opener.focus === 'function' && document.contains(opener)) {
      opener.focus({ preventScroll: true });
    }
  }

  /**
   * Shows the question and resolves with true (confirmed) or false (cancelled, Escape, backdrop).
   * options: {title, ok, tone: 'danger', opener: element that gets the focus back}
   */
  function ask(question, options) {
    options = options || {};
    if (pending) { settle(false); }
    var danger = options.tone === 'danger';
    title.textContent = options.title || defaults.title;
    text.textContent = question;
    ok.textContent = options.ok || defaults.ok;
    ok.classList.toggle('btn-danger', danger);
    ok.classList.toggle('btn-primary', !danger);
    dialog.setAttribute('role', danger ? 'alertdialog' : 'dialog');
    dialog.setAttribute('data-tone', danger ? 'danger' : 'default');

    return new Promise(function (resolve) {
      pending = { resolve: resolve, opener: options.opener || document.activeElement };
      dialog.showModal();
      cancel.focus();
    });
  }

  ok.addEventListener('click', function () { settle(true); });
  cancel.addEventListener('click', function () { settle(false); });
  // Escape fires "cancel"; the dialog closes itself, the answer is "no".
  dialog.addEventListener('cancel', function (event) { event.preventDefault(); settle(false); });
  dialog.addEventListener('close', function () { settle(false); });
  dialog.addEventListener('click', function (event) {
    if (event.target === dialog) { settle(false); }
  });

  // Forms with a question: intercepted in the capture phase (before app.js), asked, then submitted again.
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement)) { return; }
    var question = form.getAttribute('data-confirm');
    if (!question) { return; }
    if (form.getAttribute('data-confirmed') === '1') {
      form.removeAttribute('data-confirmed');
      return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    var submitter = event.submitter || form.querySelector('button:not([type]), button[type="submit"], input[type="submit"]');
    var tone = form.getAttribute('data-confirm-tone') || (submitter && submitter.classList.contains('btn-danger') ? 'danger' : 'default');
    var label = form.getAttribute('data-confirm-ok') || (submitter && submitter.textContent ? submitter.textContent.trim() : '');
    ask(question, { title: form.getAttribute('data-confirm-title') || '', ok: label, tone: tone, opener: submitter || form }).then(function (confirmed) {
      if (!confirmed) { return; }
      form.setAttribute('data-confirmed', '1');
      if (typeof form.requestSubmit === 'function') {
        if (submitter && form.contains(submitter) && submitter.form === form) { form.requestSubmit(submitter); } else { form.requestSubmit(); }
      } else {
        form.submit();
      }
    });
  }, true);

  window.NebrixConfirm = { ask: ask };
})();

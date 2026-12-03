/*
 * Nebrix – confirmation dialog (partials/ui/confirm.twig). The canonical
 * confirmation for the whole panel: every element with data-confirm="Question"
 * opens the shared <dialog data-confirm-dialog> instead of window.confirm().
 *
 * Contract (markup only, no JavaScript needed by the caller):
 *   <form data-confirm="…">              asked on submit, whatever submits it
 *                                        (Enter, any submit button, formaction).
 *   <button type="submit" data-confirm>  inside a form: asked on submit with the
 *                                        button's question (wins over the form's).
 *   <a href data-confirm>, <button type="button" data-confirm>
 *                                        asked on click; the click is replayed
 *                                        once confirmed, so other handlers run.
 *   data-confirm-title="…"               dialog heading (default "Please confirm").
 *   data-confirm-label="…"               confirm button text (default: the
 *                                        submitter's/element's own text).
 *   data-confirm-tone="danger"           red confirm button, role="alertdialog"
 *                                        (also implied by a .btn-danger submitter).
 * The attributes are read from the element first and then from its form. Elements
 * added to the page later are covered (document-level listeners, capture phase).
 * Without JavaScript the forms submit and the links navigate directly; without
 * <dialog>.showModal() app.js keeps using window.confirm(). After a confirmation the
 * form is submitted again with form.requestSubmit() (guard data-confirmed="1"), so
 * app.js only applies its double-submission lock. Escape, the Cancel button and a
 * click on the backdrop answer "no"; the focus returns to the opening element.
 * Scripts that need a question of their own call
 * window.NebrixConfirm.ask(text, {title, label, tone, opener}) → Promise<boolean>.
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
  var defaults = { title: title.textContent, label: ok.textContent };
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
   * options: {title, label, tone: 'danger', opener: element that gets the focus back}
   */
  function ask(question, options) {
    options = options || {};
    if (pending) { settle(false); }
    var danger = options.tone === 'danger';
    title.textContent = options.title || defaults.title;
    text.textContent = question;
    ok.textContent = options.label || defaults.label;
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
  // A close event of an earlier question may arrive after the next one opened: ignore it then.
  dialog.addEventListener('close', function () { if (!dialog.open) { settle(false); } });
  dialog.addEventListener('click', function (event) {
    if (event.target === dialog) { settle(false); }
  });

  function attr(name, element, form) {
    var value = element ? element.getAttribute(name) : null;
    if (!value && form) { value = form.getAttribute(name); }
    return value || '';
  }

  function options(element, form, fallbackLabel) {
    var tone = attr('data-confirm-tone', element, form);
    if (!tone && element && element.classList && element.classList.contains('btn-danger')) { tone = 'danger'; }
    var label = attr('data-confirm-label', element, form) || (fallbackLabel ? fallbackLabel.trim() : '');
    return { title: attr('data-confirm-title', element, form), label: label, tone: tone, opener: element || form };
  }

  function isSubmitter(element) {
    if (!element || !element.form) { return false; }
    var tag = element.tagName;
    if (tag === 'BUTTON') { return (element.getAttribute('type') || 'submit').toLowerCase() === 'submit'; }
    return tag === 'INPUT' && ['submit', 'image'].indexOf((element.getAttribute('type') || '').toLowerCase()) !== -1;
  }

  function consumeGuard(element) {
    if (element.getAttribute('data-confirmed') === '1') {
      element.removeAttribute('data-confirmed');
      return true;
    }
    return false;
  }

  // Forms: intercepted in the capture phase (before app.js), asked, then submitted again.
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement)) { return; }
    var submitter = event.submitter || null;
    if (submitter && submitter.form !== form) { submitter = null; }
    var source = submitter && submitter.hasAttribute('data-confirm') ? submitter : form;
    var question = source.getAttribute('data-confirm');
    if (!question) { return; }
    if (consumeGuard(form)) { return; }
    event.preventDefault();
    event.stopImmediatePropagation();
    var button = submitter || form.querySelector('button:not([type]), button[type="submit"], input[type="submit"]');
    var labelSource = button ? (button.tagName === 'INPUT' ? button.value : button.textContent) : '';
    ask(question, options(button, form, labelSource)).then(function (confirmed) {
      if (!confirmed) { return; }
      form.setAttribute('data-confirmed', '1');
      if (typeof form.requestSubmit === 'function') {
        if (button && button.form === form && !button.disabled) { form.requestSubmit(button); } else { form.requestSubmit(); }
      } else {
        // No requestSubmit: carry the pressed button's name/value and target by hand.
        if (button && button.name) {
          var carried = document.createElement('input');
          carried.type = 'hidden';
          carried.name = button.name;
          carried.value = button.value;
          form.appendChild(carried);
        }
        if (button && button.hasAttribute('formaction')) { form.action = button.getAttribute('formaction'); }
        form.submit();
      }
    });
  }, true);

  // Links and plain buttons: asked on click, the click is replayed once confirmed.
  document.addEventListener('click', function (event) {
    var element = event.target instanceof Element ? event.target.closest('[data-confirm]') : null;
    if (!element || element.tagName === 'FORM' || isSubmitter(element)) { return; }
    var question = element.getAttribute('data-confirm');
    if (!question) { return; }
    if (consumeGuard(element)) { return; }
    event.preventDefault();
    event.stopImmediatePropagation();
    ask(question, options(element, element.form || null, element.textContent)).then(function (confirmed) {
      if (!confirmed) { return; }
      element.setAttribute('data-confirmed', '1');
      element.click();
    });
  }, true);

  window.NebrixConfirm = { ask: ask };
})();

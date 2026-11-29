/*
 * Nebrix – AI texts for staff (strict CSP: no inline code, behaviour through
 * data attributes; texts are inserted with textContent / value).
 *  - [data-ai-open="dialog-id"] opens a "Create with AI" dialog, [data-ai-close] closes it.
 *  - [data-ai-generator]: posts its form (with the CSRF token) to the JSON
 *    endpoint, shows the draft in editable fields with copy buttons and, in
 *    content forms, inserts it into the form fields (ids "f-<name>") on
 *    request. Nothing is saved – the staff member saves the form.
 *  - Previews are HTML produced by the panel's escaping Markdown renderer
 *    (server side, POST /admin/ai/preview); no other HTML is inserted.
 */
(function () {
  'use strict';

  var parse = function (element, name, fallback) {
    try {
      var value = JSON.parse(element.getAttribute(name) || '');
      return value === null || typeof value !== 'object' ? fallback : value;
    } catch (error) {
      return fallback;
    }
  };

  var formField = function (name) {
    return typeof name === 'string' && name !== '' ? document.getElementById('f-' + name) : null;
  };

  var fieldText = function (element) {
    if (element.tagName === 'SELECT') {
      var option = element.options[element.selectedIndex];
      return option && option.value !== '' ? option.textContent.trim() : '';
    }
    return String(element.value || '').trim();
  };

  var make = function (tag, className, text) {
    var element = document.createElement(tag);
    if (className) { element.className = className; }
    if (typeof text === 'string') { element.textContent = text; }
    return element;
  };

  var closeDialog = function (dialog) {
    if (!dialog) { return; }
    if (typeof dialog.close === 'function') { dialog.close(); } else { dialog.removeAttribute('open'); }
  };

  document.querySelectorAll('[data-ai-open]').forEach(function (button) {
    button.addEventListener('click', function () {
      var dialog = document.getElementById(button.getAttribute('data-ai-open'));
      if (!dialog) { return; }
      if (typeof dialog.showModal === 'function') { dialog.showModal(); } else { dialog.setAttribute('open', ''); }
    });
  });
  document.querySelectorAll('[data-ai-close]').forEach(function (button) {
    button.addEventListener('click', function () { closeDialog(button.closest('dialog')); });
  });

  document.querySelectorAll('[data-ai-generator]').forEach(function (root) {
    var form = root.querySelector('[data-ai-form]');
    var submit = root.querySelector('[data-ai-submit]');
    var status = root.querySelector('[data-ai-status]');
    var result = root.querySelector('[data-ai-result]');
    var list = root.querySelector('[data-ai-fields]');
    var notices = root.querySelector('[data-ai-notices]');
    var insertAll = root.querySelector('[data-ai-insert-all]');
    var hint = root.querySelector('[data-ai-hint]');
    if (!form || !submit || !status || !result || !list) { return; }
    var targets = parse(root, 'data-targets', {});
    var labels = parse(root, 'data-labels', {});
    var token = form.querySelector('input[name="_token"]');
    var busy = false;
    var drafts = [];
    var template = '';

    var setStatus = function (text, isError) {
      status.textContent = text || '';
      status.classList.toggle('is-error', !!isError);
    };

    var post = function (url, body) {
      return fetch(url, { method: 'POST', body: body, credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (response) {
          return response.json().then(function (data) {
            return { ok: response.ok, data: data && typeof data === 'object' ? data : {} };
          }, function () {
            return { ok: false, data: {} };
          });
        });
    };

    var errorText = function (data) {
      if (typeof data.error === 'string' && data.error !== '') { return data.error; }
      if (typeof data.message === 'string' && data.message !== '') { return data.message; }
      return labels.error || 'Error';
    };

    // Short description of the chosen template.
    var templateSelect = form.querySelector('select[name="template"]');
    if (templateSelect && hint) {
      var showHint = function () {
        var option = templateSelect.options[templateSelect.selectedIndex];
        hint.textContent = option ? (option.getAttribute('data-hint') || '') : '';
      };
      templateSelect.addEventListener('change', showHint);
      showHint();
    }

    // "Take over …": copies the form's current text into the generator (explicit, never automatic).
    root.querySelectorAll('[data-ai-take]').forEach(function (button) {
      button.addEventListener('click', function () {
        var target = form.querySelector('[name="' + button.getAttribute('data-ai-take') + '"]');
        var fields = parse(button, 'data-fields', []);
        var parts = [];
        if (Array.isArray(fields)) {
          fields.forEach(function (name) {
            var element = formField(name);
            var value = element ? fieldText(element) : '';
            if (value !== '') { parts.push(value); }
          });
        } else {
          Object.keys(fields).forEach(function (name) {
            var element = formField(name);
            var value = element ? fieldText(element) : '';
            if (value !== '') { parts.push(String(fields[name]) + ': ' + value); }
          });
        }
        if (!target) { return; }
        if (parts.length === 0) { setStatus(labels.nothing, true); return; }
        var max = parseInt(target.getAttribute('maxlength') || '0', 10);
        var text = parts.join(Array.isArray(fields) ? '\n\n' : '\n');
        target.value = max > 0 ? text.slice(0, max) : text;
        setStatus('');
      });
    });

    var insert = function (draft) {
      var target = formField(targets[draft.name]);
      if (!target) { return false; }
      target.value = draft.input.value;
      target.dispatchEvent(new Event('input', { bubbles: true }));
      target.dispatchEvent(new Event('change', { bubbles: true }));
      return true;
    };

    var copy = function (input, button) {
      var done = function () {
        var label = button.textContent;
        button.textContent = labels.copied || 'Copied';
        window.setTimeout(function () { button.textContent = label; }, 1500);
      };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(input.value).then(done, function () {});
        return;
      }
      input.focus();
      input.select();
      try { if (document.execCommand('copy')) { done(); } } catch (error) { /* copying is not available */ }
    };

    var refreshPreview = function (draft, preview) {
      var body = new FormData();
      body.append('_token', token ? token.value : '');
      body.append('template', template);
      body.append('text', draft.input.value);
      post(root.getAttribute('data-preview'), body).then(function (response) {
        if (response.ok && typeof response.data.html === 'string') {
          preview.innerHTML = response.data.html; // escaped by the server-side Markdown renderer
        } else {
          setStatus(errorText(response.data), true);
        }
      }).catch(function () { setStatus(labels.error, true); });
    };

    var render = function (data) {
      while (list.firstChild) { list.removeChild(list.firstChild); }
      while (notices && notices.firstChild) { notices.removeChild(notices.firstChild); }
      drafts = [];
      template = String(data.template || '');
      (Array.isArray(data.notices) ? data.notices : []).forEach(function (notice) {
        if (notices) { notices.appendChild(make('div', 'alert alert-info', String(notice))); }
      });
      (Array.isArray(data.fields) ? data.fields : []).forEach(function (field) {
        var name = String(field.name || '');
        var id = root.id + '-out-' + name.replace(/[^a-z0-9_]/g, '');
        var wrap = make('div', 'form-row ai-field');
        var label = make('label', '', String(field.label || name));
        label.htmlFor = id;
        var input = document.createElement(field.multiline ? 'textarea' : 'input');
        input.id = id;
        if (!field.multiline) { input.type = 'text'; }
        input.value = String(field.value || '');
        if (field.multiline) {
          input.rows = Math.min(20, Math.max(3, input.value.split('\n').length + Math.ceil(input.value.length / 110)));
        }
        if (field.markdown) { input.className = 'mono'; }
        if (field.max) { input.maxLength = parseInt(field.max, 10); }
        var draft = { name: name, input: input };
        var actions = make('div', 'gap ai-field-actions');
        var copyButton = make('button', 'btn btn-sm btn-outline', labels.copy || 'Copy');
        copyButton.type = 'button';
        copyButton.addEventListener('click', function () { copy(input, copyButton); });
        actions.appendChild(copyButton);
        if (formField(targets[name])) {
          var insertButton = make('button', 'btn btn-sm btn-outline', labels.insert || 'Insert');
          insertButton.type = 'button';
          insertButton.addEventListener('click', function () {
            if (insert(draft)) { setStatus(labels.inserted); }
          });
          actions.appendChild(insertButton);
        }
        wrap.appendChild(label);
        wrap.appendChild(input);
        if (field.markdown && typeof field.preview === 'string') {
          var preview = make('div', 'ai-preview');
          preview.innerHTML = field.preview; // escaped by the server-side Markdown renderer
          var refresh = make('button', 'btn btn-sm btn-outline', labels.refresh || 'Preview');
          refresh.type = 'button';
          refresh.addEventListener('click', function () { refreshPreview(draft, preview); });
          actions.appendChild(refresh);
          wrap.appendChild(actions);
          wrap.appendChild(make('div', 'help', labels.preview || 'Preview'));
          wrap.appendChild(preview);
        } else {
          wrap.appendChild(actions);
        }
        list.appendChild(wrap);
        drafts.push(draft);
      });
      if (insertAll) {
        insertAll.classList.toggle('hidden', !drafts.some(function (draft) { return !!formField(targets[draft.name]); }));
      }
      result.classList.remove('hidden');
    };

    if (insertAll) {
      insertAll.addEventListener('click', function () {
        var inserted = 0;
        drafts.forEach(function (draft) {
          if (draft.input.value.trim() !== '' && insert(draft)) { inserted++; }
        });
        if (inserted > 0) {
          setStatus(labels.inserted);
          closeDialog(root.closest('dialog'));
        }
      });
    }

    form.addEventListener('submit', function (event) {
      event.preventDefault();
      if (busy) { return; }
      busy = true;
      submit.disabled = true;
      root.setAttribute('aria-busy', 'true');
      setStatus(labels.generating);
      post(root.getAttribute('data-endpoint'), new FormData(form))
        .then(function (response) {
          if (!response.ok || response.data.ok !== true) {
            setStatus(errorText(response.data), true);
            return;
          }
          render(response.data);
          setStatus(labels.done);
        })
        .catch(function () { setStatus(labels.error, true); })
        .then(function () {
          busy = false;
          submit.disabled = false;
          root.removeAttribute('aria-busy');
        });
    });
  });
})();

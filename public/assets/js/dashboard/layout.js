/*
 * Dashboard customization: shows the layout panel, moves widgets with the
 * arrow buttons (keyboard) or drag and drop, announces new positions. The
 * order is stored when the form is saved (POST /dashboard/layout); without
 * JavaScript the arrow buttons submit the form themselves.
 */
(function () {
  'use strict';

  var panel = document.querySelector('[data-customize]');
  var toggle = document.querySelector('[data-customize-toggle]');
  var list = document.querySelector('[data-layout-list]');
  if (!panel || !list) { return; }
  var live = panel.querySelector('[data-layout-live]');

  if (toggle) {
    toggle.addEventListener('click', function (event) {
      event.preventDefault();
      var open = panel.classList.contains('hidden');
      panel.classList.toggle('hidden', !open);
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) {
        var first = panel.querySelector('input[type="checkbox"]');
        if (first) { first.focus(); }
      }
    });
  }
  panel.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && toggle) {
      panel.classList.add('hidden');
      toggle.setAttribute('aria-expanded', 'false');
      toggle.focus();
    }
  });

  var items = function () { return Array.prototype.slice.call(list.querySelectorAll('[data-widget-id]')); };

  function refresh() {
    var all = items();
    all.forEach(function (item, index) {
      item.querySelector('[data-move="up"]').disabled = index === 0;
      item.querySelector('[data-move="down"]').disabled = index === all.length - 1;
    });
  }

  function announce(item) {
    if (!live) { return; }
    var all = items();
    live.textContent = (live.getAttribute('data-moved') || '')
      .replace(':widget', item.getAttribute('data-label') || '')
      .replace(':position', String(all.indexOf(item) + 1))
      .replace(':count', String(all.length));
  }

  // Arrow buttons: move instantly instead of submitting the form.
  list.addEventListener('click', function (event) {
    var button = event.target instanceof Element ? event.target.closest('[data-move]') : null;
    if (!button) { return; }
    event.preventDefault();
    var item = button.closest('[data-widget-id]');
    if (button.getAttribute('data-move') === 'up' && item.previousElementSibling) {
      list.insertBefore(item, item.previousElementSibling);
    } else if (button.getAttribute('data-move') === 'down' && item.nextElementSibling) {
      list.insertBefore(item.nextElementSibling, item);
    }
    refresh();
    (button.disabled ? item.querySelector('[data-move]:not([disabled])') : button).focus();
    announce(item);
  });

  // Drag and drop (pointer users); the arrow buttons are the keyboard alternative.
  var dragged = null;
  items().forEach(function (item) {
    item.setAttribute('draggable', 'true');
    item.addEventListener('dragstart', function (event) {
      dragged = item;
      item.classList.add('is-dragging');
      if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', item.getAttribute('data-widget-id'));
      }
    });
    item.addEventListener('dragend', function () {
      item.classList.remove('is-dragging');
      dragged = null;
      refresh();
      announce(item);
    });
  });
  list.addEventListener('dragover', function (event) {
    if (!dragged) { return; }
    event.preventDefault();
    var target = event.target instanceof Element ? event.target.closest('[data-widget-id]') : null;
    if (!target || target === dragged) { return; }
    var box = target.getBoundingClientRect();
    list.insertBefore(dragged, event.clientY > box.top + box.height / 2 ? target.nextElementSibling : target);
  });
  list.addEventListener('drop', function (event) { event.preventDefault(); });

  var reset = panel.querySelector('[data-confirm-reset]');
  if (reset) {
    reset.addEventListener('click', function (event) {
      if (!window.confirm(reset.getAttribute('data-confirm-reset'))) { event.preventDefault(); }
    });
  }
})();

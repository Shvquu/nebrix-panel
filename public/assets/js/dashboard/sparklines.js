/*
 * Mini graphs (CPU/RAM of the last hour) of the service cards. Each card
 * names its JSON endpoint in data-sparkline; the data is loaded when the
 * card becomes visible (IntersectionObserver) and drawn as SVG paths –
 * no chart library, no inline styles (CSP).
 */
(function () {
  'use strict';

  var SVG = 'http://www.w3.org/2000/svg';
  var boxes = Array.prototype.slice.call(document.querySelectorAll('[data-sparkline]'));
  if (boxes.length === 0) { return; }

  function y(value) { return 22 - Math.max(0, Math.min(100, value)) / 100 * 20; }

  function format(value) { return value === null || value === undefined ? '–' : Math.round(value) + ' %'; }

  // Line (with gaps for missing values) and the area below it.
  function draw(svg, values) {
    while (svg.firstChild) { svg.removeChild(svg.firstChild); }
    var count = values.length;
    if (count < 2) { return; }
    var line = '';
    var area = '';
    var segment = [];
    var flush = function () {
      if (segment.length > 1) {
        area += 'M' + segment[0][0] + ' 24' + segment.map(function (p) { return 'L' + p[0] + ' ' + p[1]; }).join('') + 'L' + segment[segment.length - 1][0] + ' 24Z';
      }
      segment = [];
    };
    values.forEach(function (value, i) {
      var x = (i / (count - 1) * 100).toFixed(2);
      if (typeof value !== 'number') { flush(); return; }
      var point = [x, y(value).toFixed(2)];
      line += (segment.length === 0 ? 'M' : 'L') + point[0] + ' ' + point[1];
      segment.push(point);
    });
    flush();
    var fill = document.createElementNS(SVG, 'path');
    fill.setAttribute('d', area);
    fill.setAttribute('class', 'dash-spark-area');
    svg.appendChild(fill);
    var path = document.createElementNS(SVG, 'path');
    path.setAttribute('d', line);
    path.setAttribute('class', 'dash-spark-line');
    path.setAttribute('vector-effect', 'non-scaling-stroke');
    svg.appendChild(path);
  }

  function note(box, text) {
    var element = box.querySelector('[data-spark-note]');
    if (!element) { return; }
    element.textContent = text || '';
    element.classList.toggle('hidden', !text);
  }

  function fillAddress(box, address) {
    var card = box.closest('[data-service-card]');
    var slot = card ? card.querySelector('[data-address-slot]') : null;
    if (!slot || !address) { return; }
    var code = slot.querySelector('code');
    var button = slot.querySelector('[data-copy-text]');
    if (code) { code.textContent = address; }
    if (button) { button.setAttribute('data-copy-text', address); }
    slot.classList.remove('hidden');
  }

  function render(box, data) {
    var summary = box.getAttribute('data-summary') || '';
    var any = false;
    ['cpu', 'mem'].forEach(function (series) {
      var row = box.querySelector('[data-series="' + series + '"]');
      if (!row) { return; }
      var values = Array.isArray(data[series]) ? data[series] : [];
      var numbers = values.filter(function (v) { return typeof v === 'number'; });
      if (numbers.length > 0) { any = true; }
      draw(row.querySelector('svg'), values);
      var now = data[series + '_now'];
      row.querySelector('.dash-spark-value').textContent = format(now);
      var max = numbers.length > 0 ? Math.max.apply(null, numbers) : null;
      row.querySelector('svg').setAttribute('aria-label', summary
        .replace(':what', row.getAttribute('data-label') || series)
        .replace(':now', now === null || now === undefined ? '–' : String(Math.round(now)))
        .replace(':max', max === null ? '–' : String(Math.round(max))));
    });
    box.classList.add('is-loaded');
    note(box, any && (data.points || 0) >= 2 ? '' : box.getAttribute(any ? 'data-collecting' : 'data-unavailable'));
    fillAddress(box, data.address);
  }

  function load(box) {
    if (box.getAttribute('data-loading')) { return; }
    box.setAttribute('data-loading', '1');
    fetch(box.getAttribute('data-sparkline'), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (response) { return response.ok ? response.json() : Promise.reject(response.status); })
      .then(function (data) { render(box, data || {}); })
      .catch(function () {
        box.classList.add('is-unavailable');
        note(box, box.getAttribute('data-unavailable'));
      });
  }

  if (!('IntersectionObserver' in window)) {
    boxes.forEach(load);
    return;
  }
  var observer = new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      if (entry.isIntersecting) {
        observer.unobserve(entry.target);
        load(entry.target);
      }
    });
  }, { rootMargin: '120px' });
  boxes.forEach(function (box) { observer.observe(box); });
})();

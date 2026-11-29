/* Web Vitals (RUM) of sampled page views, see DOCUMENTATION/PERFORMANCE.md */
(function () {
  'use strict';
  var d = document.currentScript && document.currentScript.dataset;
  var types = window.PerformanceObserver && PerformanceObserver.supportedEntryTypes;
  if (!d || !types || !navigator.sendBeacon || navigator.webdriver || Math.random() * 100 >= Number(d.rate)) return;
  var v = { p: d.page }, cls = 0, win = 0, first = 0, last = 0, inter = {}, sent = false, r = Math.round;
  function observe(type, fn, extra) {
    if (types.indexOf(type) < 0) return false;
    new PerformanceObserver(function (l) { l.getEntries().forEach(fn); }).observe({ type: type, buffered: true, durationThreshold: extra });
    return true;
  }
  function track(e) {
    if (e.interactionId) inter[e.interactionId] = Math.max(inter[e.interactionId] || 0, e.duration);
  }
  observe('largest-contentful-paint', function (e) { v.lcp = r(e.startTime); });
  if (observe('layout-shift', function (e) {
    if (e.hadRecentInput) return;
    if (win && e.startTime - last < 1000 && e.startTime - first < 5000) win += e.value;
    else { win = e.value; first = e.startTime; }
    last = e.startTime;
    cls = Math.max(cls, win);
  })) v.cls = 0;
  var inp = observe('event', track, 40);
  observe('first-input', function (e) {
    track(e);
    if (!inp) v.fid = r(e.processingStart - e.startTime);
  });
  function send() {
    if (sent) return;
    sent = true;
    var nav = performance.getEntriesByType('navigation')[0];
    if (nav && nav.responseStart > 0) v.ttfb = r(nav.responseStart);
    if ('cls' in v) v.cls = r(cls * 1000);
    var all = Object.keys(inter).map(function (k) { return inter[k]; }).sort(function (a, b) { return b - a; });
    if (inp && all.length) v.inp = r(all[Math.min(all.length - 1, Math.floor(all.length / 50))]);
    navigator.sendBeacon(d.endpoint, JSON.stringify(v));
  }
  addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') send(); });
  addEventListener('pagehide', send);
})();

/* Nebrix – runs in <head> before the first paint (no defer): restores the collapsed menu rail
   from localStorage when the server could not render it from the nx_sidebar cookie. Nothing else. */
(function () {
  try {
    var state = window.localStorage.getItem('nx.sidebar');
    var html = document.documentElement;
    if (state === 'collapsed') { html.setAttribute('data-sidebar', 'collapsed'); }
    else if (state === 'expanded') { html.removeAttribute('data-sidebar'); }
  } catch (e) { /* storage unavailable */ }
})();

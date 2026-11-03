/* Applies the saved light/dark choice before the page is drawn (no flash), and handles the theme button. */
(function () {
  var KEY = 'bono-theme';
  function saved() { try { return localStorage.getItem(KEY); } catch (e) { return null; } }
  function apply(t) { if (t === 'light' || t === 'dark') document.documentElement.setAttribute('data-theme', t); else document.documentElement.removeAttribute('data-theme'); }
  function effective() {
    var t = document.documentElement.getAttribute('data-theme');
    if (t) return t;
    return window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  }
  apply(saved());
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-theme-toggle]');
    if (!b) return;
    var next = effective() === 'dark' ? 'light' : 'dark';
    apply(next);
    try { localStorage.setItem(KEY, next); } catch (x) {}
    b.setAttribute('aria-pressed', next === 'dark' ? 'true' : 'false');
    var m = document.querySelector('meta[name=color-scheme]'); if (m) m.content = next;
  });
})();

document.addEventListener('submit', function (e) {
  var form = e.target;
  if (!form || !form.matches) return;
  var msg = form.getAttribute('data-confirm');
  if (msg) {
    if (!window.confirm(msg)) {
      e.preventDefault();
    }
  }
});

document.addEventListener('click', function (e) {
  var toggle = e.target.closest('.nav-toggle');
  if (!toggle) return;
  var id = toggle.getAttribute('aria-controls');
  var nav = id ? document.getElementById(id) : null;
  if (!nav) return;
  var open = nav.classList.toggle('is-open');
  toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
});

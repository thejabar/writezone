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

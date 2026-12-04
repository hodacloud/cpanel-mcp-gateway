// CPanel MCP Gateway - tiny progressive enhancements (the panel works without JavaScript).
(function () {
  'use strict';
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!(t instanceof Element)) return;

    var copyBtn = t.closest('[data-copy]');
    if (copyBtn) {
      ev.preventDefault();
      var src = document.querySelector(copyBtn.getAttribute('data-copy'));
      if (!src) return;
      var text = src.textContent || '';
      var done = function () {
        var old = copyBtn.textContent;
        copyBtn.textContent = 'Copied';
        setTimeout(function () { copyBtn.textContent = old; }, 1500);
      };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(done);
      } else {
        var range = document.createRange();
        range.selectNodeContents(src);
        var sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
        try { document.execCommand('copy'); done(); } catch (e) { /* user can copy manually */ }
      }
      return;
    }

    var pick = t.closest('[data-fill]');
    if (pick) {
      var input = document.querySelector('input[name="' + pick.getAttribute('data-fill') + '"]');
      if (input) { input.value = pick.getAttribute('data-value'); input.focus(); }
      return;
    }

    if (t.closest('[data-toggle-nav]')) {
      var nav = document.getElementById('sidebar');
      if (nav) nav.classList.toggle('open');
    }
  });

  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (form instanceof HTMLFormElement && form.hasAttribute('data-confirm')) {
      if (!window.confirm(form.getAttribute('data-confirm'))) ev.preventDefault();
    }
  });
})();

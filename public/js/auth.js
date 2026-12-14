/* Sign-in pages: the "show password" eye button. No inline script (CSP). The button is hidden until this script runs.
   ES5 on purpose: Internet Explorer 11 has no NodeList.forEach. */
(function () {
  'use strict';

  Array.prototype.forEach.call(document.querySelectorAll('[data-toggle-password]'), function (btn) {
    var input = document.getElementById(btn.getAttribute('data-toggle-password'));
    if (!input) return;
    btn.hidden = false;
    btn.addEventListener('click', function () {
      var hidden = input.type === 'password';
      input.type = hidden ? 'text' : 'password';
      btn.setAttribute('aria-label', hidden ? 'Hide password' : 'Show password');
    });
  });
})();

/* Sign-in code step: the "Send the code again" button stays disabled until the Admin's resend wait (data-seconds) is over. */
(function () {
  'use strict';

  Array.prototype.forEach.call(document.querySelectorAll('[data-resend]'), function (btn) {
    var left = parseInt(btn.getAttribute('data-seconds'), 10) || 0;
    var timer = btn.querySelector('[data-resend-timer]');
    if (left <= 0) return;
    var tick = setInterval(function () {
      left -= 1;
      if (left <= 0) {
        clearInterval(tick);
        btn.disabled = false;
        if (timer) timer.textContent = '';
      } else if (timer) {
        timer.textContent = ' (' + left + 's)';
      }
    }, 1000);
  });
})();

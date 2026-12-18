/* Signed TOT viewer: read only. The browser can still be photographed or screen-captured, so this only removes the easy routes:
   save / print / copy shortcuts, the context menu, drag, and it hides the pages while the tab is in the background, when printing starts or PrintScreen is pressed. ES5. */
(function () {
  'use strict';

  var root = document.querySelector('[data-signed-viewer]');
  if (!root) return;
  var cover = root.querySelector('.signed-hidden');

  function hide() { root.className = root.className.replace(/\s*is-hidden/, '') + ' is-hidden'; if (cover) cover.hidden = false; }
  function show() { root.className = root.className.replace(/\s*is-hidden/, ''); if (cover) cover.hidden = true; }

  function stop(e) { if (e.preventDefault) e.preventDefault(); return false; }

  document.addEventListener('contextmenu', stop);
  document.addEventListener('dragstart', stop);
  document.addEventListener('copy', stop);
  document.addEventListener('cut', stop);

  document.addEventListener('keydown', function (e) {
    var key = (e.key || '').toLowerCase();
    var ctrl = e.ctrlKey || e.metaKey;
    if (key === 'printscreen' || e.keyCode === 44) {
      hide();
      try { if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(''); } catch (err) { /* ignore */ }
      window.setTimeout(show, 1500);
      return;
    }
    if (ctrl && (key === 's' || key === 'p' || key === 'c' || key === 'u' || key === 'a' || (e.shiftKey && key === 's'))) { stop(e); }
    if (e.metaKey && e.shiftKey && (key === '3' || key === '4' || key === '5')) { hide(); window.setTimeout(show, 1500); }
  });

  document.addEventListener('visibilitychange', function () { if (document.hidden) { hide(); } else { show(); } });
  window.addEventListener('beforeprint', hide);
  window.addEventListener('afterprint', show);
})();

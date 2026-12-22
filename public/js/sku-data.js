/* "SKU Data" popup of the Margin & Rebate section: the vendor types article numbers with their description and margins (no suggestions),
   confirms, and each article becomes one row of the margin table on the page. No inline script (CSP); the popup inputs have no name, so they are never posted. ES5. */
(function () {
  'use strict';

  var dialog = document.getElementById('sku-dialog');
  var openBtn = document.querySelector('[data-sku-open]');
  var form = document.getElementById('tot-form');
  if (!dialog || !openBtn || !form || typeof dialog.showModal !== 'function') return;

  var tbody = dialog.querySelector('[data-sku-rows]');
  var errorEl = dialog.querySelector('[data-sku-error]');
  var confirmEl = dialog.querySelector('[data-sku-confirm]');
  var summary = dialog.querySelector('[data-sku-summary]');
  var firstRows = parseInt(dialog.dataset.rows || '8', 10) || 8;
  var section = document.getElementById('margin_rebate');

  // typing in the popup must not trigger the page's autosave
  ['input', 'change'].forEach(function (type) { dialog.addEventListener(type, function (e) { e.stopPropagation(); }); });

  function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text !== undefined) node.textContent = text;
    return node;
  }
  function field(label, maxLength) {
    var td = el('td');
    var input = el('input', 'f');
    input.type = 'text';
    input.maxLength = maxLength;
    input.autocomplete = 'off';
    input.setAttribute('aria-label', label);
    td.appendChild(input);
    return { td: td, input: input };
  }
  function showError(text) { errorEl.textContent = text; errorEl.hidden = !text; }

  // ---- one popup row: [article] [description] [front end margin] [back end margin] ----
  function buildRow() {
    var tr = el('tr');
    var a = field('Article', 40), d = field('Description', 255), fe = field('Front end margin', 200), be = field('Back end margin', 200);
    [a, d, fe, be].forEach(function (f) { tr.appendChild(f.td); });
    tr._f = { article: a.input, desc: d.input, fe: fe.input, be: be.input };
    return tr;
  }
  function values(tr) {
    return { article: tr._f.article.value.trim(), description: tr._f.desc.value.trim(), fe: tr._f.fe.value.trim(), be: tr._f.be.value.trim() };
  }

  /** article numbers already in the margin table on the page */
  function pageArticles() {
    var list = {};
    section && section.querySelectorAll('[name^="form[margins]["][name$="][article]"]').forEach(function (i) { var v = i.value.trim(); if (v) list[v.toLowerCase()] = true; });
    return list;
  }

  function reset() {
    tbody.innerHTML = '';
    for (var i = 0; i < firstRows; i++) tbody.appendChild(buildRow());
    showError('');
    confirmEl.hidden = true;
  }

  openBtn.addEventListener('click', function () { reset(); dialog.showModal(); });
  dialog.querySelectorAll('[data-sku-cancel]').forEach(function (b) { b.addEventListener('click', function () { dialog.close(); }); });
  dialog.addEventListener('click', function (e) { if (e.target === dialog) dialog.close(); }); // click on the dim backdrop
  dialog.querySelector('[data-sku-more]').addEventListener('click', function () { var r = buildRow(); tbody.appendChild(r); r._f.article.focus(); });

  /** the rows to add, or the first problem found: a row without an article is an error when anything else is filled in, so nothing is silently dropped */
  function collect() {
    var rows = [], seen = {}, onPage = pageArticles(), problem = null;
    Array.prototype.forEach.call(tbody.querySelectorAll('tr'), function (tr, n) {
      var v = values(tr);
      if (!v.article && !v.description && !v.fe && !v.be) return; // empty row
      if (problem) return;
      if (!v.article) { problem = 'Row ' + (n + 1) + ': enter the article number.'; return; }
      var key = v.article.toLowerCase();
      if (seen[key]) { problem = 'Article ' + v.article + ' is entered more than once.'; return; }
      if (onPage[key]) { problem = 'Article ' + v.article + ' is already listed in Margin & Rebate.'; return; }
      seen[key] = true;
      rows.push(v);
    });
    return problem ? { problem: problem } : { rows: rows };
  }

  // ---- Add: confirm the entered values first ----
  dialog.querySelector('[data-sku-add]').addEventListener('click', function () {
    var res = collect();
    if (res.problem) { showError(res.problem); return; }
    if (!res.rows.length) { showError('Enter at least one article.'); return; }
    showError('');
    summary.innerHTML = '';
    res.rows.forEach(function (r) {
      var tr = el('tr');
      [r.article, r.description || '-', r.fe || '-', r.be || '-'].forEach(function (t) { tr.appendChild(el('td', '', t)); });
      summary.appendChild(tr);
    });
    confirmEl.hidden = false;
    confirmEl.querySelector('[data-sku-confirm-yes]').focus();
  });
  dialog.querySelector('[data-sku-back]').addEventListener('click', function () { confirmEl.hidden = true; });

  // ---- put the confirmed rows into the page's margin table (one article per row; the other two columns stay empty) ----
  function marginRows() {
    return Array.prototype.filter.call(section.querySelectorAll('table.mini tr'), function (tr) { return tr.querySelector('[name^="form[margins]["]'); });
  }
  function isBlank(tr) {
    return Array.prototype.every.call(tr.querySelectorAll('[name^="form[margins]["]'), function (i) { return i.value.trim() === ''; });
  }
  function nextIndex(rows) {
    var max = -1;
    rows.forEach(function (tr) {
      tr.querySelectorAll('[name^="form[margins]["]').forEach(function (i) {
        var m = i.name.match(/^form\[margins\]\[(\d+)\]/);
        if (m) max = Math.max(max, parseInt(m[1], 10));
      });
    });
    return max + 1;
  }
  function newRowLike(last, index) {
    var tr = last.cloneNode(true);
    var oldIdx = (last.querySelector('[name^="form[margins]["]').name.match(/^form\[margins\]\[(\d+)\]/) || [])[1];
    tr.querySelectorAll('[name^="form[margins]["]').forEach(function (i) {
      i.name = i.name.replace('[margins][' + oldIdx + ']', '[margins][' + index + ']');
      if (i.id) i.id = i.id.replace('margins-' + oldIdx + '-', 'margins-' + index + '-');
      i.value = '';
      i.style.height = '';
    });
    tr.querySelectorAll('.error, [data-live-error]').forEach(function (n) { n.remove(); });
    last.parentNode.insertBefore(tr, last.nextSibling);
    return tr;
  }
  function cell(tr, name) { return tr.querySelector('[name$="][' + name + ']"]'); }
  function setValue(input, value) {
    if (!input) return;
    var max = parseInt(input.getAttribute('maxlength') || '0', 10);
    input.value = max ? value.slice(0, max) : value;
    input.dispatchEvent(new Event('input', { bubbles: true })); // grows the textarea and schedules the autosave
    input.dispatchEvent(new Event('change', { bubbles: true }));
  }

  dialog.querySelector('[data-sku-confirm-yes]').addEventListener('click', function () {
    if (!section) { dialog.close(); return; }
    var res = collect();
    if (res.problem) { confirmEl.hidden = true; showError(res.problem); return; }
    var existing = marginRows();
    var blanks = existing.filter(isBlank);
    var idx = nextIndex(existing);

    res.rows.forEach(function (r) {
      var tr = blanks.shift();
      if (!tr) { tr = newRowLike(existing[existing.length - 1], idx++); existing.push(tr); }
      setValue(cell(tr, 'article'), r.article);
      setValue(cell(tr, 'article_description'), r.description);
      setValue(cell(tr, 'front_end_margin'), r.fe);
      setValue(cell(tr, 'back_end_margin'), r.be);
    });

    dialog.close();
    section.scrollIntoView({ block: 'start' });
  });
})();

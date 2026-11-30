/* SPDX-License-Identifier: AGPL-3.0-or-later
   SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie */
// Onglets
document.querySelectorAll('.tabs').forEach(function (bar) {
  var links = bar.querySelectorAll('a[data-tab]');
  function show(id) {
    links.forEach(function (a) { a.classList.toggle('on', a.dataset.tab === id); });
    document.querySelectorAll('.tab').forEach(function (t) { t.classList.toggle('on', t.id === 'tab-' + id); });
  }
  links.forEach(function (a) {
    a.addEventListener('click', function (e) { e.preventDefault(); show(a.dataset.tab); history.replaceState(null, '', '#' + a.dataset.tab); });
  });
  var h = location.hash.replace('#', '');
  show(h && bar.querySelector('[data-tab="' + h + '"]') ? h : (links[0] && links[0].dataset.tab));
});

// Tout cocher
document.querySelectorAll('input[data-checkall]').forEach(function (c) {
  c.addEventListener('change', function () {
    document.querySelectorAll('input[name="' + c.dataset.checkall + '"]').forEach(function (x) { x.checked = c.checked; });
  });
});

// Filtre de tableau côté client
document.querySelectorAll('input[data-filter]').forEach(function (inp) {
  inp.addEventListener('input', function () {
    var v = inp.value.toLowerCase();
    document.querySelectorAll(inp.dataset.filter + ' tbody tr').forEach(function (tr) {
      tr.style.display = tr.textContent.toLowerCase().indexOf(v) >= 0 ? '' : 'none';
    });
  });
});

// Champs dépendants d'un select (data-show="valeur1,valeur2" sur l'élément, data-dep="id du select")
function refreshDeps() {
  document.querySelectorAll('[data-dep]').forEach(function (el) {
    var sel = document.getElementById(el.dataset.dep);
    if (!sel) return;
    el.style.display = el.dataset.show.split(',').indexOf(sel.value) >= 0 ? '' : 'none';
  });
}
document.querySelectorAll('select').forEach(function (s) { s.addEventListener('change', refreshDeps); });
refreshDeps();

// Confirmation
document.querySelectorAll('[data-confirm]').forEach(function (el) {
  el.addEventListener('click', function (e) { if (!confirm(el.dataset.confirm)) e.preventDefault(); });
});

// Copier dans le presse-papiers
document.querySelectorAll('[data-copy]').forEach(function (el) {
  el.addEventListener('click', function () {
    navigator.clipboard.writeText(el.dataset.copy).then(function () {
      var t = el.textContent; el.textContent = 'Copié ✓'; setTimeout(function () { el.textContent = t; }, 1200);
    });
  });
});

// Révéler un secret
document.querySelectorAll('[data-reveal]').forEach(function (el) {
  el.addEventListener('click', function () {
    var t = document.getElementById(el.dataset.reveal);
    t.textContent = t.dataset.secret; el.remove();
  });
});

// Sélecteur de la bibliothèque de scripts : remplit le script et l'interpréteur
document.querySelectorAll('.script-picker').forEach(function (sel) {
  var data = {};
  try { data = JSON.parse(sel.nextElementSibling.textContent); } catch (e) {}
  sel.addEventListener('change', function () {
    var s = data[sel.value];
    if (!s) return;
    var ta = document.getElementById(sel.dataset.target), sh = document.getElementById(sel.dataset.shell);
    if (ta && ta.value.trim() && !confirm('Remplacer le script en cours de saisie ?')) { sel.value = ''; return; }
    if (ta) ta.value = s.content;
    if (sh) { sh.value = s.shell; sh.dispatchEvent(new Event('change')); }
    var help = sel.parentNode.querySelector('.script-desc');
    if (help) help.textContent = s.desc;
  });
});

// Recherche globale : Ctrl+K (ou /) depuis n'importe quelle page
(function () {
  if (!document.querySelector('.side')) return;
  var back = null, input, list, items = [], sel = 0, timer = null, seq = 0;
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function render() {
    if (!items.length) { list.innerHTML = '<li class="qs-empty">Aucun résultat</li>'; return; }
    var h = '', last = '';
    items.forEach(function (it, i) {
      if (it.sec !== last) { h += '<li class="sec">' + esc(it.sec) + '</li>'; last = it.sec; }
      h += '<li><a href="' + esc(it.href) + '" data-i="' + i + '" class="' + (i === sel ? 'on' : '') + '"><i>' + esc(it.ico) + '</i><span>' + esc(it.label) + '</span>' + (it.hint ? '<small>' + esc(it.hint) + '</small>' : '') + '</a></li>';
    });
    list.innerHTML = h;
    var on = list.querySelector('a.on'); if (on) on.scrollIntoView({ block: 'nearest' });
  }
  function search() {
    var my = ++seq;
    fetch('index.php?p=search_api&q=' + encodeURIComponent(input.value.trim()), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); }).then(function (d) { if (my !== seq) return; items = d; sel = 0; render(); });
  }
  function open() {
    if (back) return;
    back = document.createElement('div'); back.className = 'qs-back';
    back.innerHTML = '<div class="qs" role="dialog" aria-label="Recherche"><input type="search" placeholder="Nom de poste, IP, utilisateur, n° de série, logiciel, script…" autocomplete="off"><ul></ul>' +
      '<div class="qs-foot"><kbd>↑</kbd> <kbd>↓</kbd> naviguer · <kbd>Entrée</kbd> ouvrir · <kbd>Échap</kbd> fermer</div></div>';
    document.body.appendChild(back);
    input = back.querySelector('input'); list = back.querySelector('ul');
    back.addEventListener('mousedown', function (e) { if (e.target === back) close(); });
    list.addEventListener('mousemove', function (e) { var a = e.target.closest('a[data-i]'); if (a && +a.dataset.i !== sel) { sel = +a.dataset.i; list.querySelectorAll('a').forEach(function (x) { x.classList.toggle('on', x === a); }); } });
    input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(search, 150); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { sel = Math.min(items.length - 1, sel + 1); render(); e.preventDefault(); }
      else if (e.key === 'ArrowUp') { sel = Math.max(0, sel - 1); render(); e.preventDefault(); }
      else if (e.key === 'Enter' && items[sel]) { location.href = items[sel].href; }
      else if (e.key === 'Escape') close();
    });
    input.focus(); search();
  }
  function close() { if (back) { back.remove(); back = null; } }
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K')) { e.preventDefault(); back ? close() : open(); }
    else if (e.key === '/' && !back && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName) && !document.activeElement.isContentEditable) { e.preventDefault(); open(); }
  });
  document.querySelectorAll('[data-search]').forEach(function (b) { b.addEventListener('click', open); });
})();

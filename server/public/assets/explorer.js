/* SPDX-License-Identifier: AGPL-3.0-or-later
   SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie */
// OpenVigie — explorateur de groupes : arborescence, glisser-déposer, menus contextuels
(function () {
  'use strict';
  var root = document.getElementById('explorer');
  if (!root) return;
  var CSRF = root.dataset.csrf, CAN_EDIT = root.dataset.canEdit === '1', U = window.PARC.url;
  var $ = function (id) { return document.getElementById(id); };
  var KIND = { all: 'Automatique', manual: 'Groupe manuel', dynamic: 'Groupe dynamique', ou: 'Unité d\'organisation AD', adgroup: 'Groupe de sécurité AD', none: 'Postes sans groupe' };
  var ICON = { all: '🖥', manual: '📁', dynamic: '⚡', ou: '🏢', adgroup: '🛡', none: '📭', folder: '🏢' };
  var SRC = { auto: 'automatique', manual: 'manuel', rule: 'règle', ad_dn: 'OU (agent)', ldap: 'AD (LDAP)', sub: 'sous-groupe' };

  var state = { nodes: [], byId: {}, ungrouped: 0, current: null, members: [], sel: new Set(), last: null, sort: 'host', dir: 1, filter: '' };
  var open = loadOpen();
  var drag = null;

  // ------------------------------------------------------------------ utilitaires
  function loadOpen() { try { return new Set(JSON.parse(localStorage.getItem('parc.tree.open') || '[]')); } catch (e) { return new Set(); } }
  function saveOpen() { try { localStorage.setItem('parc.tree.open', JSON.stringify(Array.from(open))); } catch (e) {} }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function api(params) {
    return fetch(U.api + '&' + new URLSearchParams(params), { credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }
  function post(params) {
    var fd = new FormData();
    fd.append('_csrf', CSRF);
    Object.keys(params).forEach(function (k) {
      var v = params[k];
      if (Array.isArray(v)) v.forEach(function (x) { fd.append(k + '[]', x); }); else fd.append(k, v);
    });
    return fetch(U.api, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); })
      .then(function (d) { toast(d.error || d.msg || 'OK', !!d.error); if (d.sign) location.href = d.sign; return d; });
  }
  var toastTimer;
  function toast(msg, err) {
    var t = $('toast'); t.textContent = msg; t.className = 'toast show' + (err ? ' err' : '');
    clearTimeout(toastTimer); toastTimer = setTimeout(function () { t.className = 'toast'; }, 3500);
  }
  function ask(title, label, value, extraHtml) {
    return new Promise(function (resolve) {
      $('modal-title').textContent = title; $('modal-label').textContent = label;
      $('modal-input').value = value || ''; $('modal-extra').innerHTML = extraHtml || '';
      $('modal').style.display = 'flex'; setTimeout(function () { $('modal-input').select(); }, 20);
      function done(v) { $('modal').style.display = 'none'; $('modal-form').onsubmit = null; $('modal-cancel').onclick = null; resolve(v); }
      $('modal-form').onsubmit = function (e) { e.preventDefault(); done({ value: $('modal-input').value.trim(), form: $('modal-form') }); };
      $('modal-cancel').onclick = function () { done(null); };
    });
  }
  function isLocal(n) { return n && (n.kind === 'manual' || n.kind === 'dynamic'); }
  function descendants(id) {
    var out = [], stack = [id];
    while (stack.length) { var p = stack.pop(); state.nodes.forEach(function (n) { if (n.parent === p && isLocal(n)) { out.push(n.id); stack.push(n.id); } }); }
    return out;
  }
  function localList() {
    // groupes locaux à plat, indentés selon la hiérarchie
    var out = [];
    (function walk(parent, depth) {
      state.nodes.filter(function (n) { return isLocal(n) && (n.parent || null) === parent; })
        .sort(function (a, b) { return a.name.localeCompare(b.name, 'fr'); })
        .forEach(function (n) { out.push({ n: n, depth: depth }); walk(n.id, depth + 1); });
    })(null, 0);
    return out;
  }

  // ------------------------------------------------------------------ arborescence
  function loadTree() {
    return api({ act: 'tree' }).then(function (d) {
      state.nodes = d.nodes; state.ungrouped = d.ungrouped; state.byId = {};
      d.nodes.forEach(function (n) { state.byId[n.id] = n; });
      // les parents inexistants ou non locaux sont ignorés
      d.nodes.forEach(function (n) { if (n.parent && !isLocal(state.byId[n.parent])) n.parent = null; });
      renderTree();
      if (!state.current) {
        var all = d.nodes.find(function (n) { return n.kind === 'all'; });
        select(all ? all.id : 'none');
      } else {
        renderHead();
      }
    });
  }

  function nodeEl(n, depth, children, key) {
    var li = document.createElement('div');
    li.className = 'tn';
    var row = document.createElement('div');
    row.className = 'tn-row' + (n && String(state.current) === String(n.id) ? ' on' : '');
    row.style.paddingLeft = (6 + depth * 16) + 'px';
    var hasKids = children && children.length;
    // premier niveau ouvert par défaut (sauf s'il a été replié)
    var isOpen = !!state.filter || (depth <= 1 ? !open.has('c:' + key) : open.has(key));
    var kind = n ? n.kind : 'folder';
    var count = n ? '<span class="tn-count' + (n.online ? '' : ' off') + '" title="' + n.online + ' en ligne sur ' + n.n + '">' + (n.n ? n.online + '/' + n.n : '0') + '</span>' : '';
    var fail = n && n.failed ? '<span class="tn-fail" title="Échecs de déploiement">' + n.failed + '</span>' : '';
    row.innerHTML = '<span class="tn-caret">' + (hasKids ? (isOpen ? '▾' : '▸') : '') + '</span><span class="tn-ico">' + ICON[kind] + '</span>'
      + '<span class="tn-name">' + esc(n ? (n.label || n.name) : key.replace(/^ou:/, '').split('/').pop()) + '</span>' + fail + count;
    if (n) {
      row.dataset.gid = n.id; row.dataset.kind = n.kind;
      if (isLocal(n) && CAN_EDIT) row.draggable = true;
    }
    row.dataset.key = key;
    li.appendChild(row);
    if (hasKids) {
      var box = document.createElement('div');
      box.className = 'tn-kids';
      box.style.display = isOpen ? '' : 'none';
      children.forEach(function (c) { box.appendChild(c); });
      li.appendChild(box);
      row.querySelector('.tn-caret').addEventListener('click', function (e) {
        e.stopPropagation();
        var k = depth <= 1 ? 'c:' + key : key;
        if (open.has(k)) open.delete(k); else open.add(k);
        saveOpen(); renderTree();
      });
    }
    return li;
  }

  function matches(name) { return !state.filter || name.toLowerCase().indexOf(state.filter) >= 0; }

  function renderTree() {
    var tree = $('tree');
    tree.innerHTML = '';
    var all = state.nodes.find(function (n) { return n.kind === 'all'; });
    if (all) tree.appendChild(nodeEl(all, 0, null, 'g' + all.id));
    tree.appendChild(nodeEl({ id: 'none', kind: 'none', name: 'Sans groupe', n: state.ungrouped, online: state.ungrouped, failed: 0 }, 0, null, 'none'));

    // groupes locaux imbriqués
    function buildLocal(parent, depth) {
      return state.nodes.filter(function (n) { return isLocal(n) && (n.parent || null) === parent; })
        .sort(function (a, b) { return a.name.localeCompare(b.name, 'fr'); })
        .map(function (n) {
          var kids = buildLocal(n.id, depth + 1);
          if (!matches(n.name) && !kids.length) return null;
          return nodeEl(n, depth, kids, 'g' + n.id);
        }).filter(Boolean);
    }
    var locals = buildLocal(null, 1);
    tree.appendChild(section('Mes groupes', 'local-root', locals, CAN_EDIT));

    // OU : arborescence d'après le libellé « domaine/OU/sous-OU »
    var ouRoot = {};
    state.nodes.filter(function (n) { return n.kind === 'ou'; }).forEach(function (n) {
      var parts = n.name.split('/'), cur = ouRoot, path = '';
      parts.forEach(function (p, i) {
        path += (i ? '/' : '') + p;
        cur[p] = cur[p] || { _n: null, _c: {}, _path: path };
        if (i === parts.length - 1) cur[p]._n = n;
        cur = cur[p]._c;
      });
    });
    function buildOu(obj, depth) {
      return Object.keys(obj).sort(function (a, b) { return a.localeCompare(b, 'fr'); }).map(function (k) {
        var o = obj[k], kids = buildOu(o._c, depth + 1);
        if (o._n) o._n.label = k;
        if (!matches(k) && !kids.length) return null;
        return nodeEl(o._n, depth, kids, 'ou:' + o._path);
      }).filter(Boolean);
    }
    var ous = buildOu(ouRoot, 1);
    if (ous.length || !state.filter) tree.appendChild(section('Active Directory', 'ou-root', ous.length ? ous : null, false,
      'Aucune OU : les postes Windows du domaine remontent automatiquement la leur.'));

    var adg = state.nodes.filter(function (n) { return n.kind === 'adgroup' && matches(n.name); })
      .map(function (n) { return nodeEl(n, 1, null, 'g' + n.id); });
    if (adg.length) tree.appendChild(section('Groupes de sécurité AD', 'adg-root', adg, false));
  }

  function section(title, key, items, dropRoot, emptyText) {
    var d = document.createElement('div');
    d.className = 'tsec';
    var isOpen = !open.has('closed:' + key) || state.filter;
    d.innerHTML = '<div class="tsec-h" data-key="' + key + '"' + (dropRoot ? ' data-drop-root="1"' : '') + '><span class="tn-caret">' + (isOpen ? '▾' : '▸') + '</span>' + esc(title) + '</div>';
    var box = document.createElement('div');
    box.style.display = isOpen ? '' : 'none';
    if (items && items.length) items.forEach(function (i) { box.appendChild(i); });
    else box.innerHTML = '<div class="small muted" style="padding:4px 10px 8px 28px">' + esc(emptyText || 'Aucun groupe — clic droit ou « Nouveau groupe ».') + '</div>';
    d.appendChild(box);
    d.firstChild.addEventListener('click', function () {
      if (open.has('closed:' + key)) open.delete('closed:' + key); else open.add('closed:' + key);
      saveOpen(); renderTree();
    });
    return d;
  }

  // ------------------------------------------------------------------ sélection d'un groupe
  function currentNode() {
    if (state.current === 'none') return { id: 'none', kind: 'none', name: 'Sans groupe', n: state.ungrouped, online: 0, pkgs: 0, failed: 0 };
    return state.byId[state.current];
  }

  function select(gid) {
    state.current = gid; state.sel.clear(); state.last = null;
    document.querySelectorAll('.tn-row.on').forEach(function (r) { r.classList.remove('on'); });
    var row = document.querySelector('.tn-row[data-gid="' + gid + '"]');
    if (row) row.classList.add('on');
    renderHead();
    $('members').querySelector('tbody').innerHTML = '<tr><td colspan="9" class="muted">Chargement…</td></tr>';
    return api({ act: 'members', gid: gid }).then(function (d) { state.members = d.members || []; renderMembers(); });
  }

  function renderHead() {
    var n = currentNode();
    if (!n) return;
    $('pane-title').innerHTML = ICON[n.kind] + ' ' + esc(n.label || n.name);
    $('pane-sub').textContent = KIND[n.kind] + (n.desc ? ' — ' + n.desc : '') + (n.kind === 'ou' ? ' — ' + n.name : '');
    var acts = '';
    if (n.id !== 'none') {
      acts += '<a class="btn" href="' + U.group + '&id=' + n.id + '">Ouvrir le groupe ›</a>';
      if (n.kind === 'dynamic' || (n.kind === 'manual' && CAN_EDIT)) acts += '<a class="btn" href="' + U.group + '&id=' + n.id + '#rules">' + (n.kind === 'dynamic' ? 'Règles' : 'Rendre dynamique') + '</a>';
    }
    $('pane-actions').innerHTML = acts;
    $('pane-stats').innerHTML = n.id === 'none' ? '<span class="chip">' + n.n + ' poste(s) dans aucun groupe</span>'
      : '<span class="chip"><b>' + n.n + '</b> poste(s)</span><span class="chip ok"><b>' + n.online + '</b> en ligne</span>'
      + '<span class="chip"><b>' + n.pkgs + '</b> logiciel(s) affecté(s)</span>' + (n.failed ? '<span class="chip crit"><b>' + n.failed + '</b> échec(s)</span>' : '');
  }

  // ------------------------------------------------------------------ membres
  function filtered() {
    var f = state.filter2 || '';
    var list = state.members.filter(function (m) {
      return !f || (m.host + ' ' + m.ip + ' ' + m.user + ' ' + m.model + ' ' + m.osname).toLowerCase().indexOf(f) >= 0;
    });
    var k = state.sort, d = state.dir;
    list.sort(function (a, b) {
      var x = a[k], y = b[k];
      if (typeof x === 'number' || typeof y === 'number') return ((x || 0) - (y || 0)) * d;
      return String(x || '').localeCompare(String(y || ''), 'fr', { numeric: true }) * d;
    });
    return list;
  }

  function bar(v) {
    if (v == null) return '<span class="muted">—</span>';
    var c = v >= 90 ? 'crit' : v >= 80 ? 'warn' : 'ok';
    return '<div class="bar mini ' + c + '"><span style="width:' + Math.min(100, v) + '%"></span><em>' + Math.round(v) + '%</em></div>';
  }

  function renderMembers() {
    var list = filtered(), tb = $('members').querySelector('tbody');
    var html = '';
    list.forEach(function (m) {
      html += '<tr data-id="' + m.id + '" draggable="' + (CAN_EDIT ? 'true' : 'false') + '" class="' + (state.sel.has(m.id) ? 'sel' : '') + '">'
        + '<td><input type="checkbox" ' + (state.sel.has(m.id) ? 'checked' : '') + '></td>'
        + '<td class="nowrap"><span class="dot ' + (m.online ? 'on' : '') + '"></span><b>' + esc(m.host) + '</b></td>'
        + '<td><span class="os os-' + m.os + '">' + esc(m.osname || m.os) + '</span></td>'
        + '<td class="mono small">' + esc(m.ip) + '</td><td class="small">' + esc(m.user) + '</td>'
        + '<td class="small ellip" title="' + esc(m.model) + '">' + esc(m.model) + '</td>'
        + '<td>' + (m.online ? bar(m.cpu) : '') + '</td><td>' + (m.online ? bar(m.mem) : '') + '</td>'
        + '<td class="small muted">' + esc(m.src.map(function (s) { return SRC[s] || s; }).join(', ')) + '</td></tr>';
    });
    tb.innerHTML = html;
    var empty = $('members-empty');
    empty.style.display = list.length ? 'none' : '';
    var n = currentNode();
    empty.textContent = state.members.length ? 'Aucun poste ne correspond au filtre.'
      : (n && n.kind === 'manual' ? 'Groupe vide — glissez-y des postes depuis un autre groupe.' : 'Aucun poste.');
    updateSel();
    document.querySelectorAll('#members th[data-k]').forEach(function (th) {
      th.classList.toggle('sorted', th.dataset.k === state.sort);
      th.dataset.dir = th.dataset.k === state.sort ? (state.dir > 0 ? '▲' : '▼') : '';
    });
  }

  function updateSel() {
    var n = state.sel.size;
    $('sel-info').textContent = n ? n + ' sélectionné(s) — glissez-les sur un groupe, ou clic droit' : state.members.length + ' poste(s)';
    $('check-all').checked = n > 0 && n === filtered().length;
    document.querySelectorAll('#members tbody tr').forEach(function (tr) {
      var on = state.sel.has(+tr.dataset.id);
      tr.classList.toggle('sel', on);
      tr.firstChild.firstChild.checked = on;
    });
  }

  function rowClick(e, id) {
    var list = filtered().map(function (m) { return m.id; });
    if (e.shiftKey && state.last !== null) {
      var a = list.indexOf(state.last), b = list.indexOf(id);
      if (a > b) { var t = a; a = b; b = t; }
      if (!e.ctrlKey && !e.metaKey) state.sel.clear();
      for (var i = a; i <= b; i++) state.sel.add(list[i]);
    } else if (e.ctrlKey || e.metaKey || e.target.type === 'checkbox') {
      if (state.sel.has(id)) state.sel.delete(id); else state.sel.add(id);
      state.last = id;
    } else {
      state.sel.clear(); state.sel.add(id); state.last = id;
    }
    updateSel();
  }

  // ------------------------------------------------------------------ actions
  function refresh() { return loadTree().then(function () { return select(state.current); }); }

  function addTo(target, ids, move) {
    var cur = currentNode();
    var p = { act: move ? 'move' : 'add', to: target.id, ids: ids };
    if (move) p.from = cur.id;
    return post(p).then(refresh);
  }

  function removeFromCurrent(ids) {
    var cur = currentNode();
    if (!isLocal(cur) && cur.kind !== 'ou' && cur.kind !== 'adgroup') return;
    return post({ act: 'remove', gid: cur.id, ids: ids }).then(refresh);
  }

  function newGroup(parent) {
    var parentNode = parent ? state.byId[parent] : null;
    return ask(parentNode ? 'Nouveau sous-groupe de « ' + parentNode.name + ' »' : 'Nouveau groupe', 'Nom du groupe', '',
      '<label class="inline"><input type="checkbox" id="modal-dyn"> Groupe dynamique (appartenance par règles)</label>')
      .then(function (r) {
        if (!r || !r.value) return;
        var dyn = document.getElementById('modal-dyn').checked;
        return post({ act: 'create', name: r.value, parent: parent || 0 }).then(function (d) {
          if (d.id && parent) { open.add('g' + parent); open.delete('c:g' + parent); saveOpen(); }
          if (d.id && dyn) { location.href = U.group + '&id=' + d.id + '#rules'; return; }
          return loadTree().then(function () { if (d.id) select(d.id); });
        });
      });
  }

  function renameGroup(n) {
    return ask('Renommer le groupe', 'Nouveau nom', n.name).then(function (r) {
      if (r && r.value && r.value !== n.name) return post({ act: 'rename', gid: n.id, name: r.value }).then(loadTree);
    });
  }

  function deleteGroup(n) {
    if (!confirm('Supprimer le groupe « ' + n.name + ' » ?\nLes postes ne sont pas supprimés ; les logiciels déjà installés restent en place.')) return;
    return post({ act: 'delete', gid: n.id }).then(function () {
      if (String(state.current) === String(n.id)) state.current = null;
      return loadTree().then(function () { if (state.current) select(state.current); });
    });
  }

  function agentTask(type, ids) {
    var label = { reboot: 'Redémarrer', shutdown: 'Éteindre' }[type];
    if (label && !confirm(label + ' ' + ids.length + ' poste(s) ?')) return;
    return post({ act: 'task', type: type, ids: ids });
  }

  function copy(text) {
    if (navigator.clipboard) navigator.clipboard.writeText(text).then(function () { toast('Copié : ' + text); });
  }

  // ------------------------------------------------------------------ menu contextuel
  var ctx = $('ctx');
  function hideMenu() { ctx.style.display = 'none'; ctx.innerHTML = ''; }
  function buildMenu(items) {
    var ul = document.createElement('ul');
    items.forEach(function (it) {
      var li = document.createElement('li');
      if (it === '-') { li.className = 'sep'; ul.appendChild(li); return; }
      li.innerHTML = '<span class="mi">' + (it.icon || '') + '</span>' + esc(it.label) + (it.sub ? '<span class="sub">▸</span>' : '') + (it.hint ? '<span class="hint">' + esc(it.hint) + '</span>' : '');
      if (it.danger) li.className = 'danger';
      if (it.disabled) li.className += ' dis';
      if (it.sub) { li.className += ' has-sub'; li.appendChild(buildMenu(it.sub)); }
      else if (!it.disabled) li.addEventListener('click', function (e) { e.stopPropagation(); hideMenu(); it.action(); });
      ul.appendChild(li);
    });
    return ul;
  }
  function showMenu(e, items) {
    e.preventDefault();
    ctx.innerHTML = '';
    ctx.appendChild(buildMenu(items));
    ctx.style.display = 'block';
    var w = ctx.offsetWidth, h = ctx.offsetHeight;
    ctx.style.left = Math.min(e.clientX, window.innerWidth - w - 8) + 'px';
    ctx.style.top = Math.min(e.clientY, window.innerHeight - h - 8) + 'px';
    ctx.classList.toggle('flip', e.clientX + w * 2 > window.innerWidth);
  }
  document.addEventListener('click', hideMenu);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { hideMenu(); } });
  window.addEventListener('blur', hideMenu);

  function groupTargets(exclude, cb) {
    var list = localList().filter(function (x) { return x.n.id !== exclude; });
    if (!list.length) return [{ label: 'Aucun groupe local — créez-en un', disabled: true }];
    return list.map(function (x) {
      return { label: '  '.repeat(x.depth) + x.n.name, icon: ICON[x.n.kind], action: function () { cb(x.n); } };
    });
  }

  function memberMenu(e, id) {
    if (!state.sel.has(id)) { state.sel.clear(); state.sel.add(id); state.last = id; updateSel(); }
    var ids = Array.from(state.sel), one = ids.length === 1 ? state.members.find(function (m) { return m.id === ids[0]; }) : null;
    var cur = currentNode(), items = [];
    if (one) {
      items.push({ label: 'Ouvrir la fiche', icon: '↗', hint: 'double-clic', action: function () { location.href = U.agent + '&id=' + one.id; } });
      items.push({ label: 'Supervision', icon: '📈', action: function () { location.href = U.agent + '&id=' + one.id + '#mon'; } });
      if (one.rd) items.push({ label: 'Prendre la main (RustDesk)', icon: '▶', action: function () { location.href = U.rustdesk + '&id=' + one.id; } });
      items.push('-');
    } else {
      items.push({ label: ids.length + ' postes sélectionnés', disabled: true }, '-');
    }
    if (CAN_EDIT) {
      items.push({ label: 'Rafraîchir l\'inventaire', icon: '↻', action: function () { agentTask('inventory', ids); } });
      if (one) items.push({ label: 'Exécuter un script…', icon: '⌨', action: function () { location.href = U.agent + '&id=' + one.id + '#run'; } });
      items.push({ label: 'Récupérer le journal de l\'agent', icon: '📄', action: function () { agentTask('logs', ids); } });
      items.push({ label: 'Redémarrer…', icon: '⏻', action: function () { agentTask('reboot', ids); } });
      items.push({ label: 'Éteindre…', icon: '⏼', danger: true, action: function () { agentTask('shutdown', ids); } });
      items.push('-');
      items.push({ label: 'Ajouter au groupe', icon: '＋', sub: groupTargets(cur.id, function (t) { addTo(t, ids, false); }) });
      if (isLocal(cur)) {
        items.push({ label: 'Déplacer vers', icon: '➜', sub: groupTargets(cur.id, function (t) { addTo(t, ids, true); }) });
        var manual = ids.some(function (i) { var m = state.members.find(function (x) { return x.id === i; }); return m && m.manual; });
        items.push({ label: 'Retirer de « ' + cur.name + ' »', icon: '✕', hint: 'Suppr', danger: true, disabled: !manual, action: function () { removeFromCurrent(ids); } });
      }
      items.push('-');
    }
    if (one) {
      items.push({ label: 'Copier le nom', icon: '⧉', action: function () { copy(one.host); } });
      if (one.ip) items.push({ label: 'Copier l\'adresse IP', icon: '⧉', action: function () { copy(one.ip); } });
    } else {
      items.push({ label: 'Copier les noms', icon: '⧉', action: function () {
        copy(state.members.filter(function (m) { return state.sel.has(m.id); }).map(function (m) { return m.host; }).join('\n'));
      } });
    }
    showMenu(e, items);
  }

  function groupMenu(e, n) {
    var items = [];
    if (n.id === 'none') return;
    items.push({ label: 'Afficher les postes', icon: '☰', action: function () { select(n.id); } });
    items.push({ label: 'Ouvrir le groupe', icon: '↗', action: function () { location.href = U.group + '&id=' + n.id; } });
    items.push({ label: 'Logiciels du groupe', icon: '⬢', action: function () { location.href = U.group + '&id=' + n.id + '#software'; } });
    if (CAN_EDIT) {
      items.push({ label: 'Actions sur le groupe…', icon: '⚙', action: function () { location.href = U.group + '&id=' + n.id + '#actions'; } });
      items.push({ label: 'Rafraîchir l\'inventaire de tout le groupe', icon: '↻', action: function () {
        api({ act: 'members', gid: n.id }).then(function (d) { agentTask('inventory', (d.members || []).map(function (m) { return m.id; })); });
      } });
      items.push('-');
      if (isLocal(n)) {
        items.push({ label: 'Nouveau sous-groupe…', icon: '📁', action: function () { newGroup(n.id); } });
        if (n.kind === 'manual') items.push({ label: 'Rendre dynamique (règles)…', icon: '⚡', action: function () { location.href = U.group + '&id=' + n.id + '#rules'; } });
        if (n.parent) items.push({ label: 'Remonter au premier niveau', icon: '⤴', action: function () { post({ act: 'reparent', gid: n.id, parent: 0 }).then(loadTree); } });
      }
      if (n.kind !== 'all') {
        items.push({ label: 'Renommer…', icon: '✎', hint: 'F2', action: function () { renameGroup(n); } });
        items.push({ label: 'Supprimer…', icon: '🗑', danger: true, action: function () { deleteGroup(n); } });
      }
    }
    showMenu(e, items);
  }

  // ------------------------------------------------------------------ glisser-déposer
  function dropAllowed(row) {
    if (!drag) return false;
    var kind = row.dataset.kind, gid = row.dataset.gid;
    if (row.dataset.dropRoot) return drag.type === 'group';
    if (drag.type === 'agents') {
      if (gid === 'none') return isLocal(currentNode());
      return kind && kind !== 'all' && String(gid) !== String(state.current);
    }
    if (drag.type === 'group') {
      var target = state.byId[gid];
      return isLocal(target) && target.id !== drag.gid && descendants(drag.gid).indexOf(target.id) < 0;
    }
    return false;
  }

  function ghost(text) {
    var g = document.createElement('div');
    g.className = 'drag-ghost'; g.textContent = text;
    document.body.appendChild(g);
    setTimeout(function () { g.remove(); }, 0);
    return g;
  }

  var tb = $('members').querySelector('tbody');
  tb.addEventListener('click', function (e) { var tr = e.target.closest('tr'); if (tr) rowClick(e, +tr.dataset.id); });
  tb.addEventListener('dblclick', function (e) { var tr = e.target.closest('tr'); if (tr) location.href = U.agent + '&id=' + tr.dataset.id; });
  tb.addEventListener('contextmenu', function (e) { var tr = e.target.closest('tr'); if (tr) memberMenu(e, +tr.dataset.id); });
  tb.addEventListener('dragstart', function (e) {
    var tr = e.target.closest('tr');
    if (!tr) return;
    var id = +tr.dataset.id;
    if (!state.sel.has(id)) { state.sel.clear(); state.sel.add(id); updateSel(); }
    drag = { type: 'agents', ids: Array.from(state.sel) };
    e.dataTransfer.effectAllowed = 'copyMove';
    e.dataTransfer.setData('text/plain', drag.ids.join(','));
    var n = drag.ids.length, m = state.members.find(function (x) { return x.id === id; });
    e.dataTransfer.setDragImage(ghost(n > 1 ? '🖥 ' + n + ' postes' : '🖥 ' + (m ? m.host : '')), 10, 10);
    document.body.classList.add('dragging');
  });

  var tree = $('tree');
  tree.addEventListener('click', function (e) {
    var row = e.target.closest('.tn-row');
    if (row && row.dataset.gid) select(row.dataset.gid === 'none' ? 'none' : +row.dataset.gid);
  });
  tree.addEventListener('contextmenu', function (e) {
    var row = e.target.closest('.tn-row');
    if (row && row.dataset.gid) {
      var n = row.dataset.gid === 'none' ? null : state.byId[row.dataset.gid];
      if (n) groupMenu(e, n); else e.preventDefault();
    } else if (CAN_EDIT) {
      showMenu(e, [{ label: 'Nouveau groupe…', icon: '📁', action: function () { newGroup(0); } }]);
    }
  });
  tree.addEventListener('dragstart', function (e) {
    var row = e.target.closest('.tn-row');
    if (!row || !row.dataset.gid) return;
    drag = { type: 'group', gid: +row.dataset.gid };
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', 'groupe ' + row.dataset.gid);
    e.dataTransfer.setDragImage(ghost('📁 ' + state.byId[drag.gid].name), 10, 10);
    document.body.classList.add('dragging');
  });
  tree.addEventListener('dragover', function (e) {
    var row = e.target.closest('.tn-row, .tsec-h');
    document.querySelectorAll('.drop-ok').forEach(function (x) { if (x !== row) x.classList.remove('drop-ok'); });
    if (!row || !dropAllowed(row)) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = drag.type === 'agents' && (e.ctrlKey || e.metaKey || !isLocal(currentNode())) ? 'copy' : 'move';
    row.classList.add('drop-ok');
    // ouverture automatique d'un groupe replié survolé
    var caret = row.querySelector('.tn-caret');
    if (caret && caret.textContent === '▸' && !row._t) row._t = setTimeout(function () { row._t = null; if (row.classList.contains('drop-ok')) caret.click(); }, 700);
  });
  tree.addEventListener('dragleave', function (e) {
    var row = e.target.closest('.tn-row, .tsec-h');
    if (row && !row.contains(e.relatedTarget)) row.classList.remove('drop-ok');
  });
  tree.addEventListener('drop', function (e) {
    var row = e.target.closest('.tn-row, .tsec-h');
    if (!row || !dropAllowed(row)) return;
    e.preventDefault();
    row.classList.remove('drop-ok');
    var d = drag; drag = null;
    if (d.type === 'group') {
      post({ act: 'reparent', gid: d.gid, parent: row.dataset.dropRoot ? 0 : +row.dataset.gid }).then(function () {
        if (!row.dataset.dropRoot) { open.add('g' + row.dataset.gid); open.delete('c:g' + row.dataset.gid); saveOpen(); }
        return loadTree();
      });
      return;
    }
    if (row.dataset.gid === 'none') { removeFromCurrent(d.ids); return; }
    var target = state.byId[row.dataset.gid];
    addTo(target, d.ids, isLocal(currentNode()) && !(e.ctrlKey || e.metaKey));
  });
  document.addEventListener('dragend', function () {
    drag = null; document.body.classList.remove('dragging');
    document.querySelectorAll('.drop-ok').forEach(function (x) { x.classList.remove('drop-ok'); });
  });

  // ------------------------------------------------------------------ divers
  $('check-all').addEventListener('change', function (e) {
    state.sel.clear();
    if (e.target.checked) filtered().forEach(function (m) { state.sel.add(m.id); });
    updateSel();
  });
  document.querySelectorAll('#members th[data-k]').forEach(function (th) {
    th.addEventListener('click', function () {
      if (state.sort === th.dataset.k) state.dir = -state.dir; else { state.sort = th.dataset.k; state.dir = 1; }
      renderMembers();
    });
  });
  $('member-filter').addEventListener('input', function (e) { state.filter2 = e.target.value.toLowerCase(); renderMembers(); });
  $('tree-filter').addEventListener('input', function (e) { state.filter = e.target.value.toLowerCase(); renderTree(); });
  var btnNew = $('btn-new');
  if (btnNew) btnNew.addEventListener('click', function () { var c = currentNode(); newGroup(isLocal(c) ? c.id : 0); });
  document.addEventListener('keydown', function (e) {
    if ($('modal').style.display !== 'none' || /INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)) return;
    if (e.key === 'Delete' && state.sel.size && CAN_EDIT) removeFromCurrent(Array.from(state.sel));
    if (e.key === 'F2') { var c = currentNode(); if (c && c.kind !== 'all' && c.id !== 'none' && CAN_EDIT) { e.preventDefault(); renameGroup(c); } }
    if ((e.ctrlKey || e.metaKey) && e.key === 'a' && document.activeElement === document.body) {
      e.preventDefault(); filtered().forEach(function (m) { state.sel.add(m.id); }); updateSel();
    }
  });

  loadTree();
})();

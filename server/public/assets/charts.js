/* SPDX-License-Identifier: AGPL-3.0-or-later
   SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie */
// OpenVigie — graphiques de supervision (SVG, sans dépendance)
// Lignes 2 px, grille discrète, réticule + infobulle au survol, légende dès 2 séries,
// étiquette directe de la dernière valeur, coupure de la courbe pendant les absences.
(function () {
  'use strict';
  var NS = 'http://www.w3.org/2000/svg';
  var GRID = '#e1e0d9', AXIS = '#c3c2b7', MUTED = '#6b7488', INK = '#1d2433';

  function el(tag, attrs, parent) {
    var e = document.createElementNS(NS, tag);
    for (var k in attrs) e.setAttribute(k, attrs[k]);
    if (parent) parent.appendChild(e);
    return e;
  }

  function niceMax(v) {
    if (v <= 0) return 1;
    var p = Math.pow(10, Math.floor(Math.log10(v))), n = v / p;
    return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 2.5 ? 2.5 : n <= 5 ? 5 : 10) * p;
  }

  var MONTHS = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
  function fmtTick(ts, step) {
    var d = new Date(ts * 1000), p = function (n) { return (n < 10 ? '0' : '') + n; };
    if (step >= 2592000) return MONTHS[d.getMonth()] + (d.getMonth() === 0 ? ' ' + d.getFullYear() : '');
    if (step >= 86400) return p(d.getDate()) + '/' + p(d.getMonth() + 1);
    if (d.getHours() === 0 && d.getMinutes() === 0) return p(d.getDate()) + '/' + p(d.getMonth() + 1);
    return p(d.getHours()) + ':' + p(d.getMinutes());
  }
  function fmtTime(ts, span) {
    var d = new Date(ts * 1000), p = function (n) { return (n < 10 ? '0' : '') + n; };
    var hm = p(d.getHours()) + ':' + p(d.getMinutes());
    return p(d.getDate()) + '/' + p(d.getMonth() + 1) + (span > 86400 * 300 ? '/' + d.getFullYear() : '') + ' ' + hm;
  }

  /**
   * opts : { series: [{name, color, points: [[ts, v|null], …]}], format: fn(v), max: nombre fixe (ex. 100),
   *          from, to, gap: secondes au-delà desquelles la courbe est interrompue }
   */
  function LineChart(container, opts) {
    container.innerHTML = '';
    container.classList.add('lc');
    var W = container.clientWidth || 600, H = opts.height || 190;
    var m = { l: 58, r: 64, t: 10, b: 24 };
    var fmt = opts.format || function (v) { return Math.round(v); };
    var series = opts.series.filter(function (s) { return s.points.length; });

    if (opts.series.length > 1) {
      var lg = document.createElement('div');
      lg.className = 'lc-legend';
      opts.series.forEach(function (s) {
        var i = document.createElement('span');
        i.innerHTML = (s.dash ? '<i class="dash" style="border-color:' + s.color + '"></i>' : '<i style="background:' + s.color + '"></i>') + s.name;
        lg.appendChild(i);
      });
      container.appendChild(lg);
    }
    var svg = el('svg', { width: W, height: H, viewBox: '0 0 ' + W + ' ' + H, role: 'img' }, container);
    if (!series.length) {
      var t = el('text', { x: W / 2, y: H / 2, 'text-anchor': 'middle', fill: MUTED, 'font-size': 13 }, svg);
      t.textContent = 'Aucune mesure sur cette période';
      return;
    }
    var from = opts.from, to = opts.to, span = Math.max(1, to - from);
    var vmax = 0;
    series.forEach(function (s) { s.points.forEach(function (p) { if (p[1] != null && p[1] > vmax) vmax = p[1]; }); });
    var ymax = opts.max || niceMax(vmax * 1.1);
    var x = function (ts) { return m.l + (ts - from) / span * (W - m.l - m.r); };
    var y = function (v) { return H - m.b - Math.min(v, ymax) / ymax * (H - m.t - m.b); };

    // grille + axe Y
    for (var i = 0; i <= 4; i++) {
      var v = ymax * i / 4, yy = y(v);
      el('line', { x1: m.l, x2: W - m.r, y1: yy, y2: yy, stroke: i ? GRID : AXIS, 'stroke-width': 1 }, svg);
      var lab = el('text', { x: m.l - 8, y: yy + 4, 'text-anchor': 'end', fill: MUTED, 'font-size': 11 }, svg);
      lab.textContent = fmt(v);
    }
    // périodes d'alerte (hors ligne, disque plein…) en arrière-plan
    (opts.bands || []).forEach(function (b) {
      var x1 = Math.max(m.l, x(b.from)), x2 = Math.min(W - m.r, x(b.to));
      if (x2 - x1 < 1) x2 = x1 + 2;
      var r = el('rect', { x: x1, y: m.t, width: x2 - x1, height: H - m.t - m.b, fill: '#d43c3c', opacity: 0.08 }, svg);
      var t = el('title', {}, r); t.textContent = b.label;
    });
        // axe X : repères « ronds » (heure, jour, semaine, mois) espacés d'au moins 90 px
    var steps = [300, 900, 1800, 3600, 7200, 10800, 21600, 43200, 86400, 172800, 604800, 1209600, 2592000, 7776000];
    var maxTicks = Math.max(2, Math.floor((W - m.l - m.r) / 90)), step = steps[steps.length - 1];
    for (var si = 0; si < steps.length; si++) if (span / steps[si] <= maxTicks) { step = steps[si]; break; }
    var tz = new Date().getTimezoneOffset() * 60;
    var first = Math.ceil((from - tz) / step) * step + tz;
    if (step >= 2592000) { var d0 = new Date(from * 1000); d0 = new Date(d0.getFullYear(), d0.getMonth() + 1, 1); first = d0.getTime() / 1000; }
    for (var ts = first; ts <= to; ) {
      var tx = el('text', { x: x(ts), y: H - 6, 'text-anchor': 'middle', fill: MUTED, 'font-size': 11 }, svg);
      tx.textContent = fmtTick(ts, step);
      el('line', { x1: x(ts), x2: x(ts), y1: H - m.b, y2: H - m.b + 4, stroke: AXIS }, svg);
      if (step >= 2592000) { var dn = new Date(ts * 1000); dn.setMonth(dn.getMonth() + (step >= 7776000 ? 3 : 1)); ts = dn.getTime() / 1000; }
      else ts += step;
    }
    // courbes (interrompues si trou > gap)
    var gap = opts.gap || 300;
    series.forEach(function (s) {
      // segments continus (coupés pendant les absences du poste)
      var segs = [], cur = null, prev = null;
      s.points.forEach(function (p) {
        if (p[1] == null) { prev = null; return; }
        if (prev === null || p[0] - prev > gap) { cur = []; segs.push(cur); }
        cur.push([x(p[0]), y(p[1])]);
        prev = p[0];
      });
      var d = '', area = '', y0 = y(0).toFixed(1);
      segs.forEach(function (sg) {
        var line = sg.map(function (q, i) { return (i ? 'L' : 'M') + q[0].toFixed(1) + ' ' + q[1].toFixed(1); }).join('');
        d += line;
        area += 'M' + sg[0][0].toFixed(1) + ' ' + y0 + line.replace(/^M/, 'L') + 'L' + sg[sg.length - 1][0].toFixed(1) + ' ' + y0 + 'Z';
      });
      if (s.area || series.length === 1) el('path', { d: area, fill: s.color, opacity: 0.08, stroke: 'none' }, svg);
      var attrs = { d: d, fill: 'none', stroke: s.color, 'stroke-width': s.width || 2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' };
      if (s.dash) { attrs['stroke-dasharray'] = '4 4'; attrs.opacity = 0.75; }
      el('path', attrs, svg);
      // dernière valeur : point + étiquette directe
      var last = null;
      for (var k = s.points.length - 1; k >= 0; k--) if (s.points[k][1] != null) { last = s.points[k]; break; }
      if (last && !s.dash) {
        el('circle', { cx: x(last[0]), cy: y(last[1]), r: 4, fill: s.color, stroke: '#fff', 'stroke-width': 2 }, svg);
        s._lastY = y(last[1]);
        s._lastLabel = fmt(last[1]);
      }
    });
    // étiquettes de fin, décalées si elles se chevauchent
    var labs = series.filter(function (s) { return s._lastLabel !== undefined; }).sort(function (a, b) { return a._lastY - b._lastY; });
    var lastY = -1e9;
    labs.forEach(function (s) {
      var ly = Math.max(s._lastY + 4, lastY + 14);
      lastY = ly;
      var t = el('text', { x: W - m.r + 8, y: ly, fill: INK, 'font-size': 11.5, 'font-weight': 600 }, svg);
      t.textContent = s._lastLabel;
    });

    // survol : réticule + infobulle
    var cross = el('line', { y1: m.t, y2: H - m.b, stroke: AXIS, 'stroke-width': 1, visibility: 'hidden' }, svg);
    var dots = series.map(function (s) { return el('circle', { r: 4, fill: s.color, stroke: '#fff', 'stroke-width': 2, visibility: 'hidden' }, svg); });
    var tip = document.createElement('div');
    tip.className = 'lc-tip';
    container.appendChild(tip);
    var hit = el('rect', { x: m.l, y: m.t, width: W - m.l - m.r, height: H - m.t - m.b, fill: 'transparent' }, svg);
    function nearest(pts, ts) {
      var lo = 0, hi = pts.length - 1;
      while (hi - lo > 1) { var mid = (lo + hi) >> 1; if (pts[mid][0] < ts) lo = mid; else hi = mid; }
      return Math.abs(pts[lo][0] - ts) < Math.abs(pts[hi][0] - ts) ? pts[lo] : pts[hi];
    }
    hit.addEventListener('mousemove', function (ev) {
      var r = svg.getBoundingClientRect(), px = ev.clientX - r.left;
      var ts = from + (px - m.l) / (W - m.l - m.r) * span, html = '', anchor = null;
      series.forEach(function (s, i) {
        var p = nearest(s.points, ts);
        if (!p || p[1] == null || Math.abs(p[0] - ts) > gap) { dots[i].setAttribute('visibility', 'hidden'); return; }
        anchor = anchor || p;
        dots[i].setAttribute('cx', x(p[0])); dots[i].setAttribute('cy', y(p[1])); dots[i].setAttribute('visibility', 'visible');
        html += '<div><i style="background:' + s.color + '"></i>' + s.name + ' <b>' + (s.detail ? s.detail(p) : fmt(p[1])) + '</b></div>';
      });
      if (!anchor) { tip.style.display = 'none'; cross.setAttribute('visibility', 'hidden'); return; }
      cross.setAttribute('x1', x(anchor[0])); cross.setAttribute('x2', x(anchor[0])); cross.setAttribute('visibility', 'visible');
      var bl = (opts.bands || []).filter(function (b) { return anchor[0] >= b.from && anchor[0] <= b.to; })
        .map(function (b) { return '<div class="lc-tip-alert">⚠ ' + String(b.label).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }) + '</div>'; }).join('');
      tip.innerHTML = '<div class="lc-tip-t">' + fmtTime(anchor[0], 2 * 86400) + '</div>' + html + bl;
      tip.style.display = 'block';
      var left = x(anchor[0]) + 14;
      if (left + tip.offsetWidth > W) left = x(anchor[0]) - tip.offsetWidth - 14;
      tip.style.left = left + 'px';
      tip.style.top = (m.t + 4) + 'px';
    });
    // zoom : glisser sur le graphique pour sélectionner une période
    if (opts.onZoom) {
      var brush = el('rect', { y: m.t, height: H - m.t - m.b, fill: '#3b6cf6', opacity: 0.12, visibility: 'hidden' }, svg);
      var startX = null;
      svg.style.cursor = 'crosshair';
      hit.addEventListener('mousedown', function (ev) {
        ev.preventDefault();
        startX = ev.clientX - svg.getBoundingClientRect().left;
      });
      window.addEventListener('mousemove', function (ev) {
        if (startX === null) return;
        var cx = Math.max(m.l, Math.min(W - m.r, ev.clientX - svg.getBoundingClientRect().left));
        brush.setAttribute('x', Math.min(startX, cx)); brush.setAttribute('width', Math.abs(cx - startX)); brush.setAttribute('visibility', 'visible');
      });
      window.addEventListener('mouseup', function (ev) {
        if (startX === null) return;
        var cx = Math.max(m.l, Math.min(W - m.r, ev.clientX - svg.getBoundingClientRect().left));
        var a = Math.min(startX, cx), b2 = Math.max(startX, cx);
        startX = null; brush.setAttribute('visibility', 'hidden');
        if (b2 - a < 8) return;
        var inv = function (px) { return Math.round(from + (px - m.l) / (W - m.l - m.r) * span); };
        opts.onZoom(inv(a), inv(b2));
      });
      // le rectangle de sélection ne doit pas capter la souris
      brush.style.pointerEvents = 'none';
      hit.parentNode.appendChild(hit);
    }
    hit.addEventListener('mouseleave', function () {
      tip.style.display = 'none'; cross.setAttribute('visibility', 'hidden');
      dots.forEach(function (d) { d.setAttribute('visibility', 'hidden'); });
    });
  }

  window.ParcCharts = {
    LineChart: LineChart,
    pct: function (v) { return Math.round(v) + ' %'; },
    bytes: function (v) {
      var u = ['o', 'Ko', 'Mo', 'Go', 'To'], i = 0;
      while (v >= 1024 && i < u.length - 1) { v /= 1024; i++; }
      return (v < 10 && i ? v.toFixed(1) : Math.round(v)) + ' ' + u[i];
    },
    rate: function (bps) {
      var b = bps * 8, u = [[1e9, 'Gb/s'], [1e6, 'Mb/s'], [1e3, 'kb/s']];
      for (var i = 0; i < u.length; i++) if (b >= u[i][0]) { var n = b / u[i][0]; return (n < 10 ? n.toFixed(1) : Math.round(n)) + ' ' + u[i][1]; }
      return Math.round(b) + ' b/s';
    }
  };
})();

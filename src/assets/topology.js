/* vmnetworks - onglet « Topologie » : vue graphique des réseaux, VM, conteneurs et routeurs */
(function () {
  'use strict';
  const V = window.VMNet;
  if (!V) return;
  const h = V.h;
  const NS = 'http://www.w3.org/2000/svg';

  function s(tag, attrs, ...children) {
    const e = document.createElementNS(NS, tag);
    if (attrs) for (const [k, v] of Object.entries(attrs)) if (v !== null && v !== undefined && v !== false) e.setAttribute(k, v);
    for (const c of children.flat()) {
      if (c === null || c === undefined || c === false) continue;
      e.appendChild(c instanceof Node ? c : document.createTextNode(String(c)));
    }
    return e;
  }

  const SIZE = { net: [220, 58], br: [190, 52], uplink: [200, 52], vm: [168, 50], ct: [168, 50], rt: [176, 50], px: [176, 50] };
  const ROWS = [
    ['top', n => n.kind === 'uplink' || n.kind === 'br', 56],
    ['rt', n => n.kind === 'rt' || n.kind === 'px', 168],
    ['net', n => n.kind === 'net', 292],
    ['vm', n => n.kind === 'vm', 432],
    ['ct', n => n.kind === 'ct', 560]
  ];

  let root, canvas, svg, gEdges, gNodes, gTemp, panel, idleToggle;
  let nodes = new Map();
  let edges = [];
  let selected = null;
  let showIdle = false;
  let W = 0, H = 600;
  let labelBoxes = [];
  let gesture = null;
  let saveTimer = null;
  let lastState = null;

  /* ---------------- Construction du graphe ---------------- */

  function buildGraph(st) {
    const prev = new Map([...nodes].map(([id, n]) => [id, { x: n.x, y: n.y }]));
    const saved = st.layout || {};
    nodes = new Map();
    edges = [];
    const add = (id, kind, obj) => {
      const [w, hh] = SIZE[kind];
      const p = prev.get(id) || saved[id] || null;
      nodes.set(id, { id, kind, obj, w, h: hh, x: p ? +p.x : null, y: p ? +p.y : null });
    };
    const upBridge = (st.bridges || []).find(b => b.uplink);
    if (!upBridge && st.uplink && st.uplink.dev) add('uplink', 'uplink', st.uplink);
    (st.bridges || []).forEach(b => add(b.id, 'br', b));
    (st.networks || []).forEach(n => add(n.id, 'net', n));
    (st.routers || []).forEach(r => add(r.id, 'rt', r));
    const rules = (st.proxy && st.proxy.rules) || [];
    if (rules.length) add('px', 'px', st.proxy);
    const published = new Set(rules.filter(r => r.enabled).map(r => r.target));
    (st.vms || []).forEach(v => add(v.id, 'vm', v));
    (st.containers || []).filter(c => showIdle || c.links.length || published.has(c.id)).forEach(c => add(c.id, 'ct', c));
    const upId = upBridge ? upBridge.id : 'uplink';

    (st.networks || []).forEach(n => {
      if ((n.mode === 'nat' || n.mode === 'route' || n.mode === 'lan') && nodes.has(upId))
        edges.push({ id: 'e:up:' + n.id, from: n.id, to: upId, kind: 'uplink', label: n.mode === 'nat' ? 'NAT' : n.mode === 'lan' ? 'réseau local' : 'routé' });
    });
    (st.routers || []).forEach(r => {
      if (r.nat && r.links.length && nodes.has(upId)) edges.push({ id: 'e:up:' + r.id, from: r.id, to: upId, kind: 'uplink', label: 'NAT' });
      r.links.forEach(l => {
        if (nodes.has(l.target)) edges.push({ id: 'e:rt:' + r.id + '>' + l.target, from: r.id, to: l.target, kind: 'rt', label: l.ip, broken: !l.connected, data: { rt: r, link: l } });
      });
    });
    (st.vms || []).forEach(vm => vm.ifaces.forEach(i => {
      // Wi-Fi direct : la VM est reliée à la sortie Wi-Fi d'Unraid.
      const to = i.target && i.target.startsWith('wifi:') ? 'uplink' : i.target;
      if (to && nodes.has(to))
        edges.push({ id: 'e:vm:' + vm.id + '>' + i.mac, from: vm.id, to, kind: 'vm',
                     label: (i.ip || (i.pending === 'add' ? 'au redémarrage' : (to === 'uplink' ? 'IP à indiquer' : ''))) + (to === 'uplink' ? ' · Wi-Fi direct' : ''),
                     off: vm.state !== 'running', pending: !!i.pending, data: { vm, iface: i } });
        // Carte qui changera de réseau au prochain démarrage : lien en pointillés vers le futur réseau.
        if (i.pending === 'move' && i.next_target && nodes.has(i.next_target) && i.next_target !== i.target)
          edges.push({ id: 'e:vmnext:' + vm.id + '>' + i.mac, from: vm.id, to: i.next_target, kind: 'vm', label: 'au redémarrage', pending: true, data: { vm, iface: i } });
    }));
    (st.containers || []).forEach(c => c.links.forEach(l => {
      if (nodes.has(c.id) && nodes.has(l.target))
        edges.push({ id: 'e:ct:' + c.id + '>' + l.target, from: c.id, to: l.target, kind: 'ct', label: l.ip || '', broken: !l.connected, data: { ct: c, link: l } });
    }));
    rules.forEach(r => {
      if (r.target !== 'ip' && nodes.has(r.target))
        edges.push({ id: 'e:px:' + r.id, from: 'px', to: r.target, kind: 'px', label: ':' + r.listen + (r.type === 'http' && r.path !== '/' ? r.path : ''),
                     broken: r.status === 'error', off: r.status === 'off', data: { rule: r } });
    });
    if (selected && !(selected.type === 'node' ? nodes.has(selected.id) : edges.some(e => e.id === selected.id))) selected = null;
  }

  /* ---------------- Disposition ---------------- */

  function layout(force) {
    const pad = 24;
    const targetsOf = id => edges.filter(e => e.from === id).map(e => nodes.get(e.to)).filter(n => n && n.x !== null);
    const bary = n => { const t = targetsOf(n.id); return t.length ? t.reduce((a, b) => a + b.x, 0) / t.length : W / 2; };
    // Rien n'est encore placé (première visite) : disposition complète.
    if (![...nodes.values()].some(n => n.x !== null && n.y !== null)) force = true;
    let shift = 0;
    ROWS.forEach(([name, pred, baseY], r) => {
      const all = [...nodes.values()].filter(pred);
      const todo = force ? all : all.filter(n => n.x === null || n.y === null);
      if (!todo.length) return;
      if (name === 'vm' || name === 'ct' || name === 'rt') todo.sort((a, b) => bary(a) - bary(b));
      const cell = todo[0].w + 22;
      const perLine = Math.max(1, Math.floor((W - 2 * pad) / cell));
      if (force) {
        const lines = Math.ceil(todo.length / perLine);
        todo.forEach((n, i) => {
          const line = Math.floor(i / perLine), idx = i % perLine;
          const count = Math.min(perLine, todo.length - line * perLine);
          n.x = pad + (W - 2 * pad) * (idx + 0.5) / count;
          n.y = baseY + shift + line * (n.h + 24);
        });
        shift += (lines - 1) * (todo[0].h + 24);
      } else {
        // Place les nouveaux éléments dans les trous de leur rangée.
        const fixed = all.filter(n => n.x !== null && n.y !== null);
        const before = fixed.length ? Math.max(...fixed.map(n => n.y)) : baseY + shift;
        todo.forEach(n => {
          let line = 0;
          for (;;) {
            const y = baseY + shift + line * (n.h + 24);
            const want = bary(n);
            const cands = [];
            for (let x = pad + n.w / 2; x <= W - pad - n.w / 2; x += cell / 2) cands.push(x);
            cands.sort((a, b) => Math.abs(a - want) - Math.abs(b - want));
            const free = cands.find(x => !fixed.some(o => Math.abs(o.x - x) < (o.w + n.w) / 2 + 12 && Math.abs(o.y - y) < (o.h + n.h) / 2 + 10));
            if (free !== undefined) { n.x = free; n.y = y; fixed.push(n); break; }
            line++;
            if (line > 30) { n.x = W / 2; n.y = y; break; }
          }
        });
        // La rangée s'est agrandie : on descend d'autant les rangées suivantes déjà placées.
        const grow = Math.max(...todo.map(n => n.y)) - before;
        if (grow > 0) {
          const later = ROWS.slice(r + 1).map(row => row[1]);
          nodes.forEach(o => { if (o.y !== null && !todo.includes(o) && later.some(p => p(o))) o.y += grow; });
          shift += grow;
        }
      }
    });
  }

  function overlapping() {
    const list = [...nodes.values()].filter(n => n.x !== null && n.y !== null);
    for (let i = 0; i < list.length; i++) for (let j = i + 1; j < list.length; j++) {
      const p = list[i], q = list[j];
      if (Math.abs(p.x - q.x) < (p.w + q.w) / 2 + 6 && Math.abs(p.y - q.y) < (p.h + q.h) / 2 + 6) return true;
    }
    return false;
  }

  /* ---------------- Dessin ---------------- */

  function fit(text, w, px) {
    text = String(text || '');
    const max = Math.max(4, Math.floor(w / (px || 7)));
    return text.length > max ? text.slice(0, max - 1) + '…' : text;
  }

  function icon(kind) {
    const g = s('g', { class: 'vn-icon', transform: 'translate(12,13)' });
    if (kind === 'vm') {
      g.append(s('rect', { x: 0, y: 2, width: 22, height: 15, rx: 2 }), s('path', { d: 'M7 21h8M11 17v4' }));
    } else if (kind === 'ct') {
      g.append(s('path', { d: 'M11 1l10 5v11l-10 5-10-5V6z M1 6l10 5 10-5 M11 11v11' }));
    } else if (kind === 'rt') {
      g.append(s('circle', { cx: 11, cy: 11, r: 10 }), s('path', { d: 'M5 8h10l-3-3 M17 14H7l3 3' }));
    } else if (kind === 'net') {
      g.append(s('path', { d: 'M1 11h20 M4 11V5 M11 11V5 M18 11V5 M4 11v6 M11 11v6 M18 11v6' }), s('circle', { cx: 4, cy: 4, r: 2 }), s('circle', { cx: 11, cy: 4, r: 2 }), s('circle', { cx: 18, cy: 4, r: 2 }));
    } else if (kind === 'px') {
      g.append(s('circle', { cx: 11, cy: 11, r: 10 }), s('ellipse', { cx: 11, cy: 11, rx: 4.5, ry: 10 }), s('path', { d: 'M1 11h20 M3 6h16 M3 16h16' }));
    } else if (kind === 'br') {
      g.append(s('rect', { x: 3, y: 4, width: 16, height: 12, rx: 2 }), s('path', { d: 'M7 16v4 M11 16v4 M15 16v4 M7 8h8' }));
    } else {
      g.append(s('path', { d: 'M6 18h11a5 5 0 0 0 0-10 7 7 0 0 0-13 2 4 4 0 0 0 2 8z' }));
    }
    return g;
  }

  function nodeText(n) {
    const o = n.obj;
    switch (n.kind) {
      case 'net': return [o.name, (o.subnet || 'sans adresse') + ' · ' + V.modeLabel(o.mode)];
      case 'br': return [o.name + (o.vlan !== null ? ' · VLAN ' + o.vlan : ''), (o.ip || 'sans adresse') + (o.link ? '' : ' · débranché')];
      case 'uplink': return ['LAN / Internet', (o.dev || '?') + (o.wifi ? ' (Wi-Fi)' : '') + (o.ip ? ' · ' + o.ip.split('/')[0] : '')];
      case 'vm': return [o.name, o.state === 'running' ? 'allumée' : 'éteinte'];
      case 'ct': {
        const ports = V.portsText(o, 3);
        return [o.name, (o.state === 'running' ? '' : o.state + ' · ') + (ports ? 'ports ' + ports : 'conteneur')];
      }
      case 'px': {
        const n = o.rules.length;
        return ['Frontends', n + (n > 1 ? ' règles' : ' règle') + (o.published.length ? ' · :' + o.published.join(' :') : ' · proxy ' + (o.state === 'absent' ? 'absent' : o.state))];
      }
      case 'rt': return [o.label, 'routeur' + (o.nat ? ' · NAT' : '') + (o.state === 'running' ? '' : ' · ' + o.state)];
    }
    return [n.id, ''];
  }

  function statusClass(n) {
    const o = n.obj;
    if (n.kind === 'net') return o.active ? 'vn-ok' : 'vn-down';
    if (n.kind === 'vm' || n.kind === 'ct' || n.kind === 'rt') return o.state === 'running' ? 'vn-ok' : 'vn-down';
    if (n.kind === 'px') return o.state === 'running' ? (o.rules.some(r => r.status === 'error') ? 'vn-warn' : 'vn-ok') : (o.rules.some(r => r.enabled) ? 'vn-down' : 'vn-ok');
    if (n.kind === 'br') return o.link ? 'vn-ok' : 'vn-warn';
    return 'vn-ok';
  }

  function drawNode(n) {
    const [title, sub] = nodeText(n);
    const g = s('g', {
      class: `vn-node vn-${n.kind}` + (n.kind === 'net' ? ' vn-mode-' + n.obj.mode : ''),
      'data-id': n.id, transform: `translate(${n.x - n.w / 2},${n.y - n.h / 2})`
    });
    g.append(
      s('title', null, title + (sub ? ' — ' + sub : '')),
      s('rect', { class: 'vn-box', width: n.w, height: n.h, rx: n.kind === 'net' ? 14 : 9 }),
      n.kind === 'net' ? s('rect', { class: 'vn-bar', x: 0, y: 0, width: 7, height: n.h, rx: 3 }) : null,
      icon(n.kind),
      s('text', { class: 'vn-title', x: 44, y: n.h / 2 - 3 }, fit(title, n.w - 64, 7.4)),
      s('text', { class: 'vn-sub', x: 44, y: n.h / 2 + 13 }, fit(sub, n.w - 54, 6.1)),
      s('circle', { class: 'vn-dot ' + statusClass(n), cx: n.w - 12, cy: 12, r: 4.5 })
    );
    if (n.kind === 'vm' || n.kind === 'ct' || n.kind === 'rt' || n.kind === 'px') {
      g.append(s('g', { class: 'vn-port', transform: `translate(${n.w},${n.h / 2})` },
        s('title', null, n.kind === 'px' ? 'Glisser vers une VM ou un conteneur pour créer un frontend' : 'Glisser vers un réseau pour relier'),
        s('circle', { r: 9 }), s('path', { d: 'M-4 0h8M0 -4v8' })));
    }
    return g;
  }

  function anchor(n, other, dx) {
    const dy = other.y - n.y;
    if (Math.abs(dy) < n.h / 2 + 8) {
      return { x: other.x > n.x ? n.x + n.w / 2 : n.x - n.w / 2, y: n.y, dir: 'h' };
    }
    let ax = n.x + (dx || 0);
    if (n.kind === 'net' || n.kind === 'br' || n.kind === 'uplink') ax = Math.max(n.x - n.w / 2 + 18, Math.min(n.x + n.w / 2 - 18, other.x));
    return { x: ax, y: dy > 0 ? n.y + n.h / 2 : n.y - n.h / 2, dir: 'v' };
  }

  function curve(a, b, t) {
    let c1, c2;
    if (a.dir === 'v' && b.dir === 'v') { const my = (a.y + b.y) / 2; c1 = [a.x, my]; c2 = [b.x, my]; }
    else { const mx = (a.x + b.x) / 2; c1 = [mx, a.y]; c2 = [mx, b.y]; }
    const d = `M${a.x},${a.y} C${c1[0]},${c1[1]} ${c2[0]},${c2[1]} ${b.x},${b.y}`;
    // Point de la courbe où poser l'étiquette (t = 0 au départ, 1 à l'arrivée).
    const u = 1 - t, k = [u * u * u, 3 * u * u * t, 3 * u * t * t, t * t * t];
    const mid = [k[0] * a.x + k[1] * c1[0] + k[2] * c2[0] + k[3] * b.x, k[0] * a.y + k[1] * c1[1] + k[2] * c2[1] + k[3] * b.y];
    return { d, mid };
  }

  function drawEdge(e) {
    const F = nodes.get(e.from), T = nodes.get(e.to);
    if (!F || !T || F.x === null || T.x === null) return;
    // Plusieurs liens partant d'une même VM : départs répartis sur la largeur.
    let dx = 0;
    if (F.kind === 'vm' || F.kind === 'ct' || F.kind === 'rt' || F.kind === 'px') {
      const sib = edges.filter(x => x.from === F.id && nodes.get(x.to)?.x != null).sort((a, b) => nodes.get(a.to).x - nodes.get(b.to).x);
      const k = sib.length, i = sib.indexOf(e);
      if (k > 1) dx = (i - (k - 1) / 2) * Math.min(26, (F.w - 50) / (k - 1));
    }
    const A = anchor(F, T, dx), B = anchor(T, F);
    const { d } = curve(A, B, 0.5);
    // L'IP d'une VM ou d'un conteneur s'affiche près d'elle ; celle d'un routeur, près du réseau.
    // On essaie plusieurs positions le long du lien pour ne chevaucher ni un élément ni une autre étiquette.
    const ts = e.kind === 'vm' || e.kind === 'ct' ? [0.1, 0.17, 0.24, 0.31, 0.38, 0.45, 0.52, 0.6]
      : e.kind === 'rt' || e.kind === 'px' ? [0.9, 0.83, 0.76, 0.69, 0.62, 0.55, 0.48] : [0.5, 0.42, 0.58, 0.34, 0.66];
    let mid = null;
    if (e.label) {
      const w = e.label.length * 6.2 + 10;
      const box = t => { const m = curve(A, B, t).mid; return { m, x1: m[0] - w / 2 - 2, x2: m[0] + w / 2 + 2, y1: m[1] - 11, y2: m[1] + 10 }; };
      const hits = b => labelBoxes.some(o => b.x1 < o.x2 && o.x1 < b.x2 && b.y1 < o.y2 && o.y1 < b.y2) ||
        [...nodes.values()].some(n => n.x !== null && b.x1 < n.x + n.w / 2 && n.x - n.w / 2 < b.x2 && b.y1 < n.y + n.h / 2 && n.y - n.h / 2 < b.y2);
      const best = ts.map(box).find(b => !hits(b)) || box(ts[0]);
      labelBoxes.push(best);
      mid = best.m;
    }
    const g = s('g', { class: `vn-edge vn-edge-${e.kind}` + (e.broken ? ' vn-broken' : '') + (e.off ? ' vn-off' : '') + (e.pending ? ' vn-pending' : ''), 'data-edge': e.id });
    g.append(s('path', { class: 'vn-hit', d }), s('path', { class: 'vn-line', d }));
    if (e.label) {
      const w = e.label.length * 6.2 + 10;
      g.append(s('rect', { class: 'vn-lbl-bg', x: mid[0] - w / 2, y: mid[1] - 9, width: w, height: 17, rx: 8 }),
        s('text', { class: 'vn-lbl', x: mid[0], y: mid[1] + 4, 'text-anchor': 'middle' }, e.label));
    }
    gEdges.appendChild(g);
  }

  function draw() {
    if (!svg || W <= 0) return;
    let maxY = 0;
    nodes.forEach(n => { if (n.y !== null) maxY = Math.max(maxY, n.y + n.h / 2); });
    H = Math.max(520, Math.ceil(maxY + 50));
    svg.setAttribute('viewBox', `0 0 ${W} ${H}`);
    svg.setAttribute('height', H);
    gEdges.replaceChildren();
    gNodes.replaceChildren();
    labelBoxes = [];
    edges.forEach(drawEdge);
    nodes.forEach(n => { if (n.x !== null) gNodes.appendChild(drawNode(n)); });
    applySelection();
  }

  function redrawEdges() {
    gEdges.replaceChildren();
    labelBoxes = [];
    edges.forEach(drawEdge);
    applySelection();
  }

  function applySelection() {
    svg.querySelectorAll('.vn-selected').forEach(el => el.classList.remove('vn-selected'));
    if (!selected) return;
    const el = selected.type === 'node'
      ? gNodes.querySelector(`[data-id="${CSS.escape(selected.id)}"]`)
      : gEdges.querySelector(`[data-edge="${CSS.escape(selected.id)}"]`);
    if (el) el.classList.add('vn-selected');
    if (selected.type === 'node') {
      edges.filter(e => e.from === selected.id || e.to === selected.id).forEach(e => {
        gEdges.querySelector(`[data-edge="${CSS.escape(e.id)}"]`)?.classList.add('vn-related');
      });
    }
  }

  /* ---------------- Interactions ---------------- */

  function toSvg(ev) {
    const pt = svg.createSVGPoint();
    pt.x = ev.clientX; pt.y = ev.clientY;
    const m = svg.getScreenCTM();
    return m ? pt.matrixTransform(m.inverse()) : { x: 0, y: 0 };
  }

  function canLink(src, tgt) {
    if (!src || !tgt || src.id === tgt.id) return false;
    // Frontends : du proxy vers une VM ou un conteneur (ou l'inverse)
    if (src.kind === 'px') return tgt.kind === 'vm' || tgt.kind === 'ct';
    if (tgt.kind === 'px') return src.kind === 'vm' || src.kind === 'ct';
    if (tgt.kind === 'net') return true;
    if (tgt.kind === 'br') return src.kind !== 'rt';
    // Wi-Fi direct : une VM vers la sortie Wi-Fi (comme « wlan0 » dans le formulaire d'Unraid).
    if (tgt.kind === 'uplink') { const w = (lastState && lastState.uplink || {}).wifi_direct; return src.kind === 'vm' && !!(w && w.available); }
    return false;
  }

  function nodeAt(ev) {
    const el = document.elementFromPoint(ev.clientX, ev.clientY);
    const g = el && el.closest ? el.closest('.vn-node') : null;
    return g ? nodes.get(g.dataset.id) : null;
  }

  function onDown(ev) {
    if (ev.button !== undefined && ev.button !== 0) return;
    const port = ev.target.closest('.vn-port');
    const nodeEl = ev.target.closest('.vn-node');
    const edgeEl = ev.target.closest('.vn-edge');
    const p = toSvg(ev);
    if (port && nodeEl) {
      const n = nodes.get(nodeEl.dataset.id);
      gesture = { type: 'link', src: n, start: p };
      gTemp.replaceChildren(s('path', { class: 'vn-temp', d: `M${n.x + n.w / 2},${n.y} L${p.x},${p.y}` }));
      svg.classList.add('vn-linking');
      nodes.forEach(o => { if (canLink(n, o)) gNodes.querySelector(`[data-id="${CSS.escape(o.id)}"]`)?.classList.add('vn-target'); });
      ev.preventDefault();
    } else if (nodeEl) {
      const n = nodes.get(nodeEl.dataset.id);
      gesture = { type: 'drag', n, start: p, ox: n.x, oy: n.y, moved: false, el: nodeEl };
      V.dragging = true;
      ev.preventDefault();
    } else if (edgeEl) {
      select({ type: 'edge', id: edgeEl.dataset.edge });
    } else {
      select(null);
    }
  }

  function onMove(ev) {
    if (!gesture) return;
    const p = toSvg(ev);
    if (gesture.type === 'drag') {
      const n = gesture.n;
      const dx = p.x - gesture.start.x, dy = p.y - gesture.start.y;
      if (Math.abs(dx) + Math.abs(dy) > 3) gesture.moved = true;
      n.x = Math.max(n.w / 2 + 2, Math.min(W - n.w / 2 - 2, gesture.ox + dx));
      n.y = Math.max(n.h / 2 + 2, gesture.oy + dy);
      gesture.el.setAttribute('transform', `translate(${n.x - n.w / 2},${n.y - n.h / 2})`);
      redrawEdges();
    } else if (gesture.type === 'link') {
      const n = gesture.src;
      const t = nodeAt(ev);
      gNodes.querySelectorAll('.vn-hover').forEach(el => el.classList.remove('vn-hover'));
      let end = p;
      if (t && canLink(n, t)) {
        gNodes.querySelector(`[data-id="${CSS.escape(t.id)}"]`)?.classList.add('vn-hover');
        end = { x: t.x, y: t.y };
      }
      const sx = n.x + n.w / 2, sy = n.y;
      gTemp.firstChild?.setAttribute('d', `M${sx},${sy} C${sx + 60},${sy} ${end.x},${(sy + end.y) / 2} ${end.x},${end.y}`);
    }
  }

  function onUp(ev) {
    if (!gesture) return;
    const g = gesture;
    gesture = null;
    if (g.type === 'drag') {
      V.dragging = false;
      if (!g.moved) select({ type: 'node', id: g.n.id });
      else { draw(); scheduleSave(); }
    } else if (g.type === 'link') {
      gTemp.replaceChildren();
      svg.classList.remove('vn-linking');
      gNodes.querySelectorAll('.vn-target, .vn-hover').forEach(el => el.classList.remove('vn-target', 'vn-hover'));
      const t = nodeAt(ev);
      if (t && canLink(g.src, t)) {
        if (g.src.kind === 'px') V.dlg.frontend(null, { target: t.id });
        else if (t.kind === 'px') V.dlg.frontend(null, { target: g.src.id });
        else V.dlg.link(g.src.id, t.id);
      } else if (t) {
        V.toast(g.src.kind === 'rt' ? 'Un routeur se relie à un réseau virtuel.' : g.src.kind === 'px' ? 'Relâchez sur une VM ou un conteneur.' : 'Relâchez sur un réseau ou un pont.', 'info');
      }
    }
  }

  function scheduleSave() {
    clearTimeout(saveTimer);
    saveTimer = setTimeout(() => {
      const lay = {};
      nodes.forEach((n, id) => { if (n.x !== null) lay[id] = { x: Math.round(n.x), y: Math.round(n.y) }; });
      if (V.state) V.state.layout = lay;
      V.api('save_layout', { layout: lay }).catch(e => V.toast(e.message, 'error'));
    }, 700);
  }

  function select(sel) {
    selected = sel;
    applySelection();
    renderPanel();
  }

  /* ---------------- Panneau latéral ---------------- */

  function btn(label, onclick, cls) { return h('button', { type: 'button', class: 'vmnet-btn vmnet-sm ' + (cls || ''), onclick }, label); }
  function kv(k, v) { return h('div', { class: 'vmnet-pkv' }, h('span', null, k), h('strong', null, v)); }

  function linkPicker(src) {
    const st = lastState;
    const opts = [h('option', { value: '' }, 'Relier à…')];
    (st.networks || []).filter(n => n.active && canLink(src, { kind: 'net', id: n.id })).forEach(n => opts.push(h('option', { value: n.id }, n.name)));
    if (src.kind !== 'rt') (st.bridges || []).forEach(b => opts.push(h('option', { value: b.id }, V.targetLabel(b.id) + (b.link ? '' : ' (sans câble)'))));
    const w = (st.uplink || {}).wifi_direct;
    if (src.kind === 'vm' && w && w.available) opts.push(h('option', { value: 'wifi:' + w.dev }, w.dev + ' (Wi-Fi direct)'));
    const sel = h('select', { class: 'vmnet-select-sm', onchange: () => { if (sel.value) { V.dlg.link(src.id, sel.value); sel.value = ''; } } }, opts);
    return h('div', { class: 'vmnet-pick' }, sel);
  }

  function netOf(target) { return (lastState.networks || []).find(n => n.id === target) || null; }

  function frontendLink(r) {
    return r.type === 'tcp' ? h('span', { class: 'vmnet-mono' }, r.url)
      : h('a', { href: r.url, target: '_blank', rel: 'noopener', class: 'vmnet-mono vmnet-a' }, r.url);
  }

  function frontendCard(r, full) {
    const st = r.status === 'ok' ? 'en ligne' : r.status === 'off' ? 'désactivé' : 'injoignable';
    return [
      full ? h('h4', { class: 'vmnet-h4' }, 'Frontend « ' + r.name + ' »') : h('strong', null, r.name),
      kv('Adresse', frontendLink(r)), kv('Vers', V.frontendTarget(r) + ':' + r.target_port + (r.resolved ? '  (' + r.resolved + ')' : '')),
      kv('État', st),
      r.error ? h('p', { class: 'vmnet-warn-box' }, r.error) : null,
      h('div', { class: 'vmnet-actions' }, btn('Modifier', () => V.dlg.frontend(r)),
        btn(r.enabled ? 'Désactiver' : 'Activer', () => V.act.toggleFrontend(r)), btn('Supprimer', () => V.act.deleteFrontend(r), 'vmnet-danger-text'))
    ].filter(Boolean);
  }

  function frontendsOf(targetId) {
    const p = lastState.proxy || {};
    if (!p.available) return [];
    const list = (p.rules || []).filter(r => r.target === targetId);
    return [h('h4', { class: 'vmnet-h4' }, 'Frontends'),
      ...list.map(r => h('div', { class: 'vmnet-card' }, h('div', { class: 'vmnet-pkv' }, h('span', null, r.name), frontendLink(r)),
        r.error ? h('p', { class: 'vmnet-warn-box' }, r.error) : null)),
      list.length ? null : h('p', { class: 'vmnet-muted' }, 'Pas encore publié sur le réseau local.'),
      h('div', { class: 'vmnet-actions' }, btn('+ Frontend', () => V.dlg.frontend(null, { target: targetId })))].filter(Boolean);
  }

  function renderPanel() {
    if (!panel) return;
    const st = lastState || {};
    if (!selected) {
      panel.replaceChildren(
        h('h4', { class: 'vmnet-h4' }, 'Mode d’emploi'),
        h('ul', { class: 'vmnet-help' },
          h('li', null, 'Glissez le ', h('span', { class: 'vmnet-plus' }, '+'), ' d’une VM, d’un conteneur ou d’un routeur jusqu’à un réseau pour les relier.'),
          h('li', null, 'Pour publier une application sur le réseau local, glissez le ', h('span', { class: 'vmnet-plus' }, '+'), ' d’une VM ou d’un conteneur jusqu’au nœud « Frontends » (bouton « + Frontend » s’il n’existe pas encore).'),
          h('li', null, 'Cliquez sur un élément ou sur un lien pour voir ses détails et les actions possibles.'),
          h('li', null, 'Déplacez les éléments à la souris : la disposition est mémorisée.')),
        h('h4', { class: 'vmnet-h4' }, 'Légende'),
        h('div', { class: 'vmnet-legend' },
          ['nat', 'isolated', 'route', 'l2', 'lan'].map(m => h('div', null, h('span', { class: 'vmnet-chip vn-chip-' + m }), V.modeLabel(m))),
          h('div', null, h('span', { class: 'vmnet-chip vn-chip-br' }), 'Pont / VLAN Unraid'),
          h('div', null, h('span', { class: 'vmnet-line-sample vn-ls-ct' }), 'Lien conteneur'),
          h('div', null, h('span', { class: 'vmnet-line-sample vn-ls-rt' }), 'Lien routeur'),
          h('div', null, h('span', { class: 'vmnet-line-sample vn-ls-px' }), 'Frontend (proxy)')),
        st.uplink && st.uplink.wifi ? h('p', { class: 'vmnet-warn-box' }, 'Unraid est connecté en Wi-Fi : br0 n’a pas de câble. Pour qu’une VM ait sa propre IP sur votre réseau local : « Wi-Fi direct » (une VM à la fois, IP fixe ; reliez la VM à « LAN / Internet ») ou un réseau « Réseau local (Wi-Fi) » (plusieurs VM, DHCP). Pour Internet seulement, un réseau NAT suffit.') : null
      );
      return;
    }
    if (selected.type === 'edge') {
      const e = edges.find(x => x.id === selected.id);
      if (!e) { panel.replaceChildren(); return; }
      const parts = [h('h4', { class: 'vmnet-h4' }, 'Lien')];
      if (e.kind === 'vm') {
        const { vm, iface } = e.data;
        const n = netOf(iface.target);
        const wifi = (iface.target || '').startsWith('wifi:');
        parts.push(kv('VM', vm.name), kv('Réseau', V.targetLabel(iface.target)), kv('MAC', iface.mac), kv('IP', iface.ip || (wifi ? 'à indiquer' : '—')), kv('Modèle', iface.model),
          iface.pending ? h('p', { class: 'vmnet-warn-box' }, 'En attente : ' + V.pendingText(iface) + (wifi ? ' (le Wi-Fi direct ne sert qu’une VM allumée à la fois, ou la VM ne permet pas l’ajout à chaud).' : '. La VM est allumée et ne permet pas ce changement à chaud : redémarrez-la pour l’appliquer.')) : null,
          wifi ? h('p', { class: 'vmnet-muted vmnet-small' }, 'Wi-Fi direct : IP fixe réglée dans la VM, une seule VM allumée à la fois.') : null,
          iface.pending === 'remove' ? null : h('div', { class: 'vmnet-actions' },
            n && n.services_by !== 'none' && !n.dhcp.hosts.some(r => r.mac === iface.mac) ? btn('Donner une IP fixe', () => V.dlg.addReservation(n, iface.mac, vm.name.toLowerCase().replace(/[^a-z0-9-]+/g, '-'))) : null,
            wifi ? btn(iface.ip ? 'Changer l’IP' : 'Indiquer son IP', () => V.dlg.wifiIp(vm, iface), iface.ip ? '' : 'vmnet-primary') : btn('Changer de réseau', () => V.dlg.moveNic(vm, iface)),
            btn('Retirer la carte', () => V.act.unlinkVm(vm, iface), 'vmnet-danger')));
      } else if (e.kind === 'ct') {
        const { ct, link } = e.data;
        parts.push(kv('Conteneur', ct.name), kv('Réseau', V.targetLabel(link.target)), kv('IP', link.ip || 'automatique'),
          link.connected ? null : h('p', { class: 'vmnet-warn-box' }, 'Le conteneur n’est plus branché (recréé ou mis à jour ?). Cliquez sur « Réappliquer ».'),
          h('div', { class: 'vmnet-actions' }, link.connected ? null : btn('Réappliquer', () => V.act.reapply()), btn('Déconnecter', () => V.act.unlinkCt(ct, link), 'vmnet-danger')));
      } else if (e.kind === 'rt') {
        const { rt, link } = e.data;
        parts.push(kv('Routeur', rt.label), kv('Réseau', V.targetLabel(link.target)), kv('Adresse', link.ip), kv('Rôle', link.services ? 'passerelle + DHCP + DNS' : 'routage'));
        // Réseau dont la passerelle reste Unraid : les VM doivent connaître la route vers les autres réseaux du routeur.
        const others = link.services ? [] : rt.links.filter(l => l.target !== link.target)
          .map(l => (V.state.networks || []).find(n => 'net:' + n.name === l.target)).filter(n => n && n.subnet);
        if (others.length) {
          const cmds = others.map(n => {
            const c = n.subnet.split('/');
            const mask = V.n2ip(+c[1] === 0 ? 0 : (0xFFFFFFFF << (32 - +c[1])) >>> 0);
            return `ip route add ${n.subnet} via ${link.ip}\nroute -p add ${c[0]} mask ${mask} ${link.ip}`;
          });
          parts.push(h('p', { class: 'vmnet-p' }, `Les VM de ce réseau passent par Unraid pour sortir. Pour qu’elles joignent ${others.map(n => n.name).join(', ')}, ajoutez cette route dans la VM (Linux, puis Windows) :`),
            h('pre', { class: 'vmnet-pre' }, cmds.join('\n')),
            h('p', { class: 'vmnet-muted' }, 'Dans l’autre sens (depuis un réseau dont ce routeur est la passerelle), ça marche sans rien faire.'));
        }
        parts.push(h('div', { class: 'vmnet-actions' }, btn('Déconnecter', () => V.act.unlinkRt(rt, link), 'vmnet-danger')));
      } else if (e.kind === 'px') {
        parts.push(...frontendCard(e.data.rule, true));
      } else {
        parts.push(h('p', { class: 'vmnet-p' }, e.label === 'NAT' ? 'Accès Internet par traduction d’adresses (NAT) via Unraid.' : 'Réseau routé : joignable depuis le LAN si votre box connaît la route.'));
      }
      panel.replaceChildren(...parts);
      return;
    }
    const n = nodes.get(selected.id);
    if (!n) { panel.replaceChildren(); return; }
    const o = n.obj;
    const parts = [];
    if (n.kind === 'net') {
      parts.push(h('h4', { class: 'vmnet-h4' }, o.name, ' ', h('span', { class: 'vmnet-mode vmnet-mode-' + o.mode }, V.modeLabel(o.mode))),
        o.description ? h('p', { class: 'vmnet-muted' }, o.description) : null,
        kv('État', o.active ? 'actif' : 'arrêté'), kv('Sous-réseau', o.subnet || '—'), kv('Pont', o.bridge),
        o.host_ip ? kv('Passerelle Unraid', o.host_ip) : null,
        kv('DHCP', o.dhcp.enabled ? `${o.dhcp.start} → ${o.dhcp.end}` : (o.dhcp.hosts.length ? 'réservations seules' : 'non')),
        kv('Domaine', o.dns.domain || '—'), kv('Plage Docker', o.docker_range || '—'),
        kv('Baux actifs', String(o.leases.length)),
        o.mode === 'l2' && o.services_by === 'none' ? h('p', { class: 'vmnet-warn-box' }, 'Aucun DHCP ici : reliez un routeur virtuel, ou donnez des IP fixes dans les VM.') : null,
        h('div', { class: 'vmnet-actions' },
          o.system ? null : btn('Modifier', () => V.dlg.network(o)),
          o.services_by !== 'none' && o.subnet ? btn('DHCP / IP fixes', () => V.dlg.reservations(o)) : null,
          o.services_by !== 'none' && o.subnet ? btn('DNS', () => V.dlg.dns(o)) : null,
          o.active ? (o.system ? null : btn('Arrêter', () => V.act.stopNetwork(o))) : btn('Démarrer', () => V.act.netOp(o, 'start')),
          o.system ? null : btn('Supprimer', () => V.act.deleteNetwork(o), 'vmnet-danger')));
      if (o.leases.length) {
        parts.push(h('h4', { class: 'vmnet-h4' }, 'Baux DHCP'), h('table', { class: 'vmnet-table vmnet-compact' },
          h('tbody', null, o.leases.map(l => h('tr', null, h('td', null, l.hostname || '—'), h('td', { class: 'vmnet-mono' }, l.ip))))));
      }
    } else if (n.kind === 'vm') {
      parts.push(h('h4', { class: 'vmnet-h4' }, o.name), kv('État', o.state === 'running' ? 'allumée' : o.state));
      o.ifaces.forEach(i => {
        const net = netOf(i.target);
        const wifi = (i.target || '').startsWith('wifi:');
        parts.push(h('div', { class: 'vmnet-card' },
          kv('Réseau', V.targetLabel(i.target || i.source)), kv('MAC', i.mac), kv('Modèle', i.model && i.model !== '-' ? i.model : '—'), kv('IP', i.ip || (wifi ? 'à indiquer' : '—')),
          i.pending ? h('p', { class: 'vmnet-warn-box' }, 'En attente : ' + V.pendingText(i) + (wifi ? ' (le Wi-Fi direct ne sert qu’une VM allumée à la fois, ou la VM ne permet pas l’ajout à chaud).' : ' (la VM est allumée et ne permet pas ce changement à chaud).')) : null,
          i.pending === 'remove' ? null : h('div', { class: 'vmnet-actions' },
            net && net.services_by !== 'none' && !net.dhcp.hosts.some(r => r.mac === i.mac) ? btn('IP fixe', () => V.dlg.addReservation(net, i.mac, o.name.toLowerCase().replace(/[^a-z0-9-]+/g, '-'))) : null,
            wifi ? btn(i.ip ? 'Changer l’IP' : 'Indiquer son IP', () => V.dlg.wifiIp(o, i), i.ip ? '' : 'vmnet-primary') : btn('Changer de réseau', () => V.dlg.moveNic(o, i)),
            btn('Retirer', () => V.act.unlinkVm(o, i), 'vmnet-danger-text'))));
      });
      if (!o.ifaces.length) parts.push(h('p', { class: 'vmnet-muted' }, 'Aucune carte réseau.'));
      parts.push(h('div', { class: 'vmnet-actions' }, btn('+ Carte réseau', () => V.dlg.addNic(o), 'vmnet-primary')), ...frontendsOf(o.id));
    } else if (n.kind === 'ct') {
      parts.push(h('h4', { class: 'vmnet-h4' }, o.name), kv('État', o.state), kv('Image', o.image),
        kv('Réseaux Docker', o.network_mode === 'host' ? 'hôte (host)' : (o.docker_networks.join(', ') || '—')),
        h('div', { class: 'vmnet-pblock' }, h('span', { class: 'vmnet-plabel' }, 'Ports'), V.portChips(o)),
        o.ports.length ? h('p', { class: 'vmnet-muted vmnet-small' }, 'Cliquez sur un port : créer un frontend, retirer ou remettre sa publication Docker. « ⇢ Unraid » : publié par Docker.') : null);
      o.links.forEach(l => parts.push(h('div', { class: 'vmnet-card' }, kv('Réseau', V.targetLabel(l.target)), kv('IP', l.ip || 'auto'),
        h('div', { class: 'vmnet-actions' }, btn('Retirer', () => V.act.unlinkCt(o, l), 'vmnet-danger-text')))));
      parts.push(linkPicker(n), ...frontendsOf(o.id));
    } else if (n.kind === 'rt') {
      parts.push(h('h4', { class: 'vmnet-h4' }, o.label), kv('État', o.state === 'running' ? 'en marche' : o.state),
        kv('Internet (NAT)', o.nat ? 'oui' : 'non'), kv('Entre réseaux', o.forward ? 'autorisé' : 'bloqué'));
      o.links.forEach(l => parts.push(h('div', { class: 'vmnet-card' }, kv('Réseau', V.targetLabel(l.target)), kv('Adresse', l.ip),
        kv('Rôle', l.services ? 'passerelle + DHCP + DNS' : 'routage'),
        h('div', { class: 'vmnet-actions' }, btn('Retirer', () => V.act.unlinkRt(o, l), 'vmnet-danger-text')))));
      parts.push(linkPicker(n), h('div', { class: 'vmnet-actions' }, btn('Réglages', () => V.dlg.router(o)), btn('Supprimer', () => V.act.deleteRouter(o), 'vmnet-danger')));
    } else if (n.kind === 'px') {
      parts.push(h('h4', { class: 'vmnet-h4' }, 'Frontends (proxy nginx)'),
        kv('Proxy', o.state === 'running' ? 'en marche' : o.state), kv('Adresse d’Unraid', o.host_ip), kv('Ports ouverts', o.published.join(', ') || '—'));
      o.rules.forEach(r => parts.push(h('div', { class: 'vmnet-card' }, ...frontendCard(r, false))));
      parts.push(h('div', { class: 'vmnet-actions' }, btn('+ Frontend', () => V.dlg.frontend(), 'vmnet-primary'), btn('nginx avancé…', () => V.dlg.proxyConfig()),
        btn('Voir nginx.conf', () => V.dlg.proxyView())));
    } else if (n.kind === 'br') {
      parts.push(h('h4', { class: 'vmnet-h4' }, o.name), kv('VLAN', o.vlan !== null ? String(o.vlan) : 'non'), kv('Adresse', o.ip || '—'), kv('Câble', o.link ? 'branché' : 'débranché'),
        o.apipa ? h('p', { class: 'vmnet-warn-box' }, 'Adresse automatique 169.254 : ce pont n’a pas reçu d’adresse de votre box (câble débranché ?).') : null,
        h('p', { class: 'vmnet-muted' }, 'Pont géré par Unraid (Réglages → Paramètres réseau). Les VM reliées ici sont directement sur votre réseau local' + (o.vlan !== null ? ' dans le VLAN ' + o.vlan : '') + '.'));
    } else if (n.kind === 'uplink') {
      parts.push(h('h4', { class: 'vmnet-h4' }, 'Sortie vers le LAN / Internet'), kv('Interface', o.dev + (o.wifi ? ' (Wi-Fi)' : '')), kv('Adresse', o.ip || '—'), kv('Passerelle', o.gw || '—'),
        o.wifi ? h('p', { class: 'vmnet-warn-box' }, 'Connexion Wi-Fi : br0 (port Ethernet) n’a pas de câble. Pour donner à une VM sa propre IP sur votre réseau local : « Wi-Fi direct » (comme wlan0 dans Unraid : une VM à la fois, IP fixe) ou un réseau « Réseau local (Wi-Fi) » (plusieurs VM, DHCP) ; les réseaux NAT donnent Internet.') : null,
        o.wifi_direct ? kv('Wi-Fi direct', o.wifi_direct.available ? (Object.keys(o.wifi_direct.vms || {}).map(k => k + ' (' + o.wifi_direct.vms[k].ip + ')').join(', ') || 'disponible, aucune VM') : 'indisponible : ' + o.wifi_direct.reason) : null,
        o.wifi_direct && o.wifi_direct.available ? h('p', { class: 'vmnet-muted vmnet-small' }, 'Glissez une VM sur ce bloc (ou « + Carte réseau » → ' + o.wifi_direct.dev + ') pour la brancher en Wi-Fi direct.') : null,
        o.wifi && o.lan_suggest && !(lastState.networks || []).some(n => n.mode === 'lan')
          ? h('div', { class: 'vmnet-actions' }, btn('+ Réseau local (Wi-Fi)', () => V.dlg.network(null, { mode: 'lan', name: 'reseau-local' }), 'vmnet-primary')) : null);
    }
    panel.replaceChildren(...parts.filter(Boolean));
  }

  /* ---------------- Montage ---------------- */

  function render(st) {
    lastState = st;
    if (!root) return;
    if (!st.services.libvirt) {
      canvas.replaceChildren(h('div', { class: 'vmnet-empty' }, h('strong', null, 'Le service VM n’est pas démarré.'), h('p', null, 'Activez les VM dans Réglages → Gestionnaire de VM.')));
      svg = null;
      return;
    }
    if (!svg || !svg.isConnected) mountSvg();
    buildGraph(st);
    if (W > 0) { layout(false); draw(); }
    renderPanel();
  }

  function mountSvg() {
    svg = s('svg', { class: 'vn-svg', xmlns: NS, width: '100%', height: H, preserveAspectRatio: 'xMinYMin meet' },
      s('defs', null, s('pattern', { id: 'vn-grid', width: 24, height: 24, patternUnits: 'userSpaceOnUse' }, s('path', { d: 'M24 0H0V24', class: 'vn-gridline' }))),
      s('rect', { class: 'vn-bg', width: '100%', height: '100%', fill: 'url(#vn-grid)' }));
    gEdges = s('g', { class: 'vn-edges' });
    gNodes = s('g', { class: 'vn-nodes' });
    gTemp = s('g', { class: 'vn-tempg' });
    svg.append(gEdges, gNodes, gTemp);
    svg.addEventListener('pointerdown', onDown);
    canvas.replaceChildren(svg);
  }

  function init() {
    root = document.getElementById('vmnet-topology');
    if (!root) return;
    idleToggle = h('input', { type: 'checkbox', onchange: () => { showIdle = idleToggle.checked; if (lastState) render(lastState); } });
    const toolbar = h('div', { class: 'vmnet-toolbar' },
      h('button', { type: 'button', class: 'vmnet-btn vmnet-primary', onclick: () => V.dlg.network() }, '+ Réseau'),
      h('button', { type: 'button', class: 'vmnet-btn', onclick: () => V.dlg.router() }, '+ Routeur'),
      h('button', { type: 'button', class: 'vmnet-btn', onclick: () => V.dlg.frontend() }, '+ Frontend'),
      h('button', { type: 'button', class: 'vmnet-btn', onclick: () => { layout(true); draw(); scheduleSave(); } }, 'Disposition auto'),
      h('button', { type: 'button', class: 'vmnet-btn', title: 'Rafraîchir', onclick: () => V.refresh() }, '↻'),
      h('label', { class: 'vmnet-check' }, idleToggle, ' Afficher tous les conteneurs'),
      h('div', { class: 'vmnet-grow' }),
      h('span', { class: 'vmnet-muted vmnet-small' }, 'Glissez le + d’une VM vers un réseau pour la relier'));
    canvas = h('div', { class: 'vn-canvas' }, h('p', { class: 'vmnet-muted', style: { padding: '12px' } }, 'Chargement…'));
    panel = h('aside', { class: 'vn-panel' });
    root.replaceChildren(toolbar, h('div', { class: 'vn-layout' }, canvas, panel));
    window.addEventListener('pointermove', onMove);
    window.addEventListener('pointerup', onUp);
    window.addEventListener('pointercancel', onUp);
    // La largeur n'est connue que quand l'onglet est visible.
    const ro = new ResizeObserver(() => {
      const w = Math.floor(canvas.clientWidth);
      if (w > 0 && Math.abs(w - W) > 4) {
        const first = W === 0;
        const ratio = first ? 1 : w / W;
        W = w;
        if (!first) nodes.forEach(n => { if (n.x !== null) n.x = Math.max(n.w / 2, Math.min(W - n.w / 2, n.x * ratio)); });
        // Si la mise à l'échelle fait se toucher des éléments, on refait la disposition.
        if (!first && overlapping()) layout(true);
        if (lastState && svg) { layout(false); draw(); }
      }
    });
    ro.observe(canvas);
    V.on(render);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();

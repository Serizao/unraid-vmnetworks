/* vmnetworks - onglet « Réseaux et routeurs » : tableaux de gestion */
(function () {
  'use strict';
  const V = window.VMNet;
  if (!V) return;
  const h = V.h;
  let root = null;
  const open = new Set();

  function badge(text, cls, title) { return h('span', { class: 'vmnet-badge ' + (cls || ''), title }, text); }
  function stateBadge(on, onText, offText) { return badge(on ? onText : offText, on ? 'vmnet-on' : 'vmnet-off'); }
  function btn(label, onclick, cls, title) { return h('button', { type: 'button', class: 'vmnet-btn vmnet-sm ' + (cls || ''), onclick, title }, label); }

  function membersOf(st, n) {
    const vms = [];
    for (const vm of st.vms) for (const i of vm.ifaces) if (i.target === n.id) vms.push({ vm, i });
    const cts = [];
    for (const c of st.containers) for (const l of c.links) if (l.target === n.id) cts.push({ c, l });
    const rts = [];
    for (const r of st.routers) for (const l of r.links) if (l.target === n.id) rts.push({ r, l });
    return { vms, cts, rts };
  }

  function servicesText(n) {
    if (n.services_by === 'libvirt') return 'Unraid (' + n.host_ip + ')';
    if (n.services_by.startsWith('router:')) {
      const r = (V.state.routers || []).find(x => x.rid === n.services_by.slice(7));
      return 'Routeur ' + (r ? r.label : n.services_by.slice(7));
    }
    return n.mode === 'l2' ? 'aucun (reliez un routeur)' : '—';
  }

  function networkDetails(st, n) {
    const m = membersOf(st, n);
    const rows = [];
    m.vms.forEach(({ vm, i }) => rows.push(h('tr', null, h('td', null, '🖥 ', vm.name), h('td', { class: 'vmnet-mono' }, i.mac), h('td', { class: 'vmnet-mono' }, i.ip || '—'),
      h('td', null, vm.state === 'running' ? badge('allumée', 'vmnet-on') : badge('éteinte', 'vmnet-off')),
      h('td', { class: 'vmnet-right' }, btn('Déconnecter', () => V.act.unlinkVm(vm, i), 'vmnet-danger-text')))));
    m.cts.forEach(({ c, l }) => rows.push(h('tr', null, h('td', null, '📦 ', c.name), h('td', { class: 'vmnet-muted' }, 'conteneur'), h('td', { class: 'vmnet-mono' }, l.ip || 'auto'),
      h('td', null, l.connected ? badge('relié', 'vmnet-on') : badge('à rebrancher', 'vmnet-warn')),
      h('td', { class: 'vmnet-right' }, btn('Déconnecter', () => V.act.unlinkCt(c, l), 'vmnet-danger-text')))));
    m.rts.forEach(({ r, l }) => rows.push(h('tr', null, h('td', null, '🔀 ', r.label), h('td', { class: 'vmnet-muted' }, 'routeur'), h('td', { class: 'vmnet-mono' }, l.ip),
      h('td', null, l.services ? badge('DHCP/DNS', 'vmnet-info') : badge('routage', 'vmnet-off')),
      h('td', { class: 'vmnet-right' }, btn('Déconnecter', () => V.act.unlinkRt(r, l), 'vmnet-danger-text')))));
    return h('div', { class: 'vmnet-details' },
      h('div', { class: 'vmnet-kv' },
        kv('Pont', n.bridge), kv('Passerelle / services', servicesText(n)),
        kv('Plage DHCP', n.dhcp.enabled ? `${n.dhcp.start} → ${n.dhcp.end}` : (n.dhcp.hosts.length ? 'réservations seules' : 'désactivé')),
        kv('Domaine DNS', n.dns.domain || '—'), kv('Plage Docker', n.docker_range || '—'),
        kv('Réservations / baux', `${n.dhcp.hosts.length} / ${n.leases.length}`),
        n.description ? kv('Description', n.description) : null),
      h('div', { class: 'vmnet-actions' },
        n.services_by !== 'none' && n.subnet ? btn('DHCP et IP fixes…', () => V.dlg.reservations(n)) : null,
        n.services_by !== 'none' && n.subnet ? btn('DNS interne…', () => V.dlg.dns(n)) : null),
      rows.length
        ? h('table', { class: 'vmnet-table vmnet-sub' }, h('thead', null, h('tr', null, h('th', null, 'Relié'), h('th', null, 'MAC'), h('th', null, 'IP'), h('th', null, 'État'), h('th'))), h('tbody', null, rows))
        : h('p', { class: 'vmnet-muted' }, 'Rien n’est relié à ce réseau. Utilisez l’onglet Topologie ou le bouton « Relier » d’une VM.'));
  }

  function kv(k, v) { return h('div', null, h('span', { class: 'vmnet-k' }, k), h('span', { class: 'vmnet-v' }, v)); }

  function render(st) {
    if (!root) return;
    const nets = st.networks || [];
    const head = h('div', { class: 'vmnet-toolbar' },
      h('div', { class: 'vmnet-svc' },
        stateBadge(st.services.libvirt, 'Service VM actif', 'Service VM arrêté'),
        stateBadge(st.services.docker, 'Docker actif', 'Docker arrêté'),
        st.uplink && st.uplink.wifi ? badge('Unraid est en Wi-Fi : br0 sans câble', 'vmnet-warn',
          'Pour une IP sur votre réseau local : « Wi-Fi direct » (+ Carte réseau → ' + ((st.uplink.wifi_direct || {}).dev || 'wlan0') + ', une VM à la fois) ou un « Réseau local (Wi-Fi) » (plusieurs VM).') : null),
      h('div', { class: 'vmnet-grow' }),
      st.uplink && st.uplink.wifi && st.uplink.lan_suggest && !(st.networks || []).some(n => n.mode === 'lan')
        ? btn('+ Réseau local (Wi-Fi)', () => V.dlg.network(null, { mode: 'lan', name: 'reseau-local' }), '', 'Les VM auront leur propre IP sur votre réseau local') : null,
      btn('+ Réseau', () => V.dlg.network(), 'vmnet-primary'),
      btn('+ Routeur', () => V.dlg.router(), '', st.services.docker ? '' : 'Docker requis'),
      btn('Réappliquer', () => V.act.reapply(), '', 'Recrée les réseaux Docker et rebranche conteneurs et routeurs'),
      btn('↻', () => V.refresh(), '', 'Rafraîchir'));

    if (!st.services.libvirt) {
      root.replaceChildren(head, h('div', { class: 'vmnet-empty' },
        h('strong', null, 'Le service VM n’est pas démarré.'),
        h('p', null, 'Activez les VM dans Réglages → Gestionnaire de VM, puis revenez ici.')));
      return;
    }

    const netTable = h('table', { class: 'vmnet-table vmnet-main' },
      h('thead', null, h('tr', null, h('th', null, 'Réseau'), h('th', null, 'Type'), h('th', null, 'Sous-réseau'), h('th', null, 'DHCP'), h('th', null, 'DNS'), h('th', null, 'Relié'), h('th', null, 'État'), h('th'))),
      h('tbody', null, nets.flatMap(n => {
        const m = membersOf(st, n);
        const isOpen = open.has(n.name);
        const row = h('tr', { class: 'vmnet-clickable' + (isOpen ? ' vmnet-open' : ''), onclick: e => { if (e.target.closest('button')) return; isOpen ? open.delete(n.name) : open.add(n.name); render(V.state); } },
          h('td', null, h('span', { class: 'vmnet-caret' }, isOpen ? '▾' : '▸'), ' ', h('strong', null, n.name), n.system ? badge('Unraid', 'vmnet-off') : null),
          h('td', null, h('span', { class: 'vmnet-mode vmnet-mode-' + n.mode }, V.modeLabel(n.mode))),
          h('td', { class: 'vmnet-mono' }, n.subnet || '—'),
          h('td', null, n.dhcp.enabled ? 'oui' : (n.dhcp.hosts.length ? 'fixes' : 'non')),
          h('td', null, n.dns.domain || (n.services_by !== 'none' ? 'oui' : '—')),
          h('td', null, `${m.vms.length} VM · ${m.cts.length} ct · ${m.rts.length} rt`),
          h('td', null, stateBadge(n.active, 'actif', 'arrêté'), ' ', n.autostart ? badge('auto', 'vmnet-info') : null),
          h('td', { class: 'vmnet-right vmnet-nowrap' },
            n.system ? null : btn('Modifier', () => V.dlg.network(n)),
            n.active ? (n.system ? null : btn('Arrêter', () => V.act.stopNetwork(n))) : btn('Démarrer', () => V.act.netOp(n, 'start')),
            n.system ? null : btn('Supprimer', () => V.act.deleteNetwork(n), 'vmnet-danger-text')));
        return isOpen ? [row, h('tr', { class: 'vmnet-detail-row' }, h('td', { colspan: 8 }, networkDetails(st, n)))] : [row];
      })));

    const brs = st.bridges || [];
    const brTable = brs.length ? h('table', { class: 'vmnet-table' },
      h('thead', null, h('tr', null, h('th', null, 'Pont Unraid'), h('th', null, 'VLAN'), h('th', null, 'Adresse'), h('th', null, 'Câble'), h('th', null, 'VM reliées'))),
      h('tbody', null, brs.map(b => {
        const vms = st.vms.filter(vm => vm.ifaces.some(i => i.target === b.id)).map(vm => vm.name);
        return h('tr', null, h('td', null, h('strong', null, b.name), b.uplink ? badge('sortie Internet', 'vmnet-info') : null),
          h('td', null, b.vlan !== null ? String(b.vlan) : '—'),
          h('td', { class: 'vmnet-mono' }, b.ip || '—', b.apipa ? badge('pas de DHCP', 'vmnet-warn') : null),
          h('td', null, b.link ? badge('branché', 'vmnet-on') : badge('débranché', 'vmnet-warn')),
          h('td', null, vms.join(', ') || '—'));
      }))) : h('p', { class: 'vmnet-muted' }, 'Aucun pont Unraid (activez le pontage dans Réglages → Paramètres réseau).');

    const rts = st.routers || [];
    const rtTable = rts.length ? h('table', { class: 'vmnet-table' },
      h('thead', null, h('tr', null, h('th', null, 'Routeur'), h('th', null, 'Réseaux reliés'), h('th', null, 'Internet'), h('th', null, 'Entre réseaux'), h('th', null, 'État'), h('th'))),
      h('tbody', null, rts.map(r => h('tr', null,
        h('td', null, h('strong', null, r.label), h('span', { class: 'vmnet-muted' }, ' (' + r.rid + ')')),
        h('td', null, r.links.length ? r.links.map(l => h('div', null, V.targetLabel(l.target), ' ', h('span', { class: 'vmnet-mono vmnet-muted' }, l.ip), l.services ? badge('DHCP/DNS', 'vmnet-info') : null)) : '—'),
        h('td', null, r.nat ? 'NAT' : 'non'), h('td', null, r.forward ? 'autorisé' : 'bloqué'),
        h('td', null, stateBadge(r.state === 'running', 'en marche', r.state === 'absent' ? 'absent' : r.state)),
        h('td', { class: 'vmnet-right vmnet-nowrap' }, btn('Réglages', () => V.dlg.router(r)), btn('Supprimer', () => V.act.deleteRouter(r), 'vmnet-danger-text')))))) :
      h('p', { class: 'vmnet-muted' }, 'Aucun routeur virtuel. Un routeur relie plusieurs réseaux entre eux et peut fournir DHCP, DNS et Internet aux réseaux « Niveau 2 ».');

    const vmRows = (st.vms || []).map(vm => h('tr', null,
      h('td', null, h('strong', null, vm.name)),
      h('td', null, vm.state === 'running' ? badge('allumée', 'vmnet-on') : badge(vm.state === 'shut off' ? 'éteinte' : vm.state, 'vmnet-off')),
      h('td', null, vm.ifaces.length ? vm.ifaces.map(i => h('div', { class: 'vmnet-iface' },
        h('span', null, V.targetLabel(i.target || i.source)), ' ', h('span', { class: 'vmnet-mono vmnet-muted' }, i.mac),
        h('span', { class: 'vmnet-muted vmnet-small' }, ' ' + (i.model && i.model !== '-' ? i.model : '')),
        i.ip ? h('span', { class: 'vmnet-mono' }, ' · ' + i.ip) : null,
        i.pending ? badge(V.pendingText(i), 'vmnet-warn', 'La VM est allumée : ce changement sera appliqué à son prochain démarrage.') : null,
        (i.target || '').startsWith('wifi:') && !i.ip ? badge('IP à indiquer', 'vmnet-warn', 'Carte Wi-Fi direct ajoutée hors du plugin : indiquez l’IP fixe réglée dans la VM.') : null,
        ' ', i.pending === 'remove' ? null : (i.target || '').startsWith('wifi:')
          ? h('button', { type: 'button', class: 'vmnet-link-btn', onclick: () => V.dlg.wifiIp(vm, i) }, i.ip ? 'changer l’IP' : 'indiquer l’IP')
          : h('button', { type: 'button', class: 'vmnet-link-btn', onclick: () => V.dlg.moveNic(vm, i) }, 'changer de réseau'),
        ' ', i.pending === 'remove' ? null : h('button', { type: 'button', class: 'vmnet-link-btn vmnet-danger-text', onclick: () => V.act.unlinkVm(vm, i) }, 'retirer'))) : h('span', { class: 'vmnet-muted' }, 'aucune carte réseau')),
      h('td', { class: 'vmnet-right' }, btn('+ Carte réseau', () => V.dlg.addNic(vm), 'vmnet-primary'))));
    const vmTable = vmRows.length ? h('table', { class: 'vmnet-table' },
      h('thead', null, h('tr', null, h('th', null, 'VM'), h('th', null, 'État'), h('th', null, 'Cartes réseau'), h('th'))),
      h('tbody', null, vmRows)) : h('p', { class: 'vmnet-muted' }, 'Aucune VM.');

    const cts = st.containers || [];
    const linkedCts = cts.filter(c => c.links.length);
    const ctSel = h('select', { class: 'vmnet-select-sm' }, h('option', { value: '' }, 'Conteneur…'), cts.map(c => h('option', { value: c.id }, c.name)));
    const ctBox = !st.services.docker ? h('p', { class: 'vmnet-muted' }, 'Docker est arrêté.') : h('div', null,
      linkedCts.length ? h('table', { class: 'vmnet-table' },
        h('thead', null, h('tr', null, h('th', null, 'Conteneur'), h('th', null, 'État'), h('th', null, 'Ports'), h('th', null, 'Réseaux des VM'))),
        h('tbody', null, linkedCts.map(c => h('tr', null, h('td', null, h('strong', null, c.name)),
          h('td', null, c.state === 'running' ? badge('en marche', 'vmnet-on') : badge(c.state, 'vmnet-off')),
          h('td', null, V.portChips(c)),
          h('td', null, c.links.map(l => h('div', { class: 'vmnet-iface' }, V.targetLabel(l.target), ' ', h('span', { class: 'vmnet-mono vmnet-muted' }, l.ip || 'auto'),
            l.connected ? null : badge('à rebrancher', 'vmnet-warn'), ' ',
            h('button', { type: 'button', class: 'vmnet-link-btn vmnet-danger-text', onclick: () => V.act.unlinkCt(c, l) }, 'retirer')))))))) :
        h('p', { class: 'vmnet-muted' }, 'Aucun conteneur relié à un réseau de VM.'),
      cts.length ? h('div', { class: 'vmnet-actions' }, ctSel, ' → ', (() => {
        const opts = [h('option', { value: '' }, 'Réseau…')];
        (st.networks || []).filter(n => n.active && n.subnet).forEach(n => opts.push(h('option', { value: n.id }, n.name + ' (' + n.subnet + ')')));
        (st.bridges || []).forEach(b => opts.push(h('option', { value: b.id }, V.targetLabel(b.id))));
        const tSel = h('select', { class: 'vmnet-select-sm' }, opts);
        return h('span', null, tSel, btn('Relier', () => { if (ctSel.value && tSel.value) V.dlg.link(ctSel.value, tSel.value); }));
      })()) : null);

    root.replaceChildren(head,
      h('h3', { class: 'vmnet-h3' }, 'Réseaux virtuels'), netTable,
      h('h3', { class: 'vmnet-h3' }, 'Machines virtuelles'), vmTable,
      h('h3', { class: 'vmnet-h3' }, 'Conteneurs Docker'), ctBox,
      h('h3', { class: 'vmnet-h3' }, 'Routeurs virtuels'), rtTable,
      h('h3', { class: 'vmnet-h3' }, 'Ponts et VLAN d’Unraid'), brTable,
      h('p', { class: 'vmnet-muted vmnet-small' }, 'Les VLAN se créent dans Réglages → Paramètres réseau (activer les VLAN sur l’interface). Ils apparaissent ici automatiquement et peuvent être reliés aux VM.'));
  }

  function linkSelect(st, sourceId) {
    const opts = [h('option', { value: '' }, 'Choisir…')];
    (st.networks || []).filter(n => n.active).forEach(n => opts.push(h('option', { value: n.id }, n.name + (n.subnet ? ' (' + n.subnet + ')' : ''))));
    (st.bridges || []).forEach(b => opts.push(h('option', { value: b.id }, V.targetLabel(b.id))));
    const sel = h('select', { class: 'vmnet-select-sm' }, opts);
    return h('span', { class: 'vmnet-nowrap' }, sel, btn('Relier', () => { if (sel.value) V.dlg.link(sourceId, sel.value); }));
  }

  function init() {
    root = document.getElementById('vmnet-manage');
    if (!root) return;
    root.appendChild(h('p', { class: 'vmnet-muted' }, 'Chargement…'));
    V.on(render);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();

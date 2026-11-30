/* vmnetworks - noyau partagé : API, état, notifications, fenêtres et formulaires */
(function () {
  'use strict';
  const BOOT = window.VMNET_BOOT || {};
  const API = BOOT.api || '/plugins/vmnetworks/include/api.php';

  const VMNet = window.VMNet = { state: null, listeners: [], dlg: {}, act: {} };

  /* ---------------- Utilitaires DOM ---------------- */

  function h(tag, attrs, ...children) {
    const e = document.createElement(tag);
    if (attrs) {
      for (const [k, v] of Object.entries(attrs)) {
        if (v === null || v === undefined || v === false) continue;
        if (k === 'class') e.className = v;
        else if (k === 'text') e.textContent = v;
        else if (k === 'style' && typeof v === 'object') Object.assign(e.style, v);
        else if (k.startsWith('on') && typeof v === 'function') e.addEventListener(k.slice(2), v);
        else if (k === 'dataset') Object.assign(e.dataset, v);
        else if (v === true) e.setAttribute(k, '');
        else e.setAttribute(k, v);
      }
    }
    for (const c of children.flat()) {
      if (c === null || c === undefined || c === false) continue;
      e.appendChild(c instanceof Node ? c : document.createTextNode(String(c)));
    }
    return e;
  }
  VMNet.h = h;

  VMNet.modeLabel = function (mode) {
    return ({
      isolated: 'Isolé', nat: 'NAT (Internet)', route: 'Routé', l2: 'Niveau 2', bridge: 'Pont', other: 'Avancé'
    })[mode] || mode;
  };
  VMNet.modeHelp = {
    isolated: 'Les VM se voient entre elles et voient Unraid. Pas d’accès Internet.',
    nat: 'Les VM accèdent à Internet via Unraid. Le reste du réseau local ne les voit pas.',
    route: 'Les VM sont joignables depuis le réseau local (ajoutez une route statique vers ce sous-réseau sur votre box).',
    l2: 'Simple « câble virtuel » sans aucun service. À utiliser avec un routeur virtuel qui fournit DHCP/DNS.'
  };

  /* ---------------- IPv4 côté interface ---------------- */

  function ip2n(ip) {
    const p = String(ip).trim().split('.');
    if (p.length !== 4 || p.some(x => !/^\d{1,3}$/.test(x) || +x > 255)) return null;
    return ((+p[0] << 24) >>> 0) + (+p[1] << 16) + (+p[2] << 8) + (+p[3]);
  }
  function n2ip(n) { return [n >>> 24, (n >>> 16) & 255, (n >>> 8) & 255, n & 255].join('.'); }
  function cidr(c) {
    const m = String(c || '').trim().match(/^(\d+\.\d+\.\d+\.\d+)\/(\d+)$/);
    if (!m) return null;
    const ip = ip2n(m[1]); const p = +m[2];
    if (ip === null || p > 32) return null;
    const size = 2 ** (32 - p);
    const net = ip - (ip % size);
    return { net, size, bcast: net + size - 1, prefix: p, text: n2ip(net) + '/' + p };
  }
  VMNet.ip = { ip2n, n2ip, cidr };

  Object.assign(VMNet, { ip2n, n2ip, cidr });

  VMNet.suggestSubnet = function (st) {
    const used = [];
    (st.networks || []).forEach(n => { const c = cidr(n.subnet); if (c) used.push(c); });
    (st.bridges || []).forEach(b => { const c = cidr(b.ip); if (c) used.push(c); });
    if (st.uplink && st.uplink.ip) { const c = cidr(st.uplink.ip); if (c) used.push(c); }
    const cands = [];
    for (let i = 10; i <= 250; i += 10) cands.push(`10.10.${i}.0/24`);
    for (let i = 1; i <= 50; i++) cands.push(`172.30.${i}.0/24`);
    for (const s of cands) {
      const c = cidr(s);
      if (!used.some(u => c.net <= u.bcast && u.net <= c.bcast)) return s;
    }
    return '10.10.10.0/24';
  };

  /* ---------------- API et état ---------------- */

  function csrf() { return window.csrf_token || BOOT.csrf || ''; }

  VMNet.api = async function (action, data) {
    const body = new URLSearchParams();
    body.set('action', action);
    body.set('csrf_token', csrf());
    body.set('data', JSON.stringify(data || {}));
    const r = await fetch(API, { method: 'POST', body, credentials: 'same-origin' });
    const txt = await r.text();
    let j;
    try { j = JSON.parse(txt); } catch (e) { throw new Error('Réponse inattendue du serveur (' + r.status + ').'); }
    if (!j.ok) throw new Error(/csrf_token/.test(j.error || '') ? 'Jeton de sécurité refusé par Unraid : rechargez la page.' : (j.error || 'Erreur inconnue.'));
    return j.result;
  };

  VMNet.on = fn => { VMNet.listeners.push(fn); if (VMNet.state) fn(VMNet.state); };

  let refreshing = null;
  VMNet.refresh = function () {
    if (refreshing) return refreshing;
    refreshing = (async () => {
      try {
        VMNet.state = await VMNet.api('state');
        VMNet.listeners.forEach(f => { try { f(VMNet.state); } catch (e) { console.error(e); } });
      } catch (e) {
        VMNet.toast(e.message, 'error');
      } finally {
        refreshing = null;
      }
    })();
    return refreshing;
  };

  /** Lance une action, affiche le résultat, rafraîchit. Renvoie le résultat ou null en cas d'erreur. */
  VMNet.run = async function (action, data, okMsg) {
    busy(true);
    try {
      const res = await VMNet.api(action, data);
      if (okMsg) VMNet.toast(typeof okMsg === 'function' ? okMsg(res) : okMsg, 'ok');
      await VMNet.refresh();
      return res;
    } catch (e) {
      VMNet.toast(e.message, 'error');
      return null;
    } finally {
      busy(false);
    }
  };

  VMNet.find = function (id) {
    const st = VMNet.state || {};
    if (id === 'uplink') return { kind: 'uplink', obj: st.uplink };
    const [kind] = id.split(':');
    const lists = { net: st.networks, br: st.bridges, vm: st.vms, ct: st.containers, rt: st.routers };
    const obj = (lists[kind] || []).find(o => o.id === id);
    return obj ? { kind, obj } : null;
  };

  VMNet.targetLabel = function (target) {
    const f = VMNet.find(target);
    if (!f) return target.replace(/^(net|br):/, '');
    if (f.kind === 'net') return f.obj.name;
    if (f.kind === 'br') return f.obj.vlan !== null ? `${f.obj.name} (VLAN ${f.obj.vlan})` : f.obj.name;
    return target;
  };

  /* ---------------- Notifications et activité ---------------- */

  let toastBox = null;
  VMNet.toast = function (msg, type) {
    if (!toastBox) { toastBox = h('div', { class: 'vmnet-toasts' }); document.body.appendChild(toastBox); }
    const t = h('div', { class: 'vmnet-toast vmnet-toast-' + (type || 'info') }, msg);
    toastBox.appendChild(t);
    setTimeout(() => t.classList.add('vmnet-hide'), type === 'error' ? 9000 : 4000);
    setTimeout(() => t.remove(), type === 'error' ? 9600 : 4600);
  };

  let busyCount = 0;
  function busy(on) {
    busyCount += on ? 1 : -1;
    document.querySelectorAll('.vmnet').forEach(el => el.classList.toggle('vmnet-busy', busyCount > 0));
  }

  /* ---------------- Fenêtre modale ---------------- */

  VMNet.modal = function ({ title, body, actions, wide }) {
    return new Promise(resolve => {
      const close = v => { overlay.remove(); document.removeEventListener('keydown', onKey); resolve(v); };
      const onKey = e => { if (e.key === 'Escape') close(null); };
      const box = h('div', { class: 'vmnet-modal' + (wide ? ' vmnet-modal-wide' : ''), role: 'dialog', 'aria-modal': 'true' },
        h('div', { class: 'vmnet-modal-head' }, h('span', { text: title }),
          h('button', { class: 'vmnet-x', type: 'button', title: 'Fermer', onclick: () => close(null) }, '×')),
        h('div', { class: 'vmnet-modal-body' }, body),
        h('div', { class: 'vmnet-modal-foot' }, (actions || [{ label: 'Fermer', value: null }]).map(a =>
          h('button', {
            type: 'button', class: 'vmnet-btn' + (a.primary ? ' vmnet-primary' : '') + (a.danger ? ' vmnet-danger' : ''),
            onclick: async () => {
              if (a.handler) {
                const r = await a.handler();
                if (r === false) return;
                close(r === undefined ? a.value : r);
              } else close(a.value);
            }
          }, a.label)))
      );
      const overlay = h('div', { class: 'vmnet-overlay vmnet' + (isDark() ? ' vmnet-dark' : '') }, box);
      overlay.addEventListener('mousedown', e => { if (e.target === overlay) close(null); });
      document.addEventListener('keydown', onKey);
      document.body.appendChild(overlay);
      const first = box.querySelector('input:not([type=checkbox]):not([disabled]), select');
      if (first) setTimeout(() => first.focus(), 30);
    });
  };

  VMNet.confirm = function (title, text, danger) {
    return VMNet.modal({
      title, body: h('p', { class: 'vmnet-p' }, text),
      actions: [{ label: 'Annuler', value: false }, { label: danger ? 'Supprimer' : 'Confirmer', value: true, primary: !danger, danger: !!danger }]
    });
  };

  /**
   * Formulaire générique. fields : [{name,label,type,value,options,placeholder,help,show(values),disabled}]
   * Renvoie les valeurs saisies ou null si annulé. validate(values) peut renvoyer un message d'erreur.
   */
  VMNet.form = function ({ title, intro, fields, submit, validate, wide, send }) {
    let sending = false;
    const inputs = {};
    const rows = {};
    const err = h('div', { class: 'vmnet-form-error' });
    const values = () => {
      const v = {};
      for (const [k, el] of Object.entries(inputs)) v[k] = el.type === 'checkbox' ? el.checked : el.value.trim();
      return v;
    };
    const refreshVisibility = () => {
      const v = values();
      for (const f of fields) if (f.show) rows[f.name].style.display = f.show(v) ? '' : 'none';
    };
    const body = h('div', { class: 'vmnet-form' },
      intro ? h('p', { class: 'vmnet-p' }, intro) : null,
      fields.map(f => {
        let input;
        if (f.type === 'info') {
          rows[f.name] = h('div', { class: 'vmnet-row vmnet-row-info' }, f.value);
          return rows[f.name];
        }
        if (f.type === 'select') {
          input = h('select', { name: f.name, disabled: f.disabled },
            f.options.map(o => h('option', { value: o.value, selected: String(o.value) === String(f.value) }, o.label)));
        } else if (f.type === 'checkbox') {
          input = h('input', { type: 'checkbox', name: f.name, checked: !!f.value, disabled: f.disabled });
        } else {
          input = h('input', { type: 'text', name: f.name, value: f.value ?? '', placeholder: f.placeholder || '', disabled: f.disabled, autocomplete: 'off', spellcheck: 'false' });
        }
        inputs[f.name] = input;
        input.addEventListener('change', refreshVisibility);
        input.addEventListener('input', refreshVisibility);
        const row = f.type === 'checkbox'
          ? h('label', { class: 'vmnet-row vmnet-row-check' }, input, h('span', null, f.label), f.help ? h('small', null, f.help) : null)
          : h('label', { class: 'vmnet-row' }, h('span', { class: 'vmnet-lbl' }, f.label), input, f.help ? h('small', null, f.help) : null);
        rows[f.name] = row;
        return row;
      }),
      err);
    refreshVisibility();
    body.addEventListener('keydown', e => {
      if (e.key === 'Enter' && e.target.tagName === 'INPUT') {
        e.preventDefault();
        body.closest('.vmnet-modal').querySelector('.vmnet-primary')?.click();
      }
    });
    return VMNet.modal({
      title, body, wide,
      actions: [
        { label: 'Annuler', value: null },
        {
          label: submit || 'Enregistrer', primary: true, handler: async () => {
            if (sending) return false;
            const v = values();
            const msg = validate ? validate(v) : '';
            if (msg) { err.textContent = msg; return false; }
            if (!send) return v;
            // Envoi au serveur sans fermer : en cas d'erreur, le message s'affiche dans le formulaire.
            const [action, data, okMsg] = send(v);
            sending = true;
            err.textContent = '';
            busy(true);
            try {
              const res = await VMNet.api(action, data);
              if (okMsg) VMNet.toast(typeof okMsg === 'function' ? okMsg(res) : okMsg, 'ok');
              await VMNet.refresh();
              return res || true;
            } catch (e) {
              err.textContent = e.message;
              return false;
            } finally {
              sending = false;
              busy(false);
            }
          }
        }
      ]
    });
  };

  /* ---------------- Thème clair / sombre ---------------- */

  function isDark() {
    const bg = getComputedStyle(document.body).backgroundColor || '';
    const m = bg.match(/\d+(\.\d+)?/g);
    if (!m) return false;
    const [r, g, b] = m.map(Number);
    return (0.299 * r + 0.587 * g + 0.114 * b) < 128;
  }
  VMNet.isDark = isDark;

  /* ---------------- Fenêtres métier ---------------- */

  VMNet.dlg.network = async function (existing) {
    const st = VMNet.state || {};
    const e = existing || null;
    const ipv = (s) => s === '' || ip2n(s) !== null;
    const v = await VMNet.form({
      title: e ? `Modifier le réseau « ${e.name} »` : 'Nouveau réseau virtuel',
      wide: true,
      intro: e && (e.active ? 'Le réseau sera redémarré pour appliquer les changements ; les VM allumées sont rebranchées automatiquement.' : null),
      fields: [
        { name: 'name', label: 'Nom', value: e ? e.name : '', placeholder: 'lab', disabled: !!e, help: 'Lettres, chiffres, « - » et « _ ».' },
        {
          name: 'mode', label: 'Type', type: 'select', value: e ? e.mode : 'isolated',
          options: ['isolated', 'nat', 'route', 'l2'].map(m => ({ value: m, label: VMNet.modeLabel(m) + ' — ' + VMNet.modeHelp[m] }))
        },
        { name: 'subnet', label: 'Sous-réseau', value: e ? e.subnet : VMNet.suggestSubnet(st), placeholder: '10.10.10.0/24' },
        { name: 'host_ip', label: 'Passerelle (Unraid)', value: e ? e.host_ip : '', placeholder: 'automatique (.1)', show: v => v.mode !== 'l2', help: 'Adresse d’Unraid dans ce réseau : passerelle, DHCP et DNS.' },
        { name: 'dhcp_enabled', label: 'Serveur DHCP (distribue les adresses automatiquement)', type: 'checkbox', value: e ? e.dhcp.enabled : true },
        { name: 'dhcp_start', label: 'Début de plage DHCP', value: e ? e.dhcp.start : '', placeholder: 'automatique', show: v => v.dhcp_enabled },
        { name: 'dhcp_end', label: 'Fin de plage DHCP', value: e ? e.dhcp.end : '', placeholder: 'automatique', show: v => v.dhcp_enabled },
        { name: 'domain', label: 'Domaine DNS interne', value: e ? e.dns.domain : '', placeholder: 'lab.lan (facultatif)', help: 'Les machines seront joignables par « nom.domaine ».' },
        { name: 'docker_range', label: 'Plage pour les conteneurs Docker', value: e ? e.docker_range : '', placeholder: 'automatique (fin du sous-réseau)' },
        { name: 'description', label: 'Description', value: e ? e.description : '', placeholder: 'facultatif' },
        { name: 'autostart', label: 'Démarrer automatiquement avec Unraid', type: 'checkbox', value: e ? e.autostart : true },
        { name: 'l2info', type: 'info', value: 'En mode « Niveau 2 », reliez ensuite un routeur virtuel à ce réseau : c’est lui qui fournira DHCP et DNS.', show: v => v.mode === 'l2' }
      ],
      validate: v => {
        if (!e && !/^[A-Za-z0-9][A-Za-z0-9_-]{0,30}$/.test(v.name)) return 'Nom invalide.';
        if (!cidr(v.subnet)) return 'Sous-réseau invalide (exemple : 10.10.10.0/24).';
        for (const k of ['host_ip', 'dhcp_start', 'dhcp_end']) if (!ipv(v[k])) return 'Adresse IP invalide : ' + v[k];
        if (v.docker_range && !cidr(v.docker_range)) return 'Plage Docker invalide (format CIDR).';
        return '';
      },
      submit: e ? 'Enregistrer' : 'Créer',
      send: v => e
        ? ['update_network', { ...v, name: e.name }, 'Réseau mis à jour.']
        : ['create_network', v, r => `Réseau « ${r.name} » créé (${r.bridge}).`]
    });
    return v || null;
  };

  VMNet.dlg.reservations = async function (net) {
    const render = () => {
      const n = (VMNet.state.networks || []).find(x => x.name === net.name) || net;
      const resv = n.dhcp.hosts || [];
      const leases = n.leases || [];
      return h('div', null,
        h('h4', { class: 'vmnet-h4' }, 'Réservations (IP fixe par adresse MAC)'),
        resv.length ? h('table', { class: 'vmnet-table' },
          h('thead', null, h('tr', null, h('th', null, 'MAC'), h('th', null, 'IP'), h('th', null, 'Nom'), h('th'))),
          h('tbody', null, resv.map(r => h('tr', null, h('td', { class: 'vmnet-mono' }, r.mac), h('td', { class: 'vmnet-mono' }, r.ip), h('td', null, r.name || '—'),
            h('td', null, h('button', {
              class: 'vmnet-link-btn vmnet-danger-text', type: 'button', onclick: async () => {
                if (await VMNet.run('del_dhcp_host', { net: n.name, mac: r.mac }, 'Réservation supprimée.')) swap();
              }
            }, 'Supprimer'))))))
          : h('p', { class: 'vmnet-muted' }, 'Aucune réservation.'),
        h('h4', { class: 'vmnet-h4' }, 'Baux DHCP en cours'),
        leases.length ? h('table', { class: 'vmnet-table' },
          h('thead', null, h('tr', null, h('th', null, 'MAC'), h('th', null, 'IP'), h('th', null, 'Nom'), h('th'))),
          h('tbody', null, leases.map(l => h('tr', null, h('td', { class: 'vmnet-mono' }, l.mac), h('td', { class: 'vmnet-mono' }, l.ip), h('td', null, l.hostname || '—'),
            h('td', null, resv.some(r => r.mac === l.mac) ? h('span', { class: 'vmnet-muted' }, 'réservée') : h('button', {
              class: 'vmnet-link-btn', type: 'button', onclick: async () => {
                if (await VMNet.run('add_dhcp_host', { net: n.name, mac: l.mac, ip: l.ip, hostname: l.hostname }, 'Adresse réservée.')) swap();
              }
            }, 'Rendre fixe'))))))
          : h('p', { class: 'vmnet-muted' }, 'Aucun bail actif.'),
        h('div', { class: 'vmnet-actions' }, h('button', {
          class: 'vmnet-btn vmnet-primary', type: 'button', onclick: async () => {
            const r = await VMNet.dlg.addReservation(n);
            if (r) swap();
          }
        }, '+ Ajouter une réservation'))
      );
    };
    const holder = h('div', null, render());
    const swap = () => { holder.replaceChildren(render()); };
    await VMNet.modal({ title: `DHCP du réseau « ${net.name} »`, body: holder, wide: true });
  };

  VMNet.dlg.addReservation = async function (n, mac, name) {
    const v = await VMNet.form({
      title: `Nouvelle réservation dans « ${n.name} »`,
      intro: `Sous-réseau ${n.subnet}. La machine qui a cette adresse MAC recevra toujours la même IP.`,
      fields: [
        { name: 'mac', label: 'Adresse MAC', value: mac || '', placeholder: '52:54:00:12:34:56' },
        { name: 'ip', label: 'Adresse IP', value: '', placeholder: 'ex. ' + (cidr(n.subnet) ? n2ip(cidr(n.subnet).net + 10) : '10.10.10.10') },
        { name: 'hostname', label: 'Nom d’hôte', value: name || '', placeholder: 'facultatif' }
      ],
      validate: v => !/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/i.test(v.mac) ? 'Adresse MAC invalide.' : (ip2n(v.ip) === null ? 'Adresse IP invalide.' : ''),
      submit: 'Réserver',
      send: v => ['add_dhcp_host', { net: n.name, ...v }, 'Réservation ajoutée.']
    });
    return v || null;
  };

  VMNet.dlg.dns = async function (net) {
    const render = () => {
      const n = (VMNet.state.networks || []).find(x => x.name === net.name) || net;
      const list = n.dns.hosts || [];
      return h('div', null,
        h('p', { class: 'vmnet-p' }, n.dns.domain
          ? `Domaine : ${n.dns.domain}. Les noms ci-dessous répondent aussi en « nom.${n.dns.domain} ».`
          : 'Aucun domaine défini : les noms répondent sans suffixe. Vous pouvez en définir un dans les réglages du réseau.'),
        h('p', { class: 'vmnet-muted' }, 'Les machines qui reçoivent leur adresse par DHCP sont aussi enregistrées automatiquement avec leur nom d’hôte.'),
        list.length ? h('table', { class: 'vmnet-table' },
          h('thead', null, h('tr', null, h('th', null, 'Nom'), h('th', null, 'IP'), h('th'))),
          h('tbody', null, list.map(d => h('tr', null, h('td', null, d.name), h('td', { class: 'vmnet-mono' }, d.ip),
            h('td', null, h('button', {
              class: 'vmnet-link-btn vmnet-danger-text', type: 'button', onclick: async () => {
                if (await VMNet.run('del_dns_host', { net: n.name, ip: d.ip, hostname: d.name }, 'Entrée supprimée.')) swap();
              }
            }, 'Supprimer'))))))
          : h('p', { class: 'vmnet-muted' }, 'Aucune entrée manuelle.'),
        h('div', { class: 'vmnet-actions' }, h('button', {
          class: 'vmnet-btn vmnet-primary', type: 'button', onclick: async () => {
            const v = await VMNet.form({
              title: 'Nouvelle entrée DNS',
              fields: [
                { name: 'hostname', label: 'Nom', placeholder: 'nas' },
                { name: 'ip', label: 'Adresse IP', placeholder: cidr(n.subnet) ? n2ip(cidr(n.subnet).net + 20) : '' }
              ],
              validate: v => !/^[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/.test(v.hostname) ? 'Nom invalide.' : (ip2n(v.ip) === null ? 'Adresse IP invalide.' : ''),
              submit: 'Ajouter',
              send: v => ['add_dns_host', { net: n.name, ...v }, 'Entrée DNS ajoutée.']
            });
            if (v) swap();
          }
        }, '+ Ajouter une entrée'))
      );
    };
    const holder = h('div', null, render());
    const swap = () => holder.replaceChildren(render());
    await VMNet.modal({ title: `DNS interne du réseau « ${net.name} »`, body: holder, wide: true });
  };

  VMNet.dlg.router = async function (existing) {
    const e = existing || null;
    const v = await VMNet.form({
      title: e ? `Routeur « ${e.label} »` : 'Nouveau routeur virtuel',
      intro: e ? null : 'Le routeur est un petit conteneur Docker (Alpine + dnsmasq). Reliez-le ensuite à vos réseaux : il route entre eux, fournit l’accès Internet et, pour les réseaux « Niveau 2 », le DHCP et le DNS. La première création télécharge l’image de base (Internet nécessaire).',
      fields: [
        { name: 'label', label: 'Nom', value: e ? e.label : 'Routeur', placeholder: 'Routeur' },
        { name: 'nat', label: 'Accès Internet (NAT) pour les réseaux reliés', type: 'checkbox', value: e ? e.nat : true },
        { name: 'forward', label: 'Autoriser le trafic entre les réseaux reliés', type: 'checkbox', value: e ? e.forward : true }
      ],
      submit: e ? 'Enregistrer' : 'Créer',
      send: v => e ? ['update_router', { id: e.rid, ...v }, 'Routeur mis à jour.'] : ['create_router', v, 'Routeur créé.']
    });
    return v || null;
  };

  /** Relie un élément (VM, conteneur, routeur) à un réseau ou pont. */
  VMNet.dlg.link = async function (sourceId, targetId) {
    const src = VMNet.find(sourceId);
    const tgt = VMNet.find(targetId);
    if (!src || !tgt) return null;
    const tName = VMNet.targetLabel(targetId);
    const tNet = tgt.kind === 'net' ? tgt.obj : null;
    if (tNet && !tNet.active) { VMNet.toast(`Le réseau « ${tNet.name} » est arrêté : démarrez-le d’abord.`, 'error'); return null; }
    if (src.kind === 'vm') {
      const running = src.obj.state === 'running';
      const canReserve = tNet && tNet.subnet && tNet.services_by !== 'none';
      const v = await VMNet.form({
        title: `Relier « ${src.obj.name} » à « ${tName} »`,
        intro: (running ? 'La VM est allumée : la carte réseau est ajoutée à chaud (et enregistrée pour les prochains démarrages).' : 'Une carte réseau sera ajoutée à la VM.') +
          (tNet && tNet.subnet ? ` Sous-réseau : ${tNet.subnet}.` : ''),
        fields: [
          { name: 'model', label: 'Modèle de carte', type: 'select', value: 'virtio', options: [{ value: 'virtio', label: 'virtio (recommandé)' }, { value: 'e1000', label: 'e1000 (compatibilité)' }, { value: 'rtl8139', label: 'rtl8139 (ancien)' }] },
          canReserve ? { name: 'fixed', label: 'Donner une IP fixe à cette VM (réservation DHCP)', type: 'checkbox', value: false } : null,
          canReserve ? { name: 'reserve_ip', label: 'IP fixe', placeholder: n2ip(cidr(tNet.subnet).net + 10), show: v => v.fixed } : null
        ].filter(Boolean),
        validate: v => (v.fixed && ip2n(v.reserve_ip) === null) ? 'Adresse IP invalide.' : '',
        submit: 'Relier',
        send: v => ['link_vm', { vm: src.obj.name, target: targetId, model: v.model, reserve_ip: v.fixed ? v.reserve_ip : '' }, r => `VM reliée (MAC ${r.mac}).`]
      });
      return v || null;
    }
    if (src.kind === 'ct') {
      const v = await VMNet.form({
        title: `Relier le conteneur « ${src.obj.name} » à « ${tName} »`,
        intro: tNet
          ? `Le conteneur reçoit une deuxième interface dans ${tNet.subnet} et peut parler directement aux VM.` + (tNet.docker_range ? ` Plage Docker : ${tNet.docker_range}.` : '')
          : 'Le conteneur est relié au réseau Docker personnalisé créé par Unraid pour ce pont.',
        fields: [{ name: 'ip', label: 'Adresse IP', placeholder: 'automatique' }],
        validate: v => (v.ip && ip2n(v.ip) === null) ? 'Adresse IP invalide.' : '',
        submit: 'Relier',
        send: v => ['link_container', { container: src.obj.name, target: targetId, ip: v.ip }, r => `Conteneur relié${r.ip ? ' (' + r.ip + ')' : ''}.`]
      });
      return v || null;
    }
    if (src.kind === 'rt') {
      if (!tNet) { VMNet.toast('Un routeur se relie à un réseau virtuel, pas à br0 ni à un VLAN.', 'error'); return null; }
      const v = await VMNet.form({
        title: `Relier le routeur « ${src.obj.label} » à « ${tName} »`,
        intro: tNet.mode === 'l2'
          ? 'Ce réseau n’a pas de services : le routeur deviendra sa passerelle et lui fournira DHCP et DNS.'
          : 'Le routeur aura une adresse dans ce réseau. La passerelle des VM reste Unraid : les machines des réseaux « Niveau 2 » derrière le routeur pourront joindre ce réseau ; dans l’autre sens, il faudra ajouter une route dans les VM (le panneau du lien indique la commande).',
        fields: [{ name: 'ip', label: 'Adresse du routeur', placeholder: 'automatique' }],
        validate: v => (v.ip && ip2n(v.ip) === null) ? 'Adresse IP invalide.' : '',
        submit: 'Relier',
        send: v => ['link_router', { id: src.obj.rid, target: targetId, ip: v.ip }, r => `Routeur relié (${r.ip}).`]
      });
      return v || null;
    }
    return null;
  };

  /* ---------------- Actions simples ---------------- */

  VMNet.act.deleteNetwork = async n => {
    if (await VMNet.confirm('Supprimer le réseau', `Supprimer le réseau « ${n.name} » ? Les conteneurs et routeurs reliés seront détachés. Les VM doivent être déconnectées avant.`, true))
      return VMNet.run('delete_network', { name: n.name }, 'Réseau supprimé.');
  };
  VMNet.act.netOp = (n, op) => VMNet.run('network_op', { name: n.name, op }, {
    start: 'Réseau démarré.', stop: 'Réseau arrêté.', autostart_on: 'Démarrage automatique activé.', autostart_off: 'Démarrage automatique désactivé.'
  }[op]);
  VMNet.act.stopNetwork = async n => {
    if (await VMNet.confirm('Arrêter le réseau', `Arrêter « ${n.name} » ? Les VM et conteneurs reliés perdront la connexion à ce réseau jusqu’à son redémarrage.`))
      return VMNet.act.netOp(n, 'stop');
  };
  VMNet.act.unlinkVm = async (vm, iface) => {
    if (await VMNet.confirm('Déconnecter la VM', `Retirer la carte réseau ${iface.mac} de « ${vm.name} » (réseau ${VMNet.targetLabel(iface.target || iface.source)}) ?`, true))
      return VMNet.run('unlink_vm', { vm: vm.name, mac: iface.mac }, 'Carte réseau retirée.');
  };
  VMNet.act.unlinkCt = async (ct, link) => {
    if (await VMNet.confirm('Déconnecter le conteneur', `Retirer « ${ct.name} » du réseau ${VMNet.targetLabel(link.target)} ?`, true))
      return VMNet.run('unlink_container', { container: ct.name, target: link.target }, 'Conteneur déconnecté.');
  };
  VMNet.act.unlinkRt = async (rt, link) => {
    if (await VMNet.confirm('Déconnecter le routeur', `Retirer « ${rt.label} » du réseau ${VMNet.targetLabel(link.target)} ?`, true))
      return VMNet.run('unlink_router', { id: rt.rid, target: link.target }, 'Routeur déconnecté.');
  };
  VMNet.act.deleteRouter = async rt => {
    if (await VMNet.confirm('Supprimer le routeur', `Supprimer « ${rt.label} » et son conteneur ?`, true))
      return VMNet.run('delete_router', { id: rt.rid }, 'Routeur supprimé.');
  };
  VMNet.act.reapply = () => VMNet.run('reapply', {}, r => r.report && r.report.length ? 'Réappliqué : ' + r.report.join(' · ') : 'Tout est déjà en place.');

  /* ---------------- Démarrage ---------------- */

  function boot() {
    document.querySelectorAll('.vmnet').forEach(el => el.classList.toggle('vmnet-dark', isDark()));
    VMNet.refresh();
    // Rafraîchissement léger toutes les 20 s quand la page est visible et qu'aucune fenêtre n'est ouverte.
    setInterval(() => {
      if (document.visibilityState === 'visible' && !document.querySelector('.vmnet-overlay') && !VMNet.dragging) VMNet.refresh();
    }, 20000);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else setTimeout(boot, 0);
})();

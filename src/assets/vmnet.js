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
      isolated: 'Isolé', nat: 'NAT (Internet)', route: 'Routé', l2: 'Niveau 2', lan: 'Réseau local (Wi-Fi)', bridge: 'Pont', other: 'Avancé'
    })[mode] || mode;
  };
  VMNet.modeHelp = {
    isolated: 'Les VM se voient entre elles et voient Unraid. Pas d’accès Internet.',
    nat: 'Les VM accèdent à Internet via Unraid. Le reste du réseau local ne les voit pas.',
    route: 'Les VM sont joignables depuis le réseau local (ajoutez une route statique vers ce sous-réseau sur votre box).',
    l2: 'Simple « câble virtuel » sans aucun service. À utiliser avec un routeur virtuel qui fournit DHCP/DNS.',
    lan: 'Les VM ont leur propre IP sur votre réseau local (comme br0), alors qu’Unraid est en Wi-Fi.'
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
      if (okMsg) VMNet.say(typeof okMsg === 'function' ? okMsg(res) : okMsg);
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
    if (id === 'px') return { kind: 'px', obj: st.proxy };
    if (id.startsWith('wifi:')) { const w = (st.uplink || {}).wifi_direct; return w && 'wifi:' + w.dev === id ? { kind: 'wifi', obj: w } : null; }
    const [kind] = id.split(':');
    const lists = { net: st.networks, br: st.bridges, vm: st.vms, ct: st.containers, rt: st.routers };
    const obj = (lists[kind] || []).find(o => o.id === id);
    return obj ? { kind, obj } : null;
  };

  VMNet.targetLabel = function (target) {
    const f = VMNet.find(target);
    if (!f) return target.startsWith('wifi:') ? target.slice(5) + ' (Wi-Fi direct)' : target.replace(/^(net|br):/, '');
    if (f.kind === 'wifi') return f.obj.dev + ' (Wi-Fi direct)';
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
    const long = type === 'error' || type === 'warn';
    setTimeout(() => t.classList.add('vmnet-hide'), long ? 10000 : 4000);
    setTimeout(() => t.remove(), long ? 10600 : 4600);
  };
  /** Message de réussite : texte, ou {msg, type} (« warn » pour un changement appliqué au prochain démarrage). */
  VMNet.say = function (m) {
    if (!m) return;
    if (typeof m === 'object') VMNet.toast(m.msg, m.type || 'ok');
    else VMNet.toast(m, 'ok');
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
      const first = box.querySelector('input:not([type=checkbox]):not([disabled]), select, textarea');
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
   * Formulaire générique. fields : [{name,label,type,value,options,placeholder,help,show(values),disabled,rows}]
   * type : text (défaut), select, checkbox, textarea, info.
   * Renvoie les valeurs saisies ou null si annulé. validate(values) peut renvoyer un message d'erreur.
   * change(values, ui) est appelé à chaque saisie ; ui.set(nom, valeur), ui.help(nom, texte), ui.placeholder(nom, texte).
   * send(values) => [action, données, message] envoie au serveur sans fermer le formulaire en cas d'erreur.
   */
  VMNet.form = function ({ title, intro, fields, submit, validate, wide, send, change }) {
    let sending = false;
    const inputs = {};
    const rows = {};
    const helps = {};
    const err = h('div', { class: 'vmnet-form-error' });
    const values = () => {
      const v = {};
      for (const [k, el] of Object.entries(inputs)) v[k] = el.type === 'checkbox' ? el.checked : (el.tagName === 'TEXTAREA' ? el.value : el.value.trim());
      return v;
    };
    const ui = {
      set: (k, val) => { if (!inputs[k]) return; if (inputs[k].type === 'checkbox') inputs[k].checked = !!val; else inputs[k].value = val; },
      help: (k, txt) => { if (helps[k]) helps[k].textContent = txt || ''; },
      placeholder: (k, txt) => { if (inputs[k]) inputs[k].placeholder = txt || ''; }
    };
    let changing = false;
    const refreshVisibility = () => {
      if (change && !changing) { changing = true; try { change(values(), ui); } finally { changing = false; } }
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
            f.options.map(o => h('option', { value: o.value, selected: String(o.value) === String(f.value), disabled: !!o.disabled }, o.label)));
        } else if (f.type === 'checkbox') {
          input = h('input', { type: 'checkbox', name: f.name, checked: !!f.value, disabled: f.disabled });
        } else if (f.type === 'textarea') {
          input = h('textarea', { name: f.name, rows: f.rows || 8, placeholder: f.placeholder || '', spellcheck: 'false', class: 'vmnet-code', wrap: 'off' });
          input.value = f.value ?? '';
        } else {
          input = h('input', { type: 'text', name: f.name, value: f.value ?? '', placeholder: f.placeholder || '', disabled: f.disabled, autocomplete: 'off', spellcheck: 'false' });
        }
        inputs[f.name] = input;
        input.addEventListener('change', refreshVisibility);
        input.addEventListener('input', refreshVisibility);
        helps[f.name] = h('small', null, f.help || '');
        const row = f.type === 'checkbox'
          ? h('label', { class: 'vmnet-row vmnet-row-check' }, input, h('span', null, f.label), helps[f.name])
          : h('label', { class: 'vmnet-row' + (f.type === 'textarea' ? ' vmnet-row-wide' : '') }, h('span', { class: 'vmnet-lbl' }, f.label), input, helps[f.name]);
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
              if (okMsg) VMNet.say(typeof okMsg === 'function' ? okMsg(res) : okMsg);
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

  VMNet.dlg.network = async function (existing, preset) {
    const st = VMNet.state || {};
    const e = existing || null;
    const pre = preset || {};
    const up = st.uplink || {};
    const ipv = (s) => s === '' || ip2n(s) !== null;
    const mode0 = e ? e.mode : (pre.mode || 'isolated');
    let lastMode = mode0;
    const lanBox = h('div', { class: 'vmnet-info-box' });
    const v = await VMNet.form({
      title: e ? `Modifier le réseau « ${e.name} »` : 'Nouveau réseau virtuel',
      wide: true,
      intro: e && (e.active ? 'Le réseau sera redémarré pour appliquer les changements ; les VM allumées sont rebranchées automatiquement.' : null),
      fields: [
        { name: 'name', label: 'Nom', value: e ? e.name : (pre.name || ''), placeholder: 'lab', disabled: !!e, help: 'Lettres, chiffres, « - » et « _ ».' },
        {
          name: 'mode', label: 'Type', type: 'select', value: mode0,
          options: ['isolated', 'nat', 'route', 'l2', 'lan'].map(m => ({ value: m, label: VMNet.modeLabel(m) + ' — ' + VMNet.modeHelp[m], disabled: m === 'lan' && !up.lan_suggest && !(e && e.mode === 'lan') }))
        },
        { name: 'laninfo', type: 'info', value: lanBox, show: v => v.mode === 'lan' },
        { name: 'subnet', label: 'Sous-réseau', value: e ? e.subnet : (mode0 === 'lan' ? up.lan_suggest : VMNet.suggestSubnet(st)), placeholder: '10.10.10.0/24' },
        { name: 'host_ip', label: 'Passerelle (Unraid)', value: e ? e.host_ip : '', placeholder: 'automatique (1re adresse du sous-réseau)', show: v => v.mode !== 'l2', help: 'Adresse d’Unraid dans ce réseau : passerelle, DHCP et DNS.' },
        { name: 'dhcp_enabled', label: 'Serveur DHCP (distribue les adresses automatiquement)', type: 'checkbox', value: e ? e.dhcp.enabled : true },
        { name: 'dhcp_start', label: 'Début de plage DHCP', value: e ? e.dhcp.start : '', placeholder: 'automatique', show: v => v.dhcp_enabled },
        { name: 'dhcp_end', label: 'Fin de plage DHCP', value: e ? e.dhcp.end : '', placeholder: 'automatique', show: v => v.dhcp_enabled },
        { name: 'domain', label: 'Domaine DNS interne', value: e ? e.dns.domain : '', placeholder: 'lab.lan (facultatif)', help: 'Les machines seront joignables par « nom.domaine ».' },
        { name: 'docker_range', label: 'Plage pour les conteneurs Docker', value: e ? e.docker_range : '', placeholder: 'automatique (fin du sous-réseau)' },
        { name: 'description', label: 'Description', value: e ? e.description : '', placeholder: 'facultatif' },
        { name: 'autostart', label: 'Démarrer automatiquement avec Unraid', type: 'checkbox', value: e ? e.autostart : true },
        { name: 'l2info', type: 'info', value: 'En mode « Niveau 2 », reliez ensuite un routeur virtuel à ce réseau : c’est lui qui fournira DHCP et DNS.', show: v => v.mode === 'l2' }
      ],
      change: (v, ui) => {
        // Changement de type : on propose un sous-réseau adapté (une partie du réseau local pour « lan »).
        if (!e && v.mode !== lastMode) {
          if (v.mode === 'lan' && up.lan_suggest) ui.set('subnet', up.lan_suggest);
          else if (lastMode === 'lan') ui.set('subnet', VMNet.suggestSubnet(st));
          lastMode = v.mode;
        }
        const c = cidr(v.subnet);
        const range = c ? `${n2ip(c.net + 1)} à ${n2ip(c.bcast - 1)}` : 'cette plage';
        lanBox.replaceChildren(
          h('p', null, h('strong', null, 'Une vraie IP sur votre réseau local, même en Wi-Fi. '),
            `Un pont Wi-Fi est impossible (la borne n’accepte qu’une adresse matérielle par appareil). Ici, Unraid réserve une petite plage de votre réseau local (${up.ip ? up.ip.split('/')[0].replace(/\.\d+$/, '.x') : 'LAN'}), la route vers les VM et répond à leur place sur le Wi-Fi : votre Mac, votre téléphone et la box les joignent directement.`),
          h('p', null, h('strong', null, 'Important : '), `vérifiez que la box ne distribue pas ${range} (plage DHCP de la box), sinon deux appareils pourraient avoir la même adresse.`),
          h('p', { class: 'vmnet-muted' }, 'Limite : la découverte automatique (diffusion, mDNS, Steam Remote Play « auto ») ne traverse pas ; ajoutez la machine par son IP. Avec un câble branché sur br0, préférez br0.'));
      },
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
    // Glisser une VM sur « LAN / Internet » : Wi-Fi direct.
    const w = ((VMNet.state || {}).uplink || {}).wifi_direct;
    if (targetId === 'uplink' && w) targetId = 'wifi:' + w.dev;
    const src = VMNet.find(sourceId);
    const tgt = VMNet.find(targetId);
    if (!src || !tgt) return null;
    const tName = VMNet.targetLabel(targetId);
    const tNet = tgt.kind === 'net' ? tgt.obj : null;
    if (tNet && !tNet.active) { VMNet.toast(`Le réseau « ${tNet.name} » est arrêté : démarrez-le d’abord.`, 'error'); return null; }
    if (src.kind === 'vm') return VMNet.dlg.addNic(src.obj, targetId);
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

  /* ---------------- Cartes réseau des VM ---------------- */

  /** Wi-Fi direct proposé ? (Unraid en Wi-Fi 7.1+ : interface shim-wlan0) */
  const wifiDirect = st => ((st.uplink || {}).wifi_direct) || null;
  const isWifiTarget = t => typeof t === 'string' && t.startsWith('wifi:');
  const bridgeOf = id => (VMNet.find(id) || {}).obj || null;

  /**
   * Réseaux et ponts qu'une carte de VM peut rejoindre, comme la liste « Source réseau » d'Unraid :
   * tous les ponts (y compris le Wi-Fi), le réseau local d'abord. noWifi : pas de Wi-Fi direct (changement de réseau).
   */
  function nicTargets(st, exclude, noWifi) {
    const opts = [{ value: '', label: 'Choisir…' }];
    const brName = n => n.bridge ? `${n.name} (${n.bridge})` : n.name;
    (st.networks || []).filter(n => n.mode === 'lan' && 'net:' + n.name !== exclude).forEach(n => opts.push({
      value: 'net:' + n.name, label: `🏠 ${brName(n)} — sa propre IP sur le réseau local (${n.subnet}, via Wi-Fi)` + (n.active ? '' : ' — arrêté'), disabled: !n.active }));
    const w = wifiDirect(st);
    if (w && !noWifi && 'wifi:' + w.dev !== exclude) opts.push(w.available
      ? { value: 'wifi:' + w.dev, label: `🏠 ${w.dev} — Wi-Fi direct, comme dans Unraid : sa propre IP sur le réseau local (IP fixe, une seule VM allumée à la fois)` }
      : { value: 'wifi:' + w.dev, label: `${w.dev} — Wi-Fi direct indisponible (${w.reason})`, disabled: true });
    (st.bridges || []).filter(b => b.id !== exclude).forEach(b => opts.push(b.link
      ? { value: b.id, label: `🏠 ${VMNet.targetLabel(b.id)} — sa propre IP sur le réseau local (câble, IP donnée par la box)` }
      : { value: b.id, label: `${VMNet.targetLabel(b.id)} — pont sur le port Ethernet (pas de câble branché pour l’instant)` }));
    (st.networks || []).filter(n => n.mode !== 'lan' && 'net:' + n.name !== exclude).forEach(n => opts.push({
      value: 'net:' + n.name, label: brName(n) + ' — ' + VMNet.modeLabel(n.mode) + (n.subnet ? ' (' + n.subnet + ')' : '') + (n.active ? '' : ' — arrêté'), disabled: !n.active }));
    return opts;
  }

  /** Avertissement quand on choisit un pont dont le port n'a pas de câble. */
  function noCableBox(st, target) {
    const b = target && target.startsWith('br:') ? bridgeOf(target) : null;
    if (!b || b.link) return null;
    return h('p', { class: 'vmnet-warn-box' }, `${VMNet.targetLabel(target)} n’a pas de câble branché : la carte sera ajoutée, mais la VM n’aura pas de réseau par là tant qu’un câble n’est pas branché sur le port Ethernet.` +
      (wifiDirect(st) && wifiDirect(st).available ? ' Pour le réseau local via le Wi-Fi, choisissez plutôt le Wi-Fi direct ou un réseau « Réseau local (Wi-Fi) ».' : ''));
  }

  /** Encadré expliquant le Wi-Fi direct. */
  function wifiBox(st, vm) {
    const w = wifiDirect(st);
    if (!w) return null;
    const net = (st.uplink || {});
    const users = Object.keys(w.vms || {}).filter(x => x !== vm.name);
    return h('div', { class: 'vmnet-info-box' },
      h('p', null, h('strong', null, 'Wi-Fi direct (comme « wlan0 » dans le formulaire VM d’Unraid). '),
        `La VM partage le Wi-Fi d’Unraid et a sa propre IP sur votre réseau local (${net.ip && cidr(net.ip) ? n2ip(cidr(net.ip).net) + '/' + net.ip.split('/')[1] : 'celui de la box'}).`),
      h('p', null, '• IP fixe obligatoire, à régler aussi dans la VM (la box ne lui donnera pas d’adresse) : le plugin vous indique quoi mettre après l’ajout ;'),
      h('p', null, '• une seule VM allumée à la fois en Wi-Fi direct' + (users.length ? ` (déjà configuré pour : ${users.join(', ')})` : '') + ' ;'),
      h('p', null, '• le plugin déclare cette IP sur Unraid (shim-wlan0) et la remet après une reconnexion du Wi-Fi.'));
  }

  /** Après l'ajout en Wi-Fi direct : ce qu'il faut régler dans la VM. */
  VMNet.dlg.wifiStatic = function (vmName, s) {
    const row = (k, v) => h('tr', null, h('th', null, k), h('td', null, h('code', null, v)));
    return VMNet.modal({
      title: `Réglages réseau à faire dans « ${vmName} »`,
      body: h('div', null,
        h('p', { class: 'vmnet-p' }, 'En Wi-Fi direct, la box ne donne pas d’adresse à la VM : réglez ces valeurs dans le système de la VM (adresse IPv4 manuelle).'),
        h('table', { class: 'vmnet-table vmnet-kv' }, row('Adresse IP', s.ip), row('Masque', `${s.mask} (/${s.prefix})`), row('Passerelle', s.gw), row('DNS', s.dns)),
        h('p', { class: 'vmnet-muted vmnet-small' }, 'Windows : Paramètres → Réseau → Ethernet → Attribution d’IP → Manuelle. Linux (NetworkManager) :'),
        h('pre', { class: 'vmnet-pre' }, `nmcli con mod "$(nmcli -g NAME con show --active | head -1)" ipv4.method manual ipv4.addresses ${s.ip}/${s.prefix} ipv4.gateway ${s.gw} ipv4.dns ${s.dns}\nnmcli con up "$(nmcli -g NAME con show --active | head -1)"`))
    });
  };

  /** Carte Wi-Fi direct ajoutée hors du plugin (formulaire d'Unraid) : indiquer son IP fixe. */
  VMNet.dlg.wifiIp = async function (vm, iface) {
    const st = VMNet.state || {};
    const w = wifiDirect(st) || {};
    const r = await VMNet.form({
      title: `IP de « ${vm.name} » en Wi-Fi direct`,
      intro: 'Indiquez l’IP fixe réglée dans la VM : le plugin la déclare sur Unraid (shim-wlan0), sans quoi la VM ne reçoit rien.',
      fields: [{ name: 'ip', label: 'IP fixe de la VM', value: iface.ip || w.suggest || '', placeholder: w.suggest || '192.168.1.50' }],
      validate: v => ip2n(v.ip) === null ? 'Adresse IP invalide.' : '',
      submit: 'Enregistrer',
      send: v => ['wifi_set_ip', { vm: vm.name, ip: v.ip }, 'IP enregistrée.']
    });
    if (r && r.static) await VMNet.dlg.wifiStatic(vm.name, r.static);
    return r;
  };

  /** Encadré « réseau local » : comment obtenir une IP de la box selon la connexion d'Unraid. */
  function lanHint(st, onCreate) {
    const up = st.uplink || {};
    const hasLan = (st.networks || []).some(n => n.mode === 'lan') || (st.bridges || []).some(b => b.link);
    if (hasLan || !up.wifi) return null;
    const w = up.wifi_direct && up.wifi_direct.available ? up.wifi_direct : null;
    return h('div', { class: 'vmnet-info-box' },
      h('p', null, h('strong', null, 'Une IP sur votre réseau local ? '),
        'Unraid est en Wi-Fi et br0 n’a pas de câble (le Wi-Fi n’accepte qu’une adresse matérielle par appareil). ' + (w ? 'Trois solutions :' : 'Deux solutions :')),
      w ? h('p', null, `• « ${w.dev} — Wi-Fi direct » dans la liste ci-dessous, comme dans Unraid : une seule VM allumée à la fois, avec une IP fixe ;`) : null,
      h('p', null, '• créer un réseau « Réseau local (Wi-Fi) » : plusieurs VM, IP données par DHCP dans une petite plage de votre réseau (' + (up.lan_suggest || 'une petite plage') + '), joignables depuis votre Mac et la box ;'),
      h('p', null, '• ou brancher un câble réseau sur le NUC : br0 donnera alors aux VM une IP de la box, avec la découverte automatique.'),
      up.lan_suggest && onCreate ? h('p', null, h('button', { type: 'button', class: 'vmnet-btn vmnet-sm vmnet-lan-btn', onclick: onCreate }, 'Créer le réseau local via Wi-Fi')) : null);
  }

  function modelOptions(vm) {
    const cur = (vm.ifaces.find(i => i.model && i.model !== '-') || {}).model;
    return [
      { value: 'auto', label: cur ? `Comme les autres cartes de la VM (${cur})` : 'Automatique (virtio)' },
      { value: 'virtio-net', label: 'virtio-net — rapide (Linux, ou Windows avec les pilotes virtio)' },
      { value: 'e1000', label: 'e1000 — compatible partout (Windows sans pilotes virtio)' },
      { value: 'e1000e', label: 'e1000e' },
      { value: 'rtl8139', label: 'rtl8139 — très ancien' },
      { value: 'vmxnet3', label: 'vmxnet3 — VM venant de VMware' }
    ];
  }

  function canReserveOn(st, target) {
    const n = (st.networks || []).find(x => 'net:' + x.name === target);
    return n && n.subnet && n.services_by !== 'none' ? n : null;
  }

  const nicDone = r => r.pending
    ? { msg: `Carte réseau ajoutée à la configuration : elle sera active au prochain démarrage de la VM (${r.reason}).`, type: 'warn' }
    : r.wifi ? `Carte Wi-Fi direct ajoutée (IP ${r.static.ip}).` : `Carte réseau ajoutée (${r.model}, MAC ${r.mac}).`;

  /** Ajouter une carte réseau à une VM (target facultatif : réseau déjà choisi, par glisser-déposer). */
  VMNet.dlg.addNic = async function (vm, target) {
    const st = VMNet.state || {};
    const running = vm.state === 'running';
    let wantLan = false;
    // Réseau déjà choisi (glisser-déposer) : pas d'encadré.
    const hint = target ? null : lanHint(st, ev => { wantLan = true; ev.target.closest('.vmnet-modal').querySelector('.vmnet-x').click(); });
    const v = await VMNet.form({
      title: `Nouvelle carte réseau pour « ${vm.name} »`,
      intro: running
        ? 'La VM est allumée : la carte est branchée à chaud si la VM le permet. Sinon (machine q35 sans emplacement libre, GPU en passthrough…), elle est enregistrée et sera active au prochain démarrage de la VM.'
        : 'La carte sera active au prochain démarrage de la VM.',
      fields: [
        hint ? { name: 'lanhint', type: 'info', value: hint } : null,
        { name: 'target', label: 'Réseau', type: 'select', value: target || '', options: nicTargets(st, '') },
        wifiBox(st, vm) ? { name: 'wifiinfo', type: 'info', value: wifiBox(st, vm), show: v => isWifiTarget(v.target) } : null,
        { name: 'wifi_ip', label: 'IP fixe de la VM sur le réseau local', value: (wifiDirect(st) || {}).suggest || '', placeholder: (wifiDirect(st) || {}).suggest || '192.168.1.50',
          help: 'Une adresse libre de votre réseau, hors de la plage DHCP de la box si possible.', show: v => isWifiTarget(v.target) },
        ...(st.bridges || []).filter(b => !b.link).map(b => ({ name: 'nocable_' + b.name.replace(/\W/g, '_'), type: 'info', value: noCableBox(st, b.id), show: v => v.target === b.id })),
        { name: 'model', label: 'Modèle de carte', type: 'select', value: 'auto', options: modelOptions(vm),
          help: 'Windows sans pilotes virtio ne verra pas une carte virtio : choisissez alors e1000.' },
        { name: 'fixed', label: 'Donner une IP fixe à cette carte (réservation DHCP)', type: 'checkbox', value: false, show: v => !!canReserveOn(st, v.target) },
        { name: 'reserve_ip', label: 'IP fixe', placeholder: 'ex. 10.10.10.20', show: v => v.fixed && !!canReserveOn(st, v.target) }
      ].filter(Boolean),
      change: (v, ui) => {
        const n = canReserveOn(st, v.target);
        if (n) ui.placeholder('reserve_ip', n2ip(cidr(n.subnet).net + 10));
      },
      validate: v => {
        if (!v.target) return 'Choisissez un réseau.';
        if (isWifiTarget(v.target) && ip2n(v.wifi_ip) === null) return 'Indiquez l’IP fixe de la VM (ex. ' + ((wifiDirect(st) || {}).suggest || '192.168.1.50') + ').';
        if (v.fixed && canReserveOn(st, v.target) && ip2n(v.reserve_ip) === null) return 'Adresse IP invalide.';
        return '';
      },
      submit: 'Ajouter la carte',
      send: v => ['link_vm', { vm: vm.name, target: v.target, model: v.model,
        reserve_ip: isWifiTarget(v.target) ? v.wifi_ip : (v.fixed && canReserveOn(st, v.target) ? v.reserve_ip : '') }, nicDone]
    });
    if (v && v.wifi && v.static) await VMNet.dlg.wifiStatic(vm.name, v.static);
    if (wantLan) {
      // Création du réseau local via Wi-Fi, puis retour à la carte réseau avec ce réseau choisi.
      const r = await VMNet.dlg.network(null, { mode: 'lan', name: 'reseau-local' });
      if (r && r.name) return VMNet.dlg.addNic((VMNet.state.vms || []).find(x => x.name === vm.name) || vm, 'net:' + r.name);
      return null;
    }
    return v || null;
  };

  /** Changer le réseau d'une carte existante (même MAC, même modèle). */
  VMNet.dlg.moveNic = async function (vm, iface) {
    const st = VMNet.state || {};
    const running = vm.state === 'running';
    const from = VMNet.targetLabel(iface.target || iface.source);
    const v = await VMNet.form({
      title: `Changer le réseau de la carte ${iface.mac}`,
      intro: `« ${vm.name} » : la carte passe de « ${from} » au réseau choisi. Elle garde son adresse MAC et son modèle.` +
        (running ? ' La VM est allumée : le changement est fait à chaud si possible, sinon au prochain démarrage.' : ''),
      fields: [
        lanHint(st, null) ? { name: 'lanhint', type: 'info', value: h('p', { class: 'vmnet-muted vmnet-small' }, 'Pour une IP sur votre réseau local alors qu’Unraid est en Wi-Fi : créez d’abord un réseau « Réseau local (Wi-Fi) » (bouton « + Réseau »).') } : null,
        { name: 'target', label: 'Nouveau réseau', type: 'select', value: '', options: nicTargets(st, iface.target, true) },
        ...(st.bridges || []).filter(b => !b.link).map(b => ({ name: 'nocable_' + b.name.replace(/\W/g, '_'), type: 'info', value: noCableBox(st, b.id), show: v => v.target === b.id })),
        { name: 'fixed', label: 'Donner une IP fixe à cette carte dans le nouveau réseau', type: 'checkbox', value: false, show: v => !!canReserveOn(st, v.target) },
        { name: 'reserve_ip', label: 'IP fixe', placeholder: 'ex. 10.10.10.20', show: v => v.fixed && !!canReserveOn(st, v.target) }
      ].filter(Boolean),
      change: (v, ui) => {
        const n = canReserveOn(st, v.target);
        if (n) ui.placeholder('reserve_ip', n2ip(cidr(n.subnet).net + 10));
      },
      validate: v => {
        if (!v.target) return 'Choisissez le nouveau réseau.';
        if (v.fixed && canReserveOn(st, v.target) && ip2n(v.reserve_ip) === null) return 'Adresse IP invalide.';
        return '';
      },
      submit: 'Changer de réseau',
      send: v => ['move_vm_iface', { vm: vm.name, mac: iface.mac, target: v.target, reserve_ip: v.fixed && canReserveOn(st, v.target) ? v.reserve_ip : '' },
        r => r.pending ? { msg: `Changement enregistré : la carte passera sur le nouveau réseau au prochain démarrage de la VM (${r.reason}).`, type: 'warn' }
          : 'Carte déplacée sur le nouveau réseau.']
    });
    return v || null;
  };

  /** Libellé d'un changement de carte pas encore appliqué (VM allumée). */
  VMNet.pendingText = i => i.pending === 'add' ? 'au prochain démarrage'
    : i.pending === 'remove' ? 'retirée au prochain démarrage'
    : i.pending === 'move' ? '→ ' + VMNet.targetLabel(i.next_target) + ' au prochain démarrage' : '';

  /* ---------------- Frontends (proxy nginx) ---------------- */

  /** Ports d'un conteneur en texte court : « 8096, 8088→80, 1900/udp ». */
  VMNet.portsText = function (c, max) {
    const list = (c.ports || []).map(p =>
      (p.host_port && p.host_port !== String(p.port) ? p.host_port + '→' : '') + p.port + (p.proto !== 'tcp' ? '/' + p.proto : ''));
    if (max && list.length > max) return list.slice(0, max).join(', ') + ' +' + (list.length - max);
    return list.join(', ');
  };

  /** Pastilles des ports d'un conteneur ; un clic ouvre les actions du port (frontend, publication Docker). */
  VMNet.portChips = function (c) {
    const hostIp = ((VMNet.state || {}).proxy || {}).host_ip || 'Unraid';
    if (!c.ports || !c.ports.length) {
      return h('span', { class: 'vmnet-muted' }, c.network_mode === 'host' ? 'réseau de l’hôte (aucun port déclaré)' : 'aucun port déclaré');
    }
    return h('span', { class: 'vmnet-ports' }, c.ports.map(p => {
      const pub = p.host_port !== '';
      const cls = 'vmnet-port' + (p.came_back ? ' vmnet-port-back' : pub ? ' vmnet-port-pub' : p.unpublished ? ' vmnet-port-unpub' : '');
      const title = p.came_back ? `Retiré par le plugin mais publié à nouveau (mise à jour du modèle ?) : ${hostIp}:${p.host_port}`
        : pub ? `Publié par Docker : ${hostIp}:${p.host_port}`
        : p.unpublished ? `Publication Docker retirée par le plugin (était ${hostIp}:${p.was})` : 'Port interne, non publié sur Unraid';
      const tail = p.came_back ? ' ⚠ ' + p.host_port : pub ? (p.host_port === String(p.port) ? ' ⇢ Unraid' : ' ⇢ ' + p.host_port) : p.unpublished ? ' ⇢ retiré' : '';
      return h('button', { type: 'button', class: cls, title: title + ' — cliquer pour les actions', onclick: () => VMNet.dlg.port(c, p) },
        String(p.port) + (p.proto !== 'tcp' ? '/' + p.proto : ''), tail ? h('span', { class: 'vmnet-port-host' }, tail) : null);
    }));
  };

  /** Actions sur un port de conteneur. */
  VMNet.dlg.port = async function (c, p) {
    const hostIp = ((VMNet.state || {}).proxy || {}).host_ip || 'Unraid';
    const label = p.port + '/' + p.proto;
    const pub = p.host_port !== '';
    const canEdit = c.template && c.network_mode !== 'host';
    const lines = [];
    if (p.came_back) lines.push(h('p', { class: 'vmnet-warn-box' }, `Ce port avait été retiré par le plugin, mais il est de nouveau publié (${hostIp}:${p.host_port}) : le modèle du conteneur a sans doute été mis à jour par son auteur. Vous pouvez le retirer à nouveau.`));
    else if (pub) lines.push(h('p', { class: 'vmnet-p' }, `Publié par Docker : joignable directement sur `, h('strong', { class: 'vmnet-mono' }, `${hostIp}:${p.host_port}`), '.'));
    else if (p.unpublished) lines.push(h('p', { class: 'vmnet-p' }, `Publication Docker retirée par le plugin (était `, h('strong', { class: 'vmnet-mono' }, `${hostIp}:${p.was}`), '). Le port reste joignable depuis les réseaux du conteneur et par les frontends.'));
    else lines.push(h('p', { class: 'vmnet-p' }, 'Port interne : il n’est pas publié sur Unraid. Créez un frontend pour le rendre joignable depuis le réseau local.'));
    if ((pub || p.unpublished) && !canEdit) lines.push(h('p', { class: 'vmnet-muted vmnet-small' }, c.network_mode === 'host'
      ? 'Conteneur en réseau hôte : ses ports ne passent pas par Docker.'
      : 'Ce conteneur n’a pas de modèle Unraid (créé hors de l’onglet Docker) : sa publication ne peut pas être modifiée ici.'));
    const actions = [{ label: 'Fermer', value: null }];
    if (p.proto === 'tcp') actions.push({ label: 'Créer un frontend', value: 'frontend', primary: !(pub && canEdit) });
    if (canEdit && pub) actions.push({ label: p.came_back ? 'Retirer à nouveau' : 'Retirer la publication Docker', value: 'unpublish', primary: true });
    if (canEdit && p.unpublished && !pub) actions.push({ label: `Republier sur ${p.was}`, value: 'republish', primary: true });
    const choice = await VMNet.modal({ title: `Port ${label} de « ${c.name} »`, body: h('div', null, ...lines), actions });
    if (choice === 'frontend') return VMNet.dlg.frontend(null, { target: 'ct:' + c.name, target_port: p.port });
    if (choice === 'unpublish') return VMNet.act.unpublishPort(c, p);
    if (choice === 'republish') return VMNet.act.republishPort(c, p);
    return null;
  };

  VMNet.act.unpublishPort = async (c, p) => {
    const hostIp = ((VMNet.state || {}).proxy || {}).host_ip || 'Unraid';
    if (!await VMNet.confirm('Retirer la publication Docker',
      `Le port ${p.port} de « ${c.name} » ne sera plus publié sur ${hostIp}:${p.host_port}. Le conteneur est recréé à partir de son modèle Unraid (quelques secondes d’interruption) et le modèle est modifié (une copie est gardée). Vous pourrez republier le port à tout moment.`)) return null;
    return VMNet.run('unpublish_port', { container: c.name, port: p.port, proto: p.proto }, `Port ${p.port} retiré : « ${c.name} » a été recréé.`);
  };
  VMNet.act.republishPort = async (c, p) => {
    const hostIp = ((VMNet.state || {}).proxy || {}).host_ip || 'Unraid';
    if (!await VMNet.confirm('Republier le port',
      `Le port ${p.port} de « ${c.name} » sera de nouveau publié sur ${hostIp}:${p.was}. Le conteneur est recréé à partir de son modèle Unraid (quelques secondes d’interruption).`)) return null;
    return VMNet.run('republish_port', { container: c.name, port: p.port, proto: p.proto }, `Port ${p.port} republié sur ${p.was}.`);
  };

  VMNet.frontendTarget = r => r.target === 'ip' ? r.target_ip : r.target.slice(3);

  /** Adresse d'accès calculée côté interface (aperçu du formulaire). */
  function frontendUrl(v, hostIp) {
    const listen = parseInt(v.listen, 10);
    if (!listen) return '';
    if (v.type === 'tcp') return hostIp + ':' + listen;
    let host = (v.domain || '').trim().split(/[\s,;]+/)[0] || hostIp;
    if (host.startsWith('*.')) host = 'app' + host.slice(1);
    const scheme = v.https ? 'https' : 'http';
    const port = (scheme === 'http' && listen === 80) || (scheme === 'https' && listen === 443) ? '' : ':' + listen;
    let path = (v.path || '/').trim();
    if (!path.startsWith('/')) path = '/' + path;
    if (path !== '/') path = path.replace(/\/+$/, '') + '/';
    return scheme + '://' + host + port + path;
  }

  function suggestListen(st, want, exceptId) {
    const p = st.proxy || {};
    const busy = new Set((p.busy_ports || []).map(Number));
    (p.rules || []).forEach(r => { if (r.id !== exceptId && r.enabled) busy.add(+r.listen); });
    String(p.extra_ports || '').split(/[\s,;]+/).forEach(x => { if (x) busy.add(+x); });
    const cands = [];
    if (+want > 1024) cands.push(+want);
    for (let i = 8080; i < 9000; i++) cands.push(i);
    return cands.find(x => !busy.has(x)) || '';
  }

  VMNet.dlg.frontend = async function (existing, preset) {
    const st = VMNet.state || {};
    const p = st.proxy || {};
    if (!p.available) { VMNet.toast('Les frontends utilisent Docker : activez Docker dans Unraid.', 'error'); return null; }
    const e = existing || null;
    const pre = preset || {};
    const cts = st.containers || [];
    const vms = st.vms || [];
    const ctOf = t => cts.find(c => 'ct:' + c.name === t);
    const firstPort = t => {
      const c = ctOf(t);
      const tcp = c && (c.ports.find(x => x.proto === 'tcp' && x.host_port) || c.ports.find(x => x.proto === 'tcp'));
      return tcp ? String(tcp.port) : '';
    };
    // Port de l'application publié par Docker (et modifiable : conteneur avec modèle Unraid) ?
    const pubPort = (t, port) => {
      const c = ctOf(t);
      if (!c || !c.template || c.network_mode === 'host') return null;
      const x = c.ports.find(q => q.proto === 'tcp' && String(q.port) === String(port) && q.host_port !== '');
      return x ? x.host_port : null;
    };
    const portsHelp = t => {
      const c = ctOf(t);
      if (c) return c.ports.length ? 'Ports du conteneur : ' + VMNet.portsText(c) + '.' : 'Ce conteneur n’annonce aucun port : indiquez celui de l’application.';
      if (t && t.startsWith('vm:')) return 'Port de l’application dans la VM (ex. 80, 3389, 22).';
      return '';
    };
    const targetOpts = [{ value: '', label: 'Choisir…' }]
      .concat(cts.map(c => ({ value: 'ct:' + c.name, label: '📦 ' + c.name + (c.ports.length ? '  (' + VMNet.portsText(c, 4) + ')' : '') })))
      .concat(vms.map(v => ({ value: 'vm:' + v.name, label: '🖥 ' + v.name })))
      .concat([{ value: 'ip', label: 'Autre adresse IP…' }]);
    const target0 = e ? e.target : (pre.target || '');
    const tport0 = e ? String(e.target_port) : String(pre.target_port || firstPort(target0) || '');
    let lastTarget = target0;
    let lastTport = tport0;
    let listenTouched = !!e;
    let autoListen = e ? String(e.listen) : String(suggestListen(st, tport0));
    const preview = h('div', { class: 'vmnet-preview' });
    const v = await VMNet.form({
      title: e ? `Frontend « ${e.name} »` : 'Nouveau frontend',
      wide: true,
      intro: `Rend une application d’une VM ou d’un conteneur joignable depuis votre réseau local, en passant par Unraid (${p.host_ip}).`,
      fields: [
        { name: 'name', label: 'Nom', value: e ? e.name : (pre.name || (target0 ? target0.slice(3) : '')), placeholder: 'Jellyfin' },
        { name: 'target', label: 'Application', type: 'select', value: target0, options: targetOpts },
        { name: 'target_ip', label: 'Adresse IP de la cible', value: e ? e.target_ip : '', placeholder: '10.10.10.20', show: v => v.target === 'ip' },
        { name: 'target_port', label: 'Port de l’application', value: tport0, placeholder: '8096', help: portsHelp(target0) },
        { name: 'unpublish', label: 'Retirer la publication Docker de ce port', type: 'checkbox', value: false,
          show: v => !!pubPort(v.target, v.target_port),
          help: 'L’application ne sera plus joignable que par ce frontend, qui peut alors reprendre le même port. Le conteneur est recréé ; vous pourrez republier le port plus tard.' },
        { name: 'type', label: 'Type', type: 'select', value: e ? e.type : 'http', options: [
          { value: 'http', label: 'Site web (HTTP) — noms de domaine, chemins, HTTPS' },
          { value: 'tcp', label: 'TCP brut — SSH, RDP, base de données, serveur de jeu…' }] },
        { name: 'listen', label: 'Port sur Unraid', value: autoListen, placeholder: '8080',
          help: 'Le port à ouvrir depuis le réseau local. 80 et 443 sont pris par l’interface d’Unraid.' },
        { name: 'domain', label: 'Nom(s) de domaine', value: e ? e.domain : '', placeholder: 'facultatif — ex. jellyfin.lan', show: v => v.type === 'http',
          help: `Vide : accès par l’adresse d’Unraid. Avec un nom, déclarez-le vers ${p.host_ip} dans le DNS de votre box (ou dans /etc/hosts). Plusieurs noms : séparés par des espaces ; « *.lan » accepte tous les sous-domaines.` },
        { name: 'path', label: 'Chemin', value: e ? e.path : '/', placeholder: '/', show: v => v.type === 'http',
          help: 'Ex. « /films » : plusieurs applications peuvent partager un même port et un même nom, chacune sous son chemin.' },
        { name: 'keep_path', label: 'Transmettre le chemin à l’application (sinon il est retiré avant de lui parvenir)', type: 'checkbox', value: e ? e.keep_path : false,
          show: v => v.type === 'http' && v.path && v.path !== '/', help: 'À cocher si l’application est réglée pour fonctionner sous ce chemin (option « base URL »).' },
        { name: 'https', label: 'HTTPS (certificat auto-signé : le navigateur affichera un avertissement)', type: 'checkbox', value: e ? e.https : false, show: v => v.type === 'http' },
        { name: 'target_https', label: 'L’application elle-même écoute en HTTPS', type: 'checkbox', value: e ? e.target_https : false, show: v => v.type === 'http' },
        { name: 'enabled', label: 'Actif', type: 'checkbox', value: e ? e.enabled : true },
        { name: 'preview', type: 'info', value: preview }
      ],
      change: (v, ui) => {
        if (v.target !== lastTarget) {
          const fp = firstPort(v.target);
          if (fp) { ui.set('target_port', fp); v.target_port = fp; }
          if (!e && v.target && v.target !== 'ip' && (!v.name || v.name === lastTarget.slice(3))) ui.set('name', v.target.slice(3));
          lastTarget = v.target;
        }
        if (v.listen !== autoListen) listenTouched = true;
        const hp = pubPort(v.target, v.target_port);
        ui.help('unpublish', hp ? `Port publié aujourd’hui sur ${p.host_ip}:${hp}. Coché : le conteneur est recréé sans cette publication et le frontend peut reprendre le port ${hp}. Vous pourrez le republier plus tard.` : '');
        if (!listenTouched && v.unpublish && hp && v.listen !== hp) {
          // Même adresse qu'avant pour les utilisateurs : le frontend reprend le port publié.
          autoListen = hp;
          ui.set('listen', hp);
          v.listen = hp;
        } else if (!listenTouched && !v.unpublish && hp && v.listen === hp) {
          autoListen = String(suggestListen(st, v.target_port));
          ui.set('listen', autoListen);
          v.listen = autoListen;
        }
        if (!listenTouched && v.target_port !== lastTport) {
          autoListen = String(suggestListen(st, v.target_port));
          ui.set('listen', autoListen);
          v.listen = autoListen;
        }
        lastTport = v.target_port;
        ui.help('target_port', portsHelp(v.target));
        const url = frontendUrl(v, p.host_ip);
        const to = v.target ? (v.target === 'ip' ? (v.target_ip || '?') : v.target.slice(3)) + ':' + (v.target_port || '?') : '?';
        preview.replaceChildren(h('span', { class: 'vmnet-muted' }, 'Accès : '), h('strong', { class: 'vmnet-mono' }, url || '—'), h('span', { class: 'vmnet-muted' }, '  →  ' + to));
      },
      validate: v => {
        if (!v.name) return 'Donnez un nom.';
        if (!v.target) return 'Choisissez l’application à exposer.';
        if (v.target === 'ip' && ip2n(v.target_ip) === null) return 'Adresse IP de la cible invalide.';
        if (!/^\d{1,5}$/.test(v.target_port) || +v.target_port < 1 || +v.target_port > 65535) return 'Port de l’application invalide.';
        if (!/^\d{1,5}$/.test(v.listen) || +v.listen < 1 || +v.listen > 65535) return 'Port sur Unraid invalide.';
        const hp = pubPort(v.target, v.target_port);
        if (hp && +v.listen === +hp && !v.unpublish)
          return `Le port ${v.listen} est publié par Docker pour « ${v.target.slice(3)} » : cochez « Retirer la publication Docker » pour que le frontend le reprenne, ou choisissez un autre port.`;
        if (v.enabled && (p.busy_ports || []).includes(+v.listen) && !(e && +e.listen === +v.listen) && !(v.unpublish && hp && +v.listen === +hp))
          return `Le port ${v.listen} est déjà utilisé sur Unraid` + (+v.listen === 80 || +v.listen === 443 ? ' (interface web)' : '') + '.';
        return '';
      },
      submit: e ? 'Enregistrer' : 'Créer',
      send: v => {
        delete v.preview;
        if (!pubPort(v.target, v.target_port)) v.unpublish = false;
        return ['save_frontend', { ...v, id: e ? e.id : '' },
          r => (v.unpublish ? 'Publication Docker retirée. ' : '') + (r.state === 'ok' ? `Frontend prêt : ${r.url}` : r.state === 'off' ? 'Frontend enregistré (désactivé).' : `Enregistré, mais la cible est injoignable : ${r.error}`)];
      }
    });
    return v || null;
  };

  VMNet.dlg.proxyConfig = function () {
    const p = (VMNet.state || {}).proxy || {};
    return VMNet.form({
      title: 'Configuration nginx avancée',
      wide: true,
      intro: 'Pour ce que les règles ne couvrent pas. Ce texte est ajouté tel quel à la configuration générée, vérifié par nginx (« nginx -t ») puis appliqué. En cas d’erreur, rien n’est changé.',
      fields: [
        { name: 'custom_http', label: 'Dans le bloc http { }', type: 'textarea', rows: 10, value: p.custom_http,
          placeholder: 'server {\n  listen 9000;\n  location / {\n    proxy_pass http://10.10.10.20:3000;\n  }\n}' },
        { name: 'custom_stream', label: 'Dans le bloc stream { } (TCP / UDP)', type: 'textarea', rows: 4, value: p.custom_stream,
          placeholder: 'server { listen 27015 udp; proxy_pass 10.10.10.30:27015; }' },
        { name: 'extra_ports', label: 'Ports à publier sur Unraid', value: p.extra_ports, placeholder: '9000, 27015',
          help: 'Les ports écoutés par vos blocs (TCP). Le proxy est recréé quand cette liste change.' }
      ],
      submit: 'Vérifier et appliquer',
      send: v => ['proxy_settings', v, 'Configuration nginx appliquée.']
    });
  };

  VMNet.dlg.proxyView = async function () {
    let res;
    try { res = await VMNet.api('proxy_config'); } catch (e) { VMNet.toast(e.message, 'error'); return; }
    await VMNet.modal({
      title: 'nginx.conf généré par le plugin', wide: true,
      body: h('div', null,
        res.live && res.generated !== res.live ? h('p', { class: 'vmnet-warn-box' }, 'La configuration en service est un peu différente (une adresse a changé) : elle sera mise à jour dans les 2 minutes, ou tout de suite avec « Réappliquer ».') : null,
        h('pre', { class: 'vmnet-pre vmnet-conf' }, res.generated))
    });
  };

  VMNet.act.deleteFrontend = async r => {
    const st = VMNet.state || {};
    // Port de l'application dont le plugin a retiré la publication, et qu'aucun autre frontend ne sert ?
    const c = r.target.startsWith('ct:') ? (st.containers || []).find(x => 'ct:' + x.name === r.target) : null;
    const port = c && c.ports.find(x => x.proto === 'tcp' && x.port === +r.target_port && x.unpublished && x.host_port === '');
    const others = ((st.proxy || {}).rules || []).some(o => o.id !== r.id && o.target === r.target && +o.target_port === +r.target_port);
    if (!port || !c.template) {
      if (await VMNet.confirm('Supprimer le frontend', `Supprimer « ${r.name} » (${r.url}) ?`, true))
        return VMNet.run('delete_frontend', { id: r.id }, 'Frontend supprimé.');
      return null;
    }
    return VMNet.form({
      title: 'Supprimer le frontend',
      intro: `Supprimer « ${r.name} » (${r.url}) ?`,
      // Proposé (coché) si plus aucun frontend ne sert ce port de l'application ; sinon proposé décoché.
      fields: [{ name: 'republish', type: 'checkbox', value: !others,
        label: `Republier le port ${port.port} de « ${c.name} » sur ${(st.proxy || {}).host_ip}:${port.was}, comme avant`,
        help: others ? 'D’autres frontends servent encore cette application : la publication Docker n’est pas nécessaire pour eux.'
          : 'Sinon, l’application reste joignable seulement par ses réseaux (vous pourrez la republier plus tard en cliquant sur son port).' }],
      submit: 'Supprimer',
      send: v => ['delete_frontend', { id: r.id, republish: v.republish },
        res => res.republished ? `Frontend supprimé, port ${port.port} republié sur ${res.republished}.` : 'Frontend supprimé.']
    });
  };
  VMNet.act.toggleFrontend = r => VMNet.run('save_frontend', { ...r, enabled: !r.enabled }, r.enabled ? 'Frontend désactivé.' : 'Frontend activé.');
  VMNet.act.restartProxy = async () => {
    if (await VMNet.confirm('Redémarrer le proxy', 'Le conteneur du proxy est recréé : les frontends sont coupés quelques secondes.'))
      return VMNet.run('proxy_restart', {}, 'Proxy redémarré.');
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
    if (await VMNet.confirm('Retirer la carte réseau', `Retirer la carte réseau ${iface.mac} de « ${vm.name} » (réseau ${VMNet.targetLabel(iface.target || iface.source)}) ?`, true))
      return VMNet.run('unlink_vm', { vm: vm.name, mac: iface.mac },
        r => r.pending ? { msg: `Retrait enregistré : la carte disparaîtra au prochain démarrage de la VM (${r.reason}).`, type: 'warn' } : 'Carte réseau retirée.');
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

/* vmnetworks - onglet « Frontends » : publier les applications des VM et des conteneurs via un proxy nginx */
(function () {
  'use strict';
  const V = window.VMNet;
  if (!V) return;
  const h = V.h;
  let root = null;

  function badge(text, cls, title) { return h('span', { class: 'vmnet-badge ' + (cls || ''), title }, text); }
  function btn(label, onclick, cls, title) { return h('button', { type: 'button', class: 'vmnet-btn vmnet-sm ' + (cls || ''), onclick, title }, label); }

  function urlLink(r) {
    return r.type === 'tcp' ? h('span', { class: 'vmnet-mono' }, r.url)
      : h('a', { href: r.url, target: '_blank', rel: 'noopener', class: 'vmnet-mono vmnet-a' }, r.url);
  }

  function statusBadge(r) {
    if (r.status === 'ok') return badge('en ligne', 'vmnet-on');
    if (r.status === 'off') return badge('désactivé', 'vmnet-off');
    return badge('injoignable', 'vmnet-warn', r.error);
  }

  function kindText(r) {
    if (r.type === 'tcp') return 'TCP';
    const bits = [r.https ? 'HTTPS' : 'HTTP'];
    if (r.path !== '/') bits.push(r.keep_path ? 'chemin transmis' : 'chemin retiré');
    if (r.target_https) bits.push('cible HTTPS');
    return bits.join(' · ');
  }

  function targetCell(r) {
    const icon = r.target.startsWith('ct:') ? '📦 ' : r.target.startsWith('vm:') ? '🖥 ' : '🌐 ';
    return h('div', null,
      h('div', null, icon, h('strong', null, V.frontendTarget(r)), h('span', { class: 'vmnet-mono' }, ':' + r.target_port)),
      r.resolved ? h('div', { class: 'vmnet-mono vmnet-muted vmnet-small' }, '→ ' + r.resolved + (r.via ? ' (' + r.via + ')' : '')) : null);
  }

  function render(st) {
    if (!root) return;
    const p = st.proxy || {};
    const rules = p.rules || [];
    const head = h('div', { class: 'vmnet-toolbar' },
      h('div', { class: 'vmnet-svc' },
        !p.available ? badge('Docker arrêté', 'vmnet-off')
          : p.state === 'running' ? badge('Proxy en marche', 'vmnet-on')
          : rules.some(r => r.enabled) ? badge('Proxy ' + (p.state === 'absent' ? 'absent' : p.state), 'vmnet-warn') : badge('Proxy inactif (aucun frontend)', 'vmnet-off'),
        p.published && p.published.length ? badge('Ports ouverts sur ' + p.host_ip + ' : ' + p.published.join(', '), 'vmnet-info') : null),
      h('div', { class: 'vmnet-grow' }),
      btn('+ Frontend', () => V.dlg.frontend(), 'vmnet-primary'),
      btn('nginx avancé…', () => V.dlg.proxyConfig(), '', 'Blocs server/stream personnalisés'),
      btn('Voir nginx.conf', () => V.dlg.proxyView()),
      p.state !== 'absent' ? btn('Redémarrer le proxy', () => V.act.restartProxy()) : null,
      btn('↻', () => V.refresh(), '', 'Rafraîchir'));

    if (!p.available) {
      root.replaceChildren(head, h('div', { class: 'vmnet-empty' },
        h('strong', null, 'Docker n’est pas démarré.'),
        h('p', null, 'Les frontends passent par un petit conteneur nginx : activez Docker dans Réglages → Docker.')));
      return;
    }

    const table = rules.length ? h('table', { class: 'vmnet-table vmnet-main' },
      h('thead', null, h('tr', null, h('th', null, 'Frontend'), h('th', null, 'Adresse sur le réseau local'), h('th', null, 'Application'),
        h('th', null, 'Type'), h('th', null, 'État'), h('th'))),
      h('tbody', null, rules.map(r => h('tr', { class: r.enabled ? '' : 'vmnet-dim' },
        h('td', null, h('strong', null, r.name), r.error && r.enabled ? h('div', { class: 'vmnet-warn-text vmnet-small' }, r.error) : null),
        h('td', null, urlLink(r), r.domain && r.domain.split(' ').length > 1 ? h('div', { class: 'vmnet-muted vmnet-small' }, 'aussi : ' + r.domain.split(' ').slice(1).join(', ')) : null),
        h('td', null, targetCell(r)),
        h('td', null, kindText(r)),
        h('td', null, statusBadge(r)),
        h('td', { class: 'vmnet-right vmnet-nowrap' },
          btn('Modifier', () => V.dlg.frontend(r)),
          btn(r.enabled ? 'Désactiver' : 'Activer', () => V.act.toggleFrontend(r)),
          btn('Supprimer', () => V.act.deleteFrontend(r), 'vmnet-danger-text'))))))
      : h('div', { class: 'vmnet-empty vmnet-left' },
        h('strong', null, 'Aucun frontend pour l’instant.'),
        h('p', null, 'Un frontend rend une application joignable depuis votre réseau local, à travers Unraid, même si elle tourne dans un réseau virtuel isolé. Exemples :'),
        h('ul', { class: 'vmnet-help' },
          h('li', null, h('span', { class: 'vmnet-mono' }, `http://${p.host_ip}:8096/`), ' → Jellyfin (accès par port)'),
          h('li', null, h('span', { class: 'vmnet-mono' }, 'http://ha.lan:8080/'), ' et ', h('span', { class: 'vmnet-mono' }, 'http://nas.lan:8080/'), ' → deux applications sur le même port, par nom de domaine'),
          h('li', null, h('span', { class: 'vmnet-mono' }, `http://${p.host_ip}:8080/films/`), ' → une application sous un chemin'),
          h('li', null, h('span', { class: 'vmnet-mono' }, `${p.host_ip}:2222`), ' → SSH d’une VM (TCP)')),
        h('p', null, btn('+ Créer un frontend', () => V.dlg.frontend(), 'vmnet-primary')));

    const cts = st.containers || [];
    const ctTable = cts.length ? h('table', { class: 'vmnet-table' },
      h('thead', null, h('tr', null, h('th', null, 'Conteneur'), h('th', null, 'État'), h('th', null, 'Réseau'), h('th', null, 'Ports (clic = actions)'), h('th', null, 'Frontends'), h('th'))),
      h('tbody', null, cts.map(c => {
        const fr = rules.filter(r => r.target === c.id);
        return h('tr', null,
          h('td', null, h('strong', null, c.name), h('div', { class: 'vmnet-muted vmnet-small' }, c.image)),
          h('td', null, c.state === 'running' ? badge('en marche', 'vmnet-on') : badge(c.state, 'vmnet-off')),
          h('td', { class: 'vmnet-small' }, c.network_mode === 'host' ? 'hôte' : (c.docker_networks.join(', ') || '—')),
          h('td', null, V.portChips(c)),
          h('td', null, fr.length ? fr.map(r => h('div', null, urlLink(r))) : h('span', { class: 'vmnet-muted' }, '—')),
          h('td', { class: 'vmnet-right' }, btn('+ Frontend', () => V.dlg.frontend(null, { target: c.id }))));
      }))) : h('p', { class: 'vmnet-muted' }, 'Aucun conteneur.');

    const vms = st.vms || [];
    const vmTable = vms.length ? h('table', { class: 'vmnet-table' },
      h('thead', null, h('tr', null, h('th', null, 'VM'), h('th', null, 'Adresses'), h('th', null, 'Frontends'), h('th'))),
      h('tbody', null, vms.map(vm => {
        const fr = rules.filter(r => r.target === vm.id);
        const ips = vm.ifaces.filter(i => i.ip).map(i => i.ip + ' (' + V.targetLabel(i.target || i.source) + ')');
        return h('tr', null,
          h('td', null, h('strong', null, vm.name)),
          h('td', { class: 'vmnet-mono vmnet-small' }, ips.join(', ') || h('span', { class: 'vmnet-muted' }, 'aucune adresse connue')),
          h('td', null, fr.length ? fr.map(r => h('div', null, urlLink(r))) : h('span', { class: 'vmnet-muted' }, '—')),
          h('td', { class: 'vmnet-right' }, btn('+ Frontend', () => V.dlg.frontend(null, { target: vm.id }))));
      }))) : null;

    root.replaceChildren(head,
      h('h3', { class: 'vmnet-h3' }, 'Frontends'), table,
      h('h3', { class: 'vmnet-h3' }, 'Conteneurs et ports'),
      h('p', { class: 'vmnet-muted vmnet-small' }, '« ⇢ Unraid » : port publié par Docker, joignable directement sur ' + p.host_ip + '. « ⇢ retiré » : publication retirée par le plugin. Les autres ports ne sont visibles que dans les réseaux du conteneur. Cliquez sur un port pour créer un frontend, retirer ou remettre sa publication.'),
      ctTable,
      vmTable ? h('h3', { class: 'vmnet-h3' }, 'Machines virtuelles') : null, vmTable,
      h('h3', { class: 'vmnet-h3' }, 'Comment ça marche'),
      h('ul', { class: 'vmnet-help' },
        h('li', null, 'Un conteneur nginx (« vmnet-proxy ») publie les ports choisis sur Unraid et transmet les requêtes à l’application. Il rejoint tout seul les réseaux des VM dont il a besoin.'),
        h('li', null, 'Plusieurs frontends peuvent partager un port s’ils ont des noms de domaine ou des chemins différents. Pour les noms, déclarez-les vers ' + p.host_ip + ' dans le DNS de votre box (ou /etc/hosts).'),
        h('li', null, 'Quand une application change d’adresse (conteneur redémarré, nouveau bail DHCP), la configuration suit dans les 2 minutes. Pour une VM, une IP fixe est plus sûre.'),
        h('li', null, 'Chaque modification est vérifiée par nginx (« nginx -t ») avant d’être appliquée : en cas d’erreur, l’ancienne configuration reste en service.'),
        h('li', null, 'Retirer la publication Docker d’un port (proposé à la création d’un frontend, ou en cliquant sur le port) recrée le conteneur à partir de son modèle Unraid, sans télécharger d’image. Le modèle est modifié (copie gardée dans /boot/config/plugins/vmnetworks/template-backups) et le port peut être republié à l’identique.')));
  }

  function init() {
    root = document.getElementById('vmnet-frontends');
    if (!root) return;
    root.appendChild(h('p', { class: 'vmnet-muted' }, 'Chargement…'));
    V.on(render);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();

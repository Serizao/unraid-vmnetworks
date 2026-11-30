<?php
/*
 * Scénario de bout en bout sur la bibliothèque, avec virsh/docker/ip simulés (tests/mock.py).
 * Lancer : bash tests/run.sh
 */
require_once __DIR__ . '/../src/include/lib.php';

$T = getenv('T');
$fails = 0;
$passes = 0;

function ok(bool $cond, string $what): void {
  global $fails, $passes;
  if ($cond) { $passes++; echo "  ok   $what\n"; }
  else { $fails++; echo "  FAIL $what\n"; }
}
function throws(callable $f, string $what, string $needle = ''): void {
  try { $f(); ok(false, "$what (aucune erreur levée)"); }
  catch (VmnError $e) { ok($needle === '' || stripos($e->getMessage(), $needle) !== false, "$what → « {$e->getMessage()} »"); }
}
function mock(): array { return json_decode(file_get_contents(getenv('VMNET_MOCK_STATE')), true); }
function netxml(string $n): SimpleXMLElement { return simplexml_load_string(mock()['nets'][$n]['xml']); }
function section(string $t): void { echo "\n== $t\n"; }

section("État initial");
$s = vmn_state();
ok($s['services']['libvirt'] && $s['services']['docker'], "libvirt et Docker détectés");
ok($s['uplink']['dev'] === 'wlan0' && $s['uplink']['wifi'] === true, "sortie Internet = wlan0 (Wi-Fi)");
ok($s['uplink']['ip'] === '192.168.3.242/24', "IP de sortie {$s['uplink']['ip']}");
$br = array_column($s['bridges'], null, 'name');
ok(isset($br['br0']) && $br['br0']['apipa'] && !$br['br0']['link'], "br0 vu sans câble et en APIPA");
ok(isset($br['br0.20']) && $br['br0.20']['vlan'] === 20, "VLAN 20 détecté sur br0.20");
ok(!isset($br['virbr0']) && !isset($br['docker0']), "virbr0/docker0 exclus des ponts de l'hôte");
$nets = array_column($s['networks'], null, 'name');
ok($nets['default']['system'] && $nets['default']['subnet'] === '192.168.122.0/24', "réseau default (masque 255.255.255.0 lu)");
ok(count($nets['default']['leases']) === 1 && $nets['default']['leases'][0]['ip'] === '192.168.122.57', "bail DHCP libvirt lu");
$vms = array_column($s['vms'], null, 'name');
ok(isset($vms['Windows 11']), "VM avec espace dans le nom");
ok($vms['Bazzite']['ifaces'][0]['target'] === 'net:default' && $vms['Bazzite']['ifaces'][0]['ip'] === '192.168.122.57', "Bazzite → default, IP connue");
ok($vms['Windows 11']['ifaces'][0]['target'] === 'br:br0', "Windows 11 → br0");

section("Création de réseaux");
$r = vmn_create_network(['name' => 'lab', 'mode' => 'nat', 'subnet' => '10.10.0.0/24', 'domain' => 'lab.lan', 'description' => 'Labo']);
ok($r['bridge'] === 'virbr1', "lab créé sur virbr1");
$x = netxml('lab');
ok((string)$x->forward['mode'] === 'nat', "XML : forward nat");
ok((string)$x->ip['address'] === '10.10.0.1' && (string)$x->ip['prefix'] === '24', "XML : passerelle 10.10.0.1/24");
ok((string)$x->ip->dhcp->range['start'] === '10.10.0.100' && (string)$x->ip->dhcp->range['end'] === '10.10.0.199', "XML : DHCP .100–.199");
ok((string)$x->domain['name'] === 'lab.lan' && (string)$x->domain['localOnly'] === 'yes', "XML : domaine lab.lan local");
ok(mock()['nets']['lab']['active'] && mock()['nets']['lab']['autostart'], "lab démarré + démarrage auto");
$lab = vmn_get_network('lab');
ok($lab['docker_range'] === '10.10.0.224/27', "plage Docker par défaut {$lab['docker_range']}");

vmn_create_network(['name' => 'iso', 'mode' => 'isolated', 'subnet' => '10.20.0.0/24', 'dhcp_enabled' => false]);
$x = netxml('iso');
ok(!isset($x->forward) && !isset($x->ip->dhcp), "iso : isolé, sans DHCP");
ok(vmn_get_network('iso')['mode'] === 'isolated', "mode relu = isolated");

throws(fn() => vmn_create_network(['name' => 'dup', 'mode' => 'nat', 'subnet' => '10.10.0.128/25']), "chevauchement refusé", 'chevauche');
throws(fn() => vmn_create_network(['name' => 'lan', 'mode' => 'nat', 'subnet' => '192.168.3.0/24']), "chevauchement avec le Wi-Fi refusé", 'wlan0');
throws(fn() => vmn_create_network(['name' => 'lab', 'mode' => 'nat', 'subnet' => '10.40.0.0/24']), "nom déjà pris", 'existe');
throws(fn() => vmn_create_network(['name' => 'bad name', 'mode' => 'nat', 'subnet' => '10.41.0.0/24']), "nom invalide refusé");
throws(fn() => vmn_create_network(['name' => 'x', 'mode' => 'nat', 'subnet' => '10.42.0.0/24', 'dhcp_start' => '10.42.0.1']), "passerelle dans la plage DHCP refusée", 'passerelle');
throws(fn() => vmn_create_network(['name' => 'y', 'mode' => 'nat', 'subnet' => '10.43.0.0/24', 'dhcp_end' => '10.43.0.230']), "DHCP qui déborde sur Docker refusé", 'Docker');
throws(fn() => vmn_create_network(['name' => 'z', 'mode' => 'nat', 'subnet' => '10.44.0.0/8']), "masque trop large refusé");

section("Modification");
$r = vmn_update_network(['name' => 'lab', 'mode' => 'nat', 'subnet' => '10.10.0.0/24', 'domain' => 'lab.lan', 'description' => 'Labo 2']);
ok($r['restarted'] === true, "lab modifié (réseau actif, pas de faux chevauchement avec lui-même)");
ok(vmn_get_network('lab')['description'] === 'Labo 2', "description enregistrée");
ok((string)netxml('lab')->uuid === mock()['nets']['lab']['uuid'], "UUID conservé");
throws(fn() => vmn_update_network(['name' => 'default', 'mode' => 'nat', 'subnet' => '192.168.122.0/24']), "default protégé", 'Unraid');

section("Réservations DHCP");
vmn_add_dhcp_host('lab', '52:54:00:11:22:33', '10.10.0.50', 'serveur');
$h = netxml('lab')->ip->dhcp->host;
ok(count($h) === 1 && (string)$h[0]['ip'] === '10.10.0.50' && (string)$h[0]['name'] === 'serveur', "réservation ajoutée (net-update)");
throws(fn() => vmn_add_dhcp_host('lab', '52:54:00:11:22:33', '10.10.0.51'), "MAC en double refusée", 'existe');
throws(fn() => vmn_add_dhcp_host('lab', '52:54:00:11:22:34', '10.10.0.50'), "IP en double refusée", 'réservée');
throws(fn() => vmn_add_dhcp_host('lab', '52:54:00:11:22:35', '10.10.0.230'), "IP dans la plage Docker refusée", 'Docker');
throws(fn() => vmn_add_dhcp_host('lab', '52:54:00:11:22:36', '10.10.0.1'), "IP de la passerelle refusée", 'passerelle');
throws(fn() => vmn_add_dhcp_host('lab', 'zz:zz', '10.10.0.60'), "MAC invalide refusée");
vmn_add_dhcp_host('iso', '52:54:00:11:22:40', '10.20.0.40');
ok(isset(netxml('iso')->ip->dhcp->host), "réservation sur un réseau sans plage DHCP");

section("DNS interne");
vmn_add_dns_host('lab', '10.10.0.50', 'nas');
vmn_add_dns_host('lab', '10.10.0.50', 'files');
$dns = vmn_get_network('lab')['dns']['hosts'];
ok(count($dns) === 2, "deux noms pour la même IP");
ok(count(netxml('lab')->dns->host) === 1, "XML : une seule entrée host pour l'IP");
throws(fn() => vmn_add_dns_host('lab', '10.10.0.51', 'nas'), "nom en double refusé", 'existe');
vmn_del_dns_host('lab', '10.10.0.50', 'nas');
$dns = vmn_get_network('lab')['dns']['hosts'];
ok(count($dns) === 1 && $dns[0]['name'] === 'files', "suppression d'un nom, l'autre reste");

section("VM ↔ réseau");
$r = vmn_link_vm('Windows 11', 'net:lab', '10.10.0.60');
ok(preg_match('/^52:54:00:/', $r['mac']) && $r['live'] === false, "Windows 11 reliée à lab (à froid) {$r['mac']}");
$winMac = $r['mac'];
ok(count(mock()['vms']['Windows 11']['ifaces']) === 2, "2e carte réseau ajoutée");
$res = array_column(vmn_get_network('lab')['dhcp']['hosts'], 'ip', 'mac');
ok(($res[$winMac] ?? '') === '10.10.0.60', "IP fixe réservée pour la nouvelle carte");
ok(in_array('windows-11', array_column(vmn_get_network('lab')['dhcp']['hosts'], 'name'), true), "nom d'hôte dérivé « windows-11 »");
$r = vmn_link_vm('Bazzite', 'br:br0.20');
ok($r['live'] === true && $r['bridge'] === 'br0.20', "Bazzite reliée au VLAN 20 à chaud");
throws(fn() => vmn_link_vm('Bazzite', 'br:br9'), "pont inexistant refusé", 'introuvable');
throws(fn() => vmn_link_vm('Inconnue', 'net:lab'), "VM inexistante refusée", 'introuvable');
vmn_set_network_state('iso', 'stop');
throws(fn() => vmn_link_vm('Bazzite', 'net:iso'), "réseau arrêté refusé", 'arrêté');
vmn_set_network_state('iso', 'start');
throws(fn() => vmn_delete_network('lab'), "suppression refusée tant qu'une VM est reliée", 'Windows 11');

section("Conteneur ↔ réseau");
$r = vmn_link_container('jellyfin', 'net:lab');
ok($r['ip'] === '10.10.0.224', "jellyfin relié, IP auto {$r['ip']}");
$dn = mock()['dnets']['vmnet-lab'] ?? null;
ok($dn && $dn['driver'] === 'macvlan' && $dn['options']['parent'] === 'virbr1', "réseau Docker macvlan sur virbr1");
ok($dn && $dn['gateway'] === '10.10.0.1' && $dn['range'] === '10.10.0.224/27', "passerelle et plage Docker");
ok(in_array('jellyfin', array_column(vmn_get_network('lab')['dns']['hosts'], 'name'), true), "entrée DNS automatique « jellyfin »");
$r = vmn_link_container('nginx', 'net:lab', '10.10.0.240');
ok($r['ip'] === '10.10.0.240', "nginx relié avec IP choisie");
throws(fn() => vmn_link_container('nginx', 'net:iso', '10.20.0.1'), "IP de la passerelle refusée pour un conteneur", 'utilisée');
throws(fn() => vmn_link_container('ghost', 'net:lab'), "conteneur inexistant refusé", 'introuvable');
$r = vmn_link_container('nginx', 'br:br0.20', '192.168.20.50');
ok($r['target'] === 'br:br0.20', "nginx relié au VLAN via le réseau Docker d'Unraid");
throws(fn() => vmn_update_network(['name' => 'lab', 'mode' => 'nat', 'subnet' => '10.11.0.0/24']), "changement de sous-réseau refusé avec des conteneurs", 'Déconnectez');

section("Réseau de niveau 2 + routeur virtuel");
vmn_create_network(['name' => 'dmz', 'mode' => 'l2', 'subnet' => '10.30.0.0/24', 'domain' => 'dmz.lan']);
$x = netxml('dmz');
ok(!isset($x->ip) && !isset($x->forward), "dmz : pas d'IP côté hôte");
$dmz = vmn_get_network('dmz');
ok($dmz['mode'] === 'l2' && $dmz['subnet'] === '10.30.0.0/24' && $dmz['services_by'] === 'none', "dmz : sous-réseau gardé par le plugin, pas encore de services");
$r = vmn_create_router(['label' => 'Routeur DMZ', 'nat' => true, 'forward' => true]);
ok($r['id'] === 'r1', "routeur r1 créé");
ok(in_array(vmn_image('router'), mock()['images'], true), "image du routeur construite");
ok(isset(mock()['containers']['vmnet-router-r1']), "conteneur du routeur lancé");
$r = vmn_link_router('r1', 'net:dmz');
ok($r['ip'] === '10.30.0.1' && $r['provides_services'], "r1 relié à dmz en .1, fournit DHCP/DNS");
ok(vmn_get_network('dmz')['services_by'] === 'router:r1', "services de dmz fournis par r1");
$r = vmn_link_router('r1', 'net:lab');
ok($r['ip'] === '10.10.0.2' && !$r['provides_services'], "r1 relié à lab en {$r['ip']} (hors DHCP et Docker)");
throws(fn() => vmn_link_router('r1', 'net:lab'), "double liaison refusée", 'déjà');
throws(fn() => vmn_link_router('r1', 'br:br0'), "routeur vers br0 refusé", 'br0');
vmn_add_dhcp_host('dmz', '52:54:00:dd:00:01', '10.30.0.10', 'web');
vmn_add_dns_host('dmz', '10.30.0.10', 'www');
$conf = file_get_contents("$T/run/routers/r1/dnsmasq.conf");
$env = file_get_contents("$T/run/routers/r1/router.env");
ok(str_contains($conf, 'dhcp-range=set:dmz,10.30.0.100,10.30.0.199,255.255.255.0,12h'), "dnsmasq : plage DHCP de dmz");
ok(str_contains($conf, 'dhcp-option=tag:dmz,option:router,10.30.0.1'), "dnsmasq : passerelle = routeur");
ok(str_contains($conf, 'dhcp-host=52:54:00:dd:00:01,10.30.0.10,web'), "dnsmasq : réservation");
ok(str_contains($conf, 'host-record=www.dmz.lan,www,10.30.0.10'), "dnsmasq : entrée DNS");
ok(!str_contains($conf, '10.10.0.'), "dnsmasq : rien pour lab (servi par libvirt)");
ok(str_contains($env, 'SUBNETS="10.30.0.0/24 10.10.0.0/24"'), "router.env : sous-réseaux");
ok(str_contains($env, 'MASQ_SUBNETS="10.10.0.0/24"'), "router.env : masquerade vers lab");
ok(str_contains($env, 'UPLINK_GW="172.17.0.1"'), "router.env : sortie via le pont Docker");
copy("$T/run/routers/r1/dnsmasq.conf", "$T/dnsmasq-r1.conf");
vmn_update_router(['id' => 'r1', 'nat' => false]);
ok(str_contains(file_get_contents("$T/run/routers/r1/router.env"), 'NAT=0'), "NAT coupé");
throws(fn() => vmn_update_network(['name' => 'dmz', 'mode' => 'nat', 'subnet' => '10.30.0.0/24']), "changement de mode refusé avec un routeur", 'routeurs');
$r = vmn_link_container('jellyfin', 'net:dmz');
ok($r['ip'] === '10.30.0.224', "conteneur sur dmz (passerelle fantôme) {$r['ip']}");
ok((mock()['dnets']['vmnet-dmz']['gateway'] ?? '') === '10.30.0.254', "passerelle Docker fantôme .254");
ok(str_contains(file_get_contents("$T/run/routers/r1/dnsmasq.conf"), 'host-record=jellyfin.dmz.lan,jellyfin,10.30.0.224'), "DNS auto du conteneur via le routeur");

section("Plage Docker modifiée → réseau Docker recréé");
vmn_update_network(['name' => 'lab', 'mode' => 'nat', 'subnet' => '10.10.0.0/24', 'domain' => 'lab.lan', 'docker_range' => '10.10.0.208/28']);
$dn = mock()['dnets']['vmnet-lab'];
ok($dn['range'] === '10.10.0.208/28', "plage Docker mise à jour");
ok(($dn['members']['jellyfin'] ?? '') === '10.10.0.224' && isset($dn['members']['vmnet-router-r1']), "conteneurs et routeur rebranchés");

section("État complet");
$s = vmn_state();
$nets = array_column($s['networks'], null, 'name');
ok($nets['lab']['docker_network'] === 'vmnet-lab', "réseau Docker associé à lab");
$cts = array_column($s['containers'], null, 'name');
ok(count($cts['jellyfin']['links']) === 2 && $cts['jellyfin']['links'][0]['connected'], "jellyfin : 2 liens, connecté");
ok(!isset($cts['vmnet-router-r1']), "le routeur n'apparaît pas comme conteneur");
$rts = array_column($s['routers'], null, 'rid');
ok(count($rts['r1']['links']) === 2 && $rts['r1']['state'] === 'running', "routeur : 2 liens, en marche");
$vms = array_column($s['vms'], null, 'name');
ok(count($vms['Windows 11']['ifaces']) === 2 && $vms['Windows 11']['ifaces'][1]['target'] === 'net:lab', "Windows 11 : 2e carte → lab");
ok($vms['Bazzite']['ifaces'][1]['target'] === 'br:br0.20', "Bazzite : 2e carte → VLAN 20");
vmn_save_layout(['net:lab' => ['x' => 120.33, 'y' => 40], 'evil' => ['x' => 1, 'y' => 1], 'vm:Bazzite' => ['x' => 'a', 'y' => 2]]);
ok(array_keys(vmn_cfg_load()['layout']) === ['net:lab'], "disposition : seules les clés valides sont gardées");
file_put_contents("$T/state-full.json", json_encode(vmn_state(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

section("Réapplication (redémarrage simulé)");
$m = mock();
unset($m['dnets']['vmnet-lab']['members']['jellyfin'], $m['containers']['jellyfin']['networks']['vmnet-lab']);
$m['containers']['jellyfin']['state'] = 'exited';
$m['nets']['iso']['active'] = false;
file_put_contents(getenv('VMNET_MOCK_STATE'), json_encode($m));
$rep = vmn_reapply();
echo "    rapport : " . implode(' | ', $rep) . "\n";
$m = mock();
ok($m['nets']['iso']['active'], "réseau iso redémarré");
ok(($m['dnets']['vmnet-lab']['members']['jellyfin'] ?? '') === '10.10.0.224', "jellyfin rebranché avec la même IP");
ok($m['containers']['jellyfin']['state'] === 'running', "jellyfin redémarré (démarrage auto Unraid)");

section("Nettoyage");
vmn_unlink_container('jellyfin', 'net:lab');
ok(!in_array('jellyfin', array_column(vmn_get_network('lab')['dns']['hosts'], 'name'), true), "entrée DNS auto retirée");
vmn_unlink_container('nginx', 'net:lab');
vmn_unlink_container('nginx', 'br:br0.20');
vmn_unlink_vm('Windows 11', $winMac);
ok(!isset(array_column(vmn_get_network('lab')['dhcp']['hosts'], 'ip', 'mac')[$winMac]), "réservation de la carte retirée");
vmn_unlink_router('r1', 'net:lab');
ok(!str_contains(file_get_contents("$T/run/routers/r1/router.env"), '10.10.0.0/24'), "r1 n'a plus lab");
vmn_update_network(['name' => 'lab', 'mode' => 'route', 'subnet' => '10.11.0.0/24']);
ok((string)netxml('lab')->forward['mode'] === 'route' && (string)netxml('lab')->ip['address'] === '10.11.0.1', "lab passé en routé 10.11.0.0/24");
ok(!isset(mock()['dnets']['vmnet-lab']), "ancien réseau Docker supprimé");
ok(count(vmn_get_network('lab')['dhcp']['hosts']) === 0, "réservations hors sous-réseau abandonnées");
vmn_delete_router('r1');
ok(!isset(mock()['containers']['vmnet-router-r1']) && !is_dir("$T/run/routers/r1"), "routeur supprimé");
ok(vmn_get_network('dmz')['services_by'] === 'none', "dmz sans services");
vmn_unlink_container('jellyfin', 'net:dmz');
foreach (['lab', 'iso', 'dmz'] as $n) vmn_delete_network($n);
ok(array_keys(mock()['nets']) === ['default'], "réseaux supprimés, default intact");
ok(vmn_cfg_load()['networks'] === [] && vmn_cfg_load()['docker_links'] === [], "configuration propre");

echo "\n$passes réussis, $fails échoués\n";
exit($fails ? 1 : 0);

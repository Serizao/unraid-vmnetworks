<?php
/* Scénario « réseau local via Wi-Fi » : plage du LAN routée vers les VM + réponses ARP par proxy sur wlan0. */
require_once __DIR__ . '/../src/include/lib.php';

$T = getenv('T');
$fails = 0;
$passes = 0;
function ok(bool $cond, string $what): void {
  global $fails, $passes;
  if ($cond) { $passes++; echo "  ok   $what\n"; } else { $fails++; echo "  FAIL $what\n"; }
}
function throws(callable $f, string $what, string $needle = ''): void {
  try { $f(); ok(false, "$what (aucune erreur levée)"); }
  catch (VmnError $e) { ok($needle === '' || stripos($e->getMessage(), $needle) !== false, "$what → « {$e->getMessage()} »"); }
}
function mock(): array { return json_decode(file_get_contents(getenv('VMNET_MOCK_STATE')), true); }
function setmock(callable $f): void { $m = mock(); $f($m); file_put_contents(getenv('VMNET_MOCK_STATE'), json_encode($m)); }
function proxies(): array { return mock()['proxy_neigh'] ?? []; }
function netxml(string $n): SimpleXMLElement { return simplexml_load_string(mock()['nets'][$n]['xml']); }
function section(string $t): void { echo "\n== $t\n"; }

section("Proposition");
$s = vmn_state();
ok($s['uplink']['wifi'] && $s['uplink']['lan_suggest'] === '192.168.3.192/27', "Wi-Fi détecté, plage proposée : {$s['uplink']['lan_suggest']} (évite .242 et .1)");

section("Refus");
throws(fn() => vmn_create_network(['name' => 'maison', 'mode' => 'lan', 'subnet' => '10.50.0.0/27']), "plage hors du réseau local", 'partie du réseau local');
throws(fn() => vmn_create_network(['name' => 'maison', 'mode' => 'lan', 'subnet' => '192.168.3.224/27']), "plage contenant l'adresse d'Unraid", "l'adresse d'Unraid");
throws(fn() => vmn_create_network(['name' => 'maison', 'mode' => 'lan', 'subnet' => '192.168.3.0/27']), "plage contenant la box", 'box');
throws(fn() => vmn_create_network(['name' => 'maison', 'mode' => 'lan', 'subnet' => '192.168.3.0/24']), "tout le réseau local", 'partie du réseau local');
throws(fn() => vmn_create_network(['name' => 'nat2', 'mode' => 'nat', 'subnet' => '192.168.3.192/27']), "un réseau NAT ne peut pas prendre une plage du LAN", 'wlan0');

section("Création");
$r = vmn_create_network(['name' => 'maison', 'mode' => 'lan', 'subnet' => '192.168.3.192/27', 'domain' => 'maison.lan']);
$x = netxml('maison');
ok((string)$x->forward['mode'] === 'route' && (string)$x->forward['dev'] === 'wlan0', "libvirt : réseau routé, limité à wlan0");
ok((string)$x->ip['address'] === '192.168.3.193' && (string)$x->ip['prefix'] === '27', "passerelle des VM : 192.168.3.193/27");
ok((string)$x->ip->dhcp->range['start'] === '192.168.3.194' && (string)$x->ip->dhcp->range['end'] === '192.168.3.219', "DHCP .194 → .219 (Docker .220/30)");
$n = vmn_get_network('maison');
ok($n['mode'] === 'lan' && $n['lan_dev'] === 'wlan0' && $n['docker_range'] === '192.168.3.220/30', "mode relu : lan sur wlan0");
ok(count(proxies()) === 30 && in_array('192.168.3.200 wlan0', proxies(), true) && !in_array('192.168.3.192 wlan0', proxies(), true), "30 adresses annoncées sur wlan0 (.193 à .222)");
ok(trim(file_get_contents("$T/procsys/net/ipv4/ip_forward")) === '1', "transfert IP activé");
ok(vmn_lan_suggest() === '192.168.3.160/27', "la plage suivante proposée ne chevauche pas : " . vmn_lan_suggest());

section("Utilisation");
$r = vmn_link_vm('Windows 11', 'net:maison', '192.168.3.200');
ok(array_column(vmn_get_network('maison')['dhcp']['hosts'], 'ip', 'mac')[$r['mac']] === '192.168.3.200', "Windows 11 : IP fixe 192.168.3.200 sur le réseau local");
$c = vmn_link_container('jellyfin', 'net:maison');
ok($c['ip'] === '192.168.3.220', "un conteneur peut aussi avoir une IP du réseau local ({$c['ip']})");

section("Wi-Fi reconnecté : les réponses ARP reviennent");
setmock(function (&$m) { $m['proxy_neigh'] = []; });
$rep = vmn_lan_ensure_all();
ok(count(proxies()) === 30 && str_contains(implode(' ', $rep), '30 adresses'), "remises : " . implode(' | ', $rep));
ok(vmn_lan_ensure_all() === [], "rien à faire quand tout est en place");

section("Arrêt, modification, suppression");
vmn_unlink_container('jellyfin', 'net:maison');
vmn_set_network_state('maison', 'stop');
ok(proxies() === [], "réseau arrêté : plus d'annonce");
vmn_set_network_state('maison', 'start');
ok(count(proxies()) === 30, "redémarré : annonces remises");
vmn_update_network(['name' => 'maison', 'mode' => 'lan', 'subnet' => '192.168.3.192/28']);
ok(count(proxies()) === 14 && !in_array('192.168.3.210 wlan0', proxies(), true), "plage réduite à /28 : 14 annonces, les anciennes retirées");
vmn_unlink_vm('Windows 11', $r['mac']);
vmn_delete_network('maison');
ok(proxies() === [], "supprimé : plus aucune annonce");

echo "\n$passes réussis, $fails échoués\n";
exit($fails ? 1 : 0);

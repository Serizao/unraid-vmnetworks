<?php
/* Scénario « Wi-Fi direct » : une VM branchée sur wlan0 comme dans le formulaire d'Unraid 7.1+ (shim-wlan0). */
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
function shim(): array { return mock()['addrs']['shim-wlan0'] ?? []; }
function wifiCard(string $vm, bool $live = false): ?array {
  $v = mock()['vms'][$vm];
  foreach ($live ? ($v['live_ifaces'] ?? $v['ifaces']) : $v['ifaces'] as $i) if ($i['type'] === 'ethernet') return $i;
  return null;
}
function stVm(string $vm): array { foreach (vmn_state()['vms'] as $v) if ($v['name'] === $vm) return $v; return []; }
function section(string $t): void { echo "\n== $t\n"; }
const WMAC = 'a4:c3:f0:12:34:56';

section("Détection");
$w = vmn_state()['uplink']['wifi_direct'];
ok($w && $w['available'] && $w['dev'] === 'wlan0' && $w['shim'] === 'shim-wlan0', "Wi-Fi direct disponible (wlan0 → shim-wlan0)");
ok($w['suggest'] === '192.168.3.50', "IP proposée : {$w['suggest']}");

section("Refus");
throws(fn() => vmn_link_vm('Windows 11', 'wifi:wlan0'), "sans IP fixe", 'IP fixe');
throws(fn() => vmn_link_vm('Windows 11', 'wifi:wlan0', '10.0.0.5'), "IP hors du réseau local", "n'est pas dans");
throws(fn() => vmn_link_vm('Windows 11', 'wifi:wlan0', '192.168.3.242'), "IP d'Unraid", "Unraid");
throws(fn() => vmn_link_vm('Windows 11', 'wifi:wlan0', '192.168.3.1'), "IP de la box", "box");
throws(fn() => vmn_link_vm('Windows 11', 'wifi:wlan9', '192.168.3.50'), "interface inconnue", 'introuvable');
throws(fn() => vmn_link_container('jellyfin', 'wifi:wlan0'), "un conteneur ne peut pas", 'conteneur');

section("VM éteinte : Windows 11");
$r = vmn_link_vm('Windows 11', 'wifi:wlan0', '192.168.3.50', 'virtio-net');
$c = wifiCard('Windows 11');
ok($c && $c['mac'] === WMAC && $c['target'] === 'shim-wlan0' && $c['model'] === 'virtio-net', "carte ethernet sur shim-wlan0 avec l'adresse MAC du Wi-Fi");
ok($r['wifi'] && !$r['pending'] && $r['static']['mask'] === '255.255.255.0' && $r['static']['gw'] === '192.168.3.1', "réglages à mettre dans la VM : 192.168.3.50 / 255.255.255.0, passerelle 192.168.3.1");
ok(shim() === ['192.168.3.50/32'], "IP déclarée sur shim-wlan0 : " . implode(',', shim()));
$v = stVm('Windows 11');
$wi = array_values(array_filter($v['ifaces'], fn($i) => $i['target'] === 'wifi:wlan0'));
ok(count($wi) === 1 && $wi[0]['ip'] === '192.168.3.50' && $wi[0]['source'] === 'shim-wlan0', "affichée comme « wifi:wlan0 », IP 192.168.3.50");
throws(fn() => vmn_link_vm('Windows 11', 'wifi:wlan0', '192.168.3.60'), "deuxième carte Wi-Fi direct sur la même VM", 'déjà une carte');
throws(fn() => vmn_link_vm('Bazzite', 'wifi:wlan0', '192.168.3.50'), "même IP pour une autre VM", 'déjà donnée');
throws(fn() => vmn_create_network(['name' => 'maison', 'mode' => 'lan', 'subnet' => '192.168.3.32/27']), "réseau local via Wi-Fi sur l'IP de la VM", 'Wi-Fi direct');
throws(fn() => vmn_move_vm_iface('Windows 11', WMAC, 'net:default'), "changer de réseau la carte Wi-Fi direct", 'retirez-la');
throws(fn() => vmn_move_vm_iface('Windows 11', '52:54:00:aa:bb:02', 'wifi:wlan0'), "déplacer une carte vers le Wi-Fi direct", 'ajoutez une nouvelle carte');

section("VM allumée : une seule à la fois");
setmock(function (&$m) { $m['vms']['Windows 11']['state'] = 'running'; });
$r = vmn_link_vm('Bazzite', 'wifi:wlan0', '192.168.3.51');
ok($r['pending'] && str_contains($r['reason'], 'Windows 11') && wifiCard('Bazzite') && !wifiCard('Bazzite', true), "Bazzite : au prochain démarrage (« {$r['reason']} »)");
ok(count(shim()) === 2, "les deux IP sont déclarées");
$p = array_values(array_filter(stVm('Bazzite')['ifaces'], fn($i) => $i['target'] === 'wifi:wlan0'));
ok(count($p) === 1 && $p[0]['pending'] === 'add', "affichée en attente");
vmn_unlink_vm('Bazzite', WMAC);
ok(!wifiCard('Bazzite') && !isset(vmn_cfg_load()['wifi_vms']['Bazzite']) && shim() === ['192.168.3.50/32'], "retirée : IP .51 libérée");
setmock(function (&$m) { $m['vms']['Windows 11']['state'] = 'shut off'; });
$r = vmn_link_vm('Bazzite', 'wifi:wlan0', '192.168.3.51');
ok($r['live'] && wifiCard('Bazzite', true), "Windows 11 éteinte : Bazzite branchée à chaud");

section("Wi-Fi reconnecté : les IP reviennent");
setmock(function (&$m) { $m['addrs'] = []; });
$rep = vmn_lan_ensure_all();
ok(count(shim()) === 2 && count($rep) === 2, "remises : " . implode(' | ', $rep));
ok(vmn_lan_ensure_all() === [], "rien à faire quand tout est en place");

section("Carte retirée hors du plugin");
setmock(function (&$m) {
  $m['vms']['Bazzite']['ifaces'] = array_values(array_filter($m['vms']['Bazzite']['ifaces'], fn($i) => $i['type'] !== 'ethernet'));
  unset($m['vms']['Bazzite']['live_ifaces']);
});
$rep = vmn_lan_ensure_all();
ok(!isset(vmn_cfg_load()['wifi_vms']['Bazzite']) && shim() === ['192.168.3.50/32'], "IP oubliée : " . implode(' | ', $rep));

section("Carte ajoutée depuis le formulaire d'Unraid (IP inconnue)");
setmock(function (&$m) {
  $m['vms']['Bazzite']['ifaces'][] = ['type' => 'ethernet', 'source' => '-', 'target' => 'shim-wlan0', 'model' => 'virtio', 'mac' => WMAC, 'ip' => ''];
  unset($m['vms']['Bazzite']['live_ifaces']);
});
$p = array_values(array_filter(stVm('Bazzite')['ifaces'], fn($i) => $i['target'] === 'wifi:wlan0'));
ok(count($p) === 1 && $p[0]['ip'] === '', "reconnue comme Wi-Fi direct, IP à renseigner");
throws(fn() => vmn_wifi_set_ip('Bazzite', '192.168.3.50'), "IP déjà prise", 'déjà donnée');
$r = vmn_wifi_set_ip('Bazzite', '192.168.3.52');
ok(in_array('192.168.3.52/32', shim(), true) && vmn_cfg_load()['wifi_vms']['Bazzite']['ip'] === '192.168.3.52', "IP renseignée et déclarée");
vmn_wifi_set_ip('Bazzite', '192.168.3.53');
ok(!in_array('192.168.3.52/32', shim(), true) && in_array('192.168.3.53/32', shim(), true), "IP changée : l'ancienne est retirée");
$r = vmn_wifi_set_ip('Windows 11', '192.168.3.50');
ok($r['static']['ip'] === '192.168.3.50' && in_array('192.168.3.50/32', shim(), true), "redonner la même IP ne change rien");

section("Retrait");
vmn_unlink_vm('Windows 11', WMAC);
ok(!wifiCard('Windows 11') && !in_array('192.168.3.50/32', shim(), true), "Windows 11 retirée, IP libérée");

section("Wi-Fi direct indisponible");
exec('rm -rf ' . escapeshellarg("$T/sys/shim-wlan0"));
$w = vmn_state()['uplink']['wifi_direct'];
ok($w && !$w['available'] && str_contains($w['reason'], 'shim-wlan0'), "signalé : {$w['reason']}");
throws(fn() => vmn_link_vm('Windows 11', 'wifi:wlan0', '192.168.3.50'), "ajout refusé", 'indisponible');

echo "\n$passes réussis, $fails échoués\n";
exit($fails ? 1 : 0);

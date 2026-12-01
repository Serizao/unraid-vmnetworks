<?php
/* Scénario « cartes réseau des VM » : ajout (à chaud ou au prochain démarrage), modèle, changement de réseau. */
require_once __DIR__ . '/../src/include/lib.php';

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
function ifaces(string $vm): array { return mock()['vms'][$vm]['ifaces']; }
function section(string $t): void { echo "\n== $t\n"; }

vmn_create_network(['name' => 'lab', 'mode' => 'nat', 'subnet' => '10.10.0.0/24']);
vmn_create_network(['name' => 'iso', 'mode' => 'isolated', 'subnet' => '10.20.0.0/24']);

section("Ajout d'une carte, même modèle que les autres");
$r = vmn_link_vm('Windows 11', 'net:lab');
ok($r['model'] === 'virtio-net' && array_slice(ifaces('Windows 11'), -1)[0]['model'] === 'virtio-net', "modèle repris de la carte existante : virtio-net");
$r = vmn_link_vm('Windows 11', 'net:iso', '', 'e1000');
ok($r['model'] === 'e1000', "modèle choisi : e1000");

section("VM allumée sans emplacement libre (q35, passthrough…)");
setmock(function (&$m) { $m['vms']['Bazzite']['no_hotplug'] = true; });
$n = count(ifaces('Bazzite'));
$r = vmn_link_vm('Bazzite', 'net:lab', '10.10.0.50');
ok(!$r['live'] && $r['pending'], "pas de branchement à chaud : carte ajoutée pour le prochain démarrage");
ok(str_contains($r['reason'], 'emplacement PCI'), "raison expliquée : {$r['reason']}");
ok(count(ifaces('Bazzite')) === $n + 1 && array_slice(ifaces('Bazzite'), -1)[0]['source'] === 'virbr1', "carte bien enregistrée dans la configuration (virbr1)");
ok(array_column(vmn_get_network('lab')['dhcp']['hosts'], 'ip', 'mac')[$r['mac']] === '10.10.0.50', "IP fixe réservée quand même");
setmock(function (&$m) { unset($m['vms']['Bazzite']['no_hotplug']); });
$r = vmn_link_vm('Bazzite', 'net:iso');
ok($r['live'] && !$r['pending'], "avec un emplacement libre : branchée à chaud");

section("Changer le réseau d'une carte existante");
$r = vmn_move_vm_iface('Windows 11', '52:54:00:aa:bb:02', 'net:lab', '10.10.0.61');
$w = array_column(ifaces('Windows 11'), null, 'mac')['52:54:00:aa:bb:02'];
ok($w['type'] === 'bridge' && $w['source'] === 'virbr1' && $w['model'] === 'virtio-net', "Windows 11 (éteinte) : br0 → lab, même MAC et même modèle");
ok($r['from'] === 'br0' && !$r['pending'], "ancien réseau : br0, appliqué tout de suite");
ok(array_column(vmn_get_network('lab')['dhcp']['hosts'], 'ip', 'mac')['52:54:00:aa:bb:02'] === '10.10.0.61', "IP fixe réservée dans lab");
$r = vmn_move_vm_iface('Windows 11', '52:54:00:aa:bb:02', 'net:iso');
ok(!isset(array_column(vmn_get_network('lab')['dhcp']['hosts'], 'ip', 'mac')['52:54:00:aa:bb:02']), "ancienne réservation de lab retirée");
throws(fn() => vmn_move_vm_iface('Windows 11', '52:54:00:aa:bb:02', 'net:iso'), "déjà sur ce réseau", 'déjà');
throws(fn() => vmn_move_vm_iface('Windows 11', '52:54:00:ff:ff:ff', 'net:lab'), "carte inconnue", 'introuvable');
$r = vmn_move_vm_iface('Bazzite', '52:54:00:aa:bb:01', 'net:lab');
$b = array_column(ifaces('Bazzite'), null, 'mac')['52:54:00:aa:bb:01'];
ok($r['pending'] && $b['source'] === 'virbr1', "Bazzite allumée, carte « network » → pont : enregistré pour le prochain démarrage");
$r = vmn_move_vm_iface('Bazzite', '52:54:00:aa:bb:01', 'br:br0');
ok($r['live'], "pont → pont sur VM allumée : changé à chaud");

section("Changements en attente affichés");
setmock(function (&$m) { $m['vms']['Bazzite']['no_hotplug'] = true; });
$r = vmn_link_vm('Bazzite', 'br:br0.20');
$move = vmn_move_vm_iface('Bazzite', '52:54:00:aa:bb:01', 'net:iso');
$vm = array_column(vmn_state()['vms'], null, 'name')['Bazzite'];
$by = array_column($vm['ifaces'], null, 'mac');
ok(($by[$r['mac']]['pending'] ?? '') === 'add' && $by[$r['mac']]['target'] === 'br:br0.20', "nouvelle carte visible, marquée « au prochain démarrage »");
ok($by['52:54:00:aa:bb:01']['pending'] === 'move' && $by['52:54:00:aa:bb:01']['next_target'] === 'net:iso', "carte déplacée : réseau actuel + futur réseau (iso)");
$u = vmn_unlink_vm('Bazzite', $r['mac']);
ok(!in_array($r['mac'], array_column(mock()['vms']['Bazzite']['ifaces'], 'mac'), true), "carte en attente retirée de la configuration (VM allumée)");

echo "\n$passes réussis, $fails échoués\n";
exit($fails ? 1 : 0);

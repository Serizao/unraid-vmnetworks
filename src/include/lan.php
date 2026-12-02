<?php
/*
 * vmnetworks - réseau « local via Wi-Fi » (mode lan).
 *
 * Un pont Wi-Fi est impossible : la borne n'accepte qu'une adresse MAC par appareil, donc une VM
 * reliée à br0 ne peut pas sortir par le Wi-Fi. Ce mode donne quand même aux VM une adresse de
 * votre réseau local : on réserve une petite plage de ce réseau (ex. 192.168.3.192/27), Unraid la
 * route vers un pont virtuel (réseau libvirt « route » limité à l'interface Wi-Fi) et répond aux
 * requêtes ARP du réseau local pour ces adresses (entrées « proxy » sur l'interface Wi-Fi).
 * Les VM reçoivent leur IP du DHCP de ce réseau (pas de la box) et sont joignables depuis le LAN.
 * Limite : la diffusion (broadcast, mDNS, découverte automatique) ne traverse pas.
 */

/** Réseau de la sortie Internet d'Unraid : interface, adresse, sous-réseau, passerelle. */
function vmn_uplink_net(): ?array {
  $up = vmn_uplink();
  if ($up['dev'] === '' || $up['ip'] === '') return null;
  try { $c = vmn_cidr($up['ip']); } catch (VmnError $e) { return null; }
  return ['dev' => $up['dev'], 'ip' => explode('/', $up['ip'])[0], 'prefix' => $c['prefix'], 'c' => $c, 'gw' => $up['gw'], 'wifi' => $up['wifi']];
}

/** Plage proposée pour un réseau local via Wi-Fi : un bloc libre en haut du réseau local. */
function vmn_lan_suggest(?array $nets = null): string {
  $nets = $nets ?? vmn_networks();
  $up = vmn_uplink_net();
  if (!$up || $up['prefix'] > 28) return '';
  $size = $up['prefix'] <= 24 ? 27 : 29;
  $block = 1 << (32 - $size);
  $used = [];
  foreach ($nets as $n) if ($n['subnet'] !== '') { try { $used[] = vmn_cidr($n['subnet']); } catch (VmnError $e) {} }
  $avoid = array_filter([vmn_ip2int($up['ip']), $up['gw'] !== '' ? vmn_ip2int($up['gw']) : null], fn($x) => $x !== null);
  for ($net = $up['c']['bcast'] + 1 - $block; $net >= $up['c']['net'] + $block; $net -= $block) {
    $c = vmn_cidr(vmn_int2ip($net) . '/' . $size);
    foreach ($avoid as $a) if ($a >= $c['net'] && $a <= $c['bcast']) continue 2;
    foreach ($used as $u) if (vmn_overlap($c, $u)) continue 2;
    return $c['cidr'];
  }
  return '';
}

/** Vérifie qu'une plage convient au mode « réseau local via Wi-Fi ». */
function vmn_lan_check(array $c): array {
  $up = vmn_uplink_net();
  if (!$up) throw new VmnError("Unraid n'a pas d'adresse sur le réseau local : impossible de créer un réseau local via Wi-Fi.");
  if ($c['net'] < $up['c']['net'] || $c['bcast'] > $up['c']['bcast'] || $c['prefix'] <= $up['prefix'])
    throw new VmnError("La plage doit être une partie du réseau local {$up['c']['cidr']} (ex. " . (vmn_lan_suggest() ?: 'un /27') . ").");
  foreach (['ip' => "l'adresse d'Unraid", 'gw' => 'la box (passerelle)'] as $k => $what) {
    if ($up[$k] !== '' && vmn_in_cidr($up[$k], $c)) throw new VmnError("La plage {$c['cidr']} contient $what ({$up[$k]}) : choisissez-en une autre.");
  }
  if ($c['prefix'] > 29) throw new VmnError("Plage trop petite : /29 au minimum.");
  foreach (vmn_cfg_load()['wifi_vms'] as $vm => $x) {
    if (vmn_in_cidr($x['ip'], $c)) throw new VmnError("La plage {$c['cidr']} contient {$x['ip']}, l'IP de « $vm » en Wi-Fi direct.");
  }
  return $up;
}

/** Adresses de la plage pour lesquelles Unraid répond sur le réseau local. */
function vmn_lan_addresses(array $n): array {
  $c = vmn_cidr($n['subnet']);
  $r = [];
  for ($i = $c['net'] + 1; $i < $c['bcast']; $i++) $r[] = vmn_int2ip($i);
  return $r;
}

/** Entrées proxy ARP présentes sur une interface. */
function vmn_lan_proxy_list(string $dev): array {
  $out = vmn_run(['ip', '-4', 'neigh', 'show', 'proxy', 'dev', $dev], $rc);
  $r = [];
  if ($rc !== 0) return $r;
  foreach (explode("\n", $out) as $l) if (preg_match('/^(\d+\.\d+\.\d+\.\d+)\b/', trim($l), $m)) $r[$m[1]] = true;
  return $r;
}

/** Ajoute (ou retire) les entrées proxy ARP du réseau sur l'interface de sortie. Renvoie le nombre de changements. */
function vmn_lan_proxy_sync(array $n, bool $on): int {
  $dev = (string)($n['lan_dev'] ?? '');
  if ($dev === '' || $n['subnet'] === '') return 0;
  $have = vmn_lan_proxy_list($dev);
  $lines = [];
  foreach (vmn_lan_addresses($n) as $ip) {
    if ($on && !isset($have[$ip])) $lines[] = "neigh replace proxy $ip dev $dev";
    if (!$on && isset($have[$ip])) $lines[] = "neigh del proxy $ip dev $dev";
  }
  if (!$lines) return 0;
  $f = vmn_tmpfile(implode("\n", $lines) . "\n");
  try {
    $out = vmn_run(['ip', '-force', '-batch', $f], $rc);
    if ($rc !== 0 && $on) throw new VmnError("Réponses ARP sur $dev impossibles : " . trim($out));
  } finally {
    @unlink($f);
  }
  if ($on) {
    // Sans transfert IP ni réponse ARP par proxy, rien ne passe (libvirt active le transfert, on vérifie).
    @file_put_contents((getenv('VMNET_PROC_SYS') ?: '/proc/sys') . '/net/ipv4/ip_forward', "1\n");
  }
  return count($lines);
}

/** Remet les entrées proxy ARP de tous les réseaux locaux via Wi-Fi actifs (Wi-Fi reconnecté, redémarrage…). */
function vmn_lan_ensure_all(?array $cfg = null): array {
  // VM en Wi-Fi direct : leur IP doit être déclarée sur shim-wlan0 (perdue si le Wi-Fi redémarre).
  $report = vmn_wifi_ensure();
  if (!vmn_libvirt_ok()) return $report;
  foreach (vmn_networks($cfg) as $n) {
    if ($n['mode'] !== 'lan' || !$n['active']) continue;
    if (!is_dir(VMN_SYS_NET . '/' . $n['lan_dev'])) { $report[] = "réseau {$n['name']} : interface {$n['lan_dev']} absente"; continue; }
    try {
      $k = vmn_lan_proxy_sync($n, true);
      if ($k) $report[] = "réseau {$n['name']} : $k adresses annoncées sur {$n['lan_dev']}";
    } catch (VmnError $e) { $report[] = "réseau {$n['name']} : " . $e->getMessage(); }
  }
  return $report;
}

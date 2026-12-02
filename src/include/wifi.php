<?php
/*
 * vmnetworks - « Wi-Fi direct » : une VM branchée directement sur wlan0, comme le propose Unraid 7.1+.
 *
 * Unraid crée « shim-wlan0 », une interface ipvtap sur wlan0 (même adresse MAC que le Wi-Fi). La carte
 * de la VM est de type « ethernet » sur shim-wlan0, avec l'adresse MAC du Wi-Fi. Règles d'Unraid :
 * IP fixe dans la VM (pas de DHCP : la box donnerait l'IP d'Unraid), une seule VM allumée à la fois,
 * et l'IP de la VM déclarée sur shim-wlan0 (« ip addr add IP dev shim-wlan0 ») : le plugin s'en charge
 * et la remet après un redémarrage ou une reconnexion du Wi-Fi.
 */

/** Wi-Fi direct possible ? Renvoie l'interface Wi-Fi, son shim, son adresse MAC et le réseau local. */
function vmn_wifi_direct(): ?array {
  $up = vmn_uplink_net();
  foreach (glob(VMN_SYS_NET . '/*/wireless', GLOB_ONLYDIR) ?: [] as $p) {
    $dev = basename(dirname($p));
    $shim = "shim-$dev";
    $mac = strtolower(trim((string)@file_get_contents(VMN_SYS_NET . "/$dev/address")));
    $ok = is_dir(VMN_SYS_NET . "/$shim") && preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/', $mac);
    $info = ['dev' => $dev, 'shim' => $shim, 'mac' => $mac, 'available' => (bool)$ok,
             'reason' => $ok ? '' : "interface $shim absente (Wi-Fi d'Unraid 7.1+ non activé ?)", 'net' => null];
    if ($up && $up['dev'] === $dev) $info['net'] = $up;
    elseif ($ok) { $info['available'] = false; $info['reason'] = "$dev n'est pas la sortie réseau d'Unraid"; }
    return $info;
  }
  return null;
}

/** IP proposée pour une VM en Wi-Fi direct : une adresse libre vers le milieu du réseau local. */
function vmn_wifi_suggest_ip(array $w, array $cfg): string {
  $c = $w['net']['c'];
  $taken = array_merge([$w['net']['ip'], $w['net']['gw']], array_column($cfg['wifi_vms'], 'ip'));
  for ($i = $c['net'] + 50; $i < $c['bcast']; $i++) {
    $ip = vmn_int2ip($i);
    if (!in_array($ip, $taken, true)) return $ip;
  }
  return '';
}

/** Cette carte est-elle la carte Wi-Fi direct ? */
function vmn_wifi_is_iface(array $if, ?array $w): bool {
  if (!$w || $if['type'] !== 'ethernet') return false;
  return $if['iface'] === $w['shim'] || $if['mac'] === $w['mac'];
}

/** Adresses déclarées sur shim-wlan0. */
function vmn_wifi_shim_addrs(string $shim): array {
  $out = vmn_run(['ip', '-o', '-4', 'addr', 'show', 'dev', $shim], $rc);
  $r = [];
  if ($rc === 0) foreach (explode("\n", $out) as $l) if (preg_match('/\binet (\d+\.\d+\.\d+\.\d+)\//', $l, $m)) $r[$m[1]] = true;
  return $r;
}

/** VM allumées (autres que $except) qui utilisent déjà le Wi-Fi direct. */
function vmn_wifi_running_users(array $w, string $except = ''): array {
  $r = [];
  foreach (vmn_vm_names() as $vm) {
    if ($vm === $except || vmn_domstate($vm) !== 'running') continue;
    foreach (vmn_domiflist($vm) as $i) if (vmn_wifi_is_iface($i, $w)) { $r[] = $vm; break; }
  }
  return $r;
}

/** Vérifie l'IP fixe d'une VM en Wi-Fi direct. */
function vmn_wifi_check_ip(string $ip, array $w, array $cfg, string $vm): void {
  $net = $w['net'];
  if (!$net) throw new VmnError("Unraid n'a pas d'adresse sur le Wi-Fi.");
  if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) throw new VmnError("Indiquez l'IP fixe que la VM aura sur votre réseau local (ex. " . vmn_int2ip($net['c']['net'] + 50) . ").");
  if (!vmn_host_in_cidr($ip, $net['c'])) throw new VmnError("L'IP $ip n'est pas dans votre réseau local {$net['c']['cidr']}.");
  if ($ip === $net['ip']) throw new VmnError("$ip est l'adresse d'Unraid.");
  if ($ip === $net['gw']) throw new VmnError("$ip est l'adresse de la box.");
  foreach ($cfg['wifi_vms'] as $other => $x) if ($other !== $vm && $x['ip'] === $ip) throw new VmnError("$ip est déjà donnée à la VM « $other ».");
  foreach (vmn_networks($cfg) as $n) {
    if ($n['mode'] === 'lan' && $n['subnet'] !== '' && vmn_in_cidr($ip, vmn_cidr($n['subnet'])))
      throw new VmnError("$ip fait partie du réseau local via Wi-Fi « {$n['name']} » : choisissez une IP en dehors de {$n['subnet']}.");
  }
}

/** Ajoute la carte Wi-Fi direct à une VM. */
function vmn_link_vm_wifi(string $vm, string $ip, string $model): array {
  $cfg = vmn_cfg_load();
  $w = vmn_wifi_direct();
  if (!$w || !$w['available']) throw new VmnError("Wi-Fi direct indisponible : " . ($w['reason'] ?? "pas d'interface Wi-Fi"));
  foreach (array_merge(vmn_domiflist($vm), vmn_domiflist($vm, true)) as $i) {
    if (vmn_wifi_is_iface($i, $w)) throw new VmnError("« $vm » a déjà une carte en Wi-Fi direct (une seule possible).");
  }
  vmn_wifi_check_ip($ip, $w, $cfg, $vm);
  $model = htmlspecialchars($model, ENT_QUOTES | ENT_XML1);
  $xml = "<interface type='ethernet'>\n  <mac address='{$w['mac']}'/>\n  <target dev='{$w['shim']}' managed='no'/>\n  <model type='$model'/>\n</interface>\n";
  $file = vmn_tmpfile($xml);
  $running = vmn_domstate($vm) === 'running';
  $others = vmn_wifi_running_users($w, $vm);
  $live = false;
  $why = '';
  try {
    if ($running && $others) {
      $why = 'le Wi-Fi direct est déjà utilisé par « ' . implode('», «', $others) . ' », allumée (une seule VM à la fois)';
    } elseif ($running) {
      $out = vmn_run(['virsh', 'attach-device', $vm, $file, '--config', '--live'], $rc);
      if ($rc === 0) $live = true;
      else $why = vmn_hotplug_reason($out);
    }
    if (!$live) vmn_must(['virsh', 'attach-device', $vm, $file, '--config'], "Ajout de la carte Wi-Fi direct à « $vm »");
  } finally {
    @unlink($file);
  }
  $cfg = vmn_cfg_load();
  $cfg['wifi_vms'][$vm] = ['ip' => $ip, 'dev' => $w['dev']];
  vmn_cfg_save($cfg);
  vmn_wifi_ensure($cfg);
  $net = $w['net'];
  vmn_log("VM $vm : Wi-Fi direct, IP $ip" . ($running && !$live ? " (au prochain démarrage : $why)" : ''));
  return ['vm' => $vm, 'mac' => $w['mac'], 'bridge' => $w['shim'], 'model' => $model, 'live' => $live,
          'pending' => $running && !$live, 'reason' => $why, 'wifi' => true,
          'others' => array_values(array_filter(array_keys($cfg['wifi_vms']), fn($x) => $x !== $vm)),
          'static' => ['ip' => $ip, 'prefix' => $net['prefix'], 'mask' => vmn_netmask($net['prefix']), 'gw' => $net['gw'], 'dns' => $net['gw']]];
}

/** VM qui ont une carte Wi-Fi direct dans leur configuration. */
function vmn_wifi_has_iface(string $vm, array $w): bool {
  foreach (array_merge(vmn_domiflist($vm, true), vmn_domiflist($vm)) as $i) if (vmn_wifi_is_iface($i, $w)) return true;
  return false;
}

/** Indique l'IP fixe d'une VM déjà branchée en Wi-Fi direct (par exemple depuis le formulaire d'Unraid). */
function vmn_wifi_set_ip(string $vm, string $ip): array {
  $cfg = vmn_cfg_load();
  $w = vmn_wifi_direct();
  if (!$w || !$w['available']) throw new VmnError("Wi-Fi direct indisponible : " . ($w['reason'] ?? "pas d'interface Wi-Fi"));
  if (!vmn_vm_exists($vm)) throw new VmnError("VM introuvable : $vm");
  if (!vmn_wifi_has_iface($vm, $w)) throw new VmnError("« $vm » n'a pas de carte en Wi-Fi direct.");
  vmn_wifi_check_ip($ip, $w, $cfg, $vm);
  $old = $cfg['wifi_vms'][$vm]['ip'] ?? '';
  if ($old !== '' && $old !== $ip && isset(vmn_wifi_shim_addrs($w['shim'])[$old])) vmn_run(['ip', 'addr', 'del', $old . '/32', 'dev', $w['shim']]);
  $cfg['wifi_vms'][$vm] = ['ip' => $ip, 'dev' => $w['dev']];
  vmn_cfg_save($cfg);
  vmn_wifi_ensure($cfg);
  vmn_log("VM $vm : Wi-Fi direct, IP $ip");
  $net = $w['net'];
  return ['vm' => $vm, 'wifi' => true,
          'static' => ['ip' => $ip, 'prefix' => $net['prefix'], 'mask' => vmn_netmask($net['prefix']), 'gw' => $net['gw'], 'dns' => $net['gw']]];
}

/** Déclare les IP des VM en Wi-Fi direct sur shim-wlan0 ; oublie les VM qui n'ont plus de carte Wi-Fi direct. */
function vmn_wifi_ensure(?array $cfg = null): array {
  $cfg = $cfg ?? vmn_cfg_load();
  $w = vmn_wifi_direct();
  $report = [];
  if (!$w || !$w['available']) return $report;
  $have = vmn_wifi_shim_addrs($w['shim']);
  if (vmn_libvirt_ok()) {
    // Carte retirée hors du plugin (formulaire d'Unraid, VM supprimée) : on oublie son IP.
    $gone = array_filter(array_keys($cfg['wifi_vms']), fn($vm) => !vmn_vm_exists((string)$vm) || !vmn_wifi_has_iface((string)$vm, $w));
    foreach ($gone as $vm) {
      $ip = $cfg['wifi_vms'][$vm]['ip'];
      unset($cfg['wifi_vms'][$vm]);
      if (isset($have[$ip])) { vmn_run(['ip', 'addr', 'del', $ip . '/32', 'dev', $w['shim']]); unset($have[$ip]); }
      $report[] = "Wi-Fi direct : « $vm » n'a plus de carte Wi-Fi direct, IP $ip libérée";
    }
    if ($gone) vmn_cfg_save($cfg);
  }
  foreach ($cfg['wifi_vms'] as $vm => $x) {
    if (isset($have[$x['ip']])) continue;
    vmn_run(['ip', 'addr', 'add', $x['ip'] . '/32', 'dev', $w['shim']], $rc);
    $report[] = "Wi-Fi direct : $vm ({$x['ip']}) " . ($rc === 0 ? 'déclarée sur ' . $w['shim'] : 'impossible à déclarer');
  }
  return $report;
}

/** La VM n'utilise plus le Wi-Fi direct : on retire son IP de shim-wlan0. */
function vmn_wifi_forget(string $vm): void {
  $cfg = vmn_cfg_load();
  $x = $cfg['wifi_vms'][$vm] ?? null;
  if (!$x) return;
  unset($cfg['wifi_vms'][$vm]);
  vmn_cfg_save($cfg);
  $w = vmn_wifi_direct();
  if ($w && isset(vmn_wifi_shim_addrs($w['shim'])[$x['ip']])) vmn_run(['ip', 'addr', 'del', $x['ip'] . '/32', 'dev', $w['shim']]);
}

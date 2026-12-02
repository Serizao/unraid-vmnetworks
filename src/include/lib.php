<?php
/*
 * vmnetworks - Gestion des réseaux virtuels des VM pour Unraid
 * Bibliothèque principale (libvirt, DHCP, DNS, VLAN, Docker, routeurs virtuels)
 *
 * Toutes les commandes externes passent par vmn_run() avec des arguments
 * échappés un par un : aucune saisie utilisateur n'est concaténée telle quelle.
 */

class VmnError extends Exception {}

define('VMN_PLUGIN', 'vmnetworks');
define('VMN_CFG_DIR', getenv('VMNET_CFG_DIR') ?: '/boot/config/plugins/vmnetworks');
define('VMN_CFG_FILE', VMN_CFG_DIR . '/config.json');
define('VMN_RUN_DIR', getenv('VMNET_RUN_DIR') ?: '/var/lib/vmnetworks');
define('VMN_PLUGIN_DIR', getenv('VMNET_PLUGIN_DIR') ?: '/usr/local/emhttp/plugins/vmnetworks');
define('VMN_LIBVIRT_STATUS_DIR', getenv('VMNET_LIBVIRT_STATUS_DIR') ?: '/var/lib/libvirt/dnsmasq');
define('VMN_SYS_NET', getenv('VMNET_SYS_NET') ?: '/sys/class/net');
define('VMN_DOCKER_AUTOSTART', getenv('VMNET_DOCKER_AUTOSTART') ?: '/var/lib/docker/unraid-autostart');
define('VMN_DOCKER_PREFIX', 'vmnet-');
define('VMN_ROUTER_PREFIX', 'vmnet-router-');
define('VMN_SYSTEM_NETS', ['default']);
define('VMN_PROXY_NAME', 'vmnet-proxy');
define('VMN_PROC_NET', getenv('VMNET_PROC_NET') ?: '/proc/net');

/* ------------------------------------------------------------------ */
/* Utilitaires                                                         */
/* ------------------------------------------------------------------ */

function vmn_log(string $msg): void {
  if (function_exists('openlog')) {
    openlog(VMN_PLUGIN, LOG_PID, LOG_USER);
    syslog(LOG_INFO, $msg);
    closelog();
  }
}

/** Exécute une commande. $argv est un tableau : chaque élément est échappé. */
function vmn_run(array $argv, ?int &$rc = null): string {
  $cmd = implode(' ', array_map('escapeshellarg', $argv)) . ' 2>&1';
  $out = [];
  exec($cmd, $out, $rc);
  return implode("\n", $out);
}

/** Exécute une commande et lève une erreur lisible si elle échoue. */
function vmn_must(array $argv, string $what): string {
  $out = vmn_run($argv, $rc);
  if ($rc !== 0) {
    vmn_log("échec: $what: " . $out);
    throw new VmnError($what . ' : ' . trim(preg_replace('/^error:\s*/mi', '', $out)));
  }
  return $out;
}

function vmn_tmpfile(string $content): string {
  if (!is_dir(VMN_RUN_DIR)) @mkdir(VMN_RUN_DIR, 0755, true);
  $f = tempnam(VMN_RUN_DIR, 'xml');
  file_put_contents($f, $content);
  return $f;
}

/* ------------------------------------------------------------------ */
/* Configuration du plugin                                             */
/* ------------------------------------------------------------------ */

function vmn_cfg_default(): array {
  return ['version' => 1, 'layout' => [], 'networks' => [], 'docker_links' => [], 'routers' => [], 'proxy' => vmn_proxy_default(), 'unpublished' => [], 'wifi_vms' => []];
}

function vmn_cfg_load(): array {
  $cfg = vmn_cfg_default();
  if (is_file(VMN_CFG_FILE)) {
    $j = json_decode((string)file_get_contents(VMN_CFG_FILE), true);
    if (is_array($j)) $cfg = array_replace($cfg, $j);
  }
  foreach (['layout', 'networks', 'docker_links', 'routers', 'proxy', 'unpublished', 'wifi_vms'] as $k) {
    if (!is_array($cfg[$k] ?? null)) $cfg[$k] = [];
  }
  $cfg['proxy'] = array_replace(vmn_proxy_default(), $cfg['proxy']);
  foreach (['rules', 'joins'] as $k) if (!is_array($cfg['proxy'][$k])) $cfg['proxy'][$k] = [];
  return $cfg;
}

function vmn_cfg_save(array $cfg): void {
  if (!is_dir(VMN_CFG_DIR)) @mkdir(VMN_CFG_DIR, 0755, true);
  $tmp = VMN_CFG_FILE . '.tmp';
  file_put_contents($tmp, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
  rename($tmp, VMN_CFG_FILE);
}

/** Verrou global pour les actions qui modifient quelque chose. */
function vmn_lock() {
  if (!is_dir(VMN_RUN_DIR)) @mkdir(VMN_RUN_DIR, 0755, true);
  $fh = fopen(VMN_RUN_DIR . '/lock', 'c');
  if ($fh) flock($fh, LOCK_EX);
  return $fh;
}

/* ------------------------------------------------------------------ */
/* Validation                                                          */
/* ------------------------------------------------------------------ */

function vmn_valid_net_name(string $n): string {
  if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,30}$/', $n))
    throw new VmnError("Nom de réseau invalide : lettres, chiffres, « - » et « _ » uniquement (31 caractères max).");
  return $n;
}

function vmn_valid_mac(string $m): string {
  $m = strtolower(trim($m));
  if (!preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/', $m)) throw new VmnError("Adresse MAC invalide : $m");
  return $m;
}

function vmn_valid_hostname(string $h): string {
  $h = trim($h);
  if (!preg_match('/^[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/', $h))
    throw new VmnError("Nom d'hôte invalide : $h (lettres, chiffres et tirets).");
  return strtolower($h);
}

function vmn_hostname_from(string $s): string {
  $h = strtolower(preg_replace('/[^A-Za-z0-9-]+/', '-', $s));
  $h = trim(substr($h, 0, 63), '-');
  return $h !== '' ? $h : 'hote';
}

function vmn_valid_domain(string $d): string {
  $d = strtolower(trim($d));
  if ($d === '') return '';
  if (!preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $d) || strlen($d) > 200)
    throw new VmnError("Nom de domaine invalide : $d");
  return $d;
}

function vmn_valid_container_name(string $c): string {
  $c = ltrim($c, '/');
  if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/', $c)) throw new VmnError("Nom de conteneur invalide : $c");
  return $c;
}

function vmn_valid_router_id(string $r): string {
  if (!preg_match('/^r[0-9]{1,4}$/', $r)) throw new VmnError("Identifiant de routeur invalide.");
  return $r;
}

function vmn_bool($v): bool {
  return $v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'on' || $v === 'yes';
}

/* ------------------------------------------------------------------ */
/* Calculs IPv4                                                        */
/* ------------------------------------------------------------------ */

function vmn_ip2int(string $ip): int {
  $ip = trim($ip);
  if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) throw new VmnError("Adresse IP invalide : $ip");
  return ip2long($ip) & 0xFFFFFFFF;
}

function vmn_int2ip(int $n): string {
  return long2ip($n & 0xFFFFFFFF);
}

/** Analyse « a.b.c.d/p » et renvoie le réseau normalisé. */
function vmn_cidr(string $cidr): array {
  if (!preg_match('#^\s*(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})\s*$#', $cidr, $m))
    throw new VmnError("Sous-réseau invalide : « $cidr » (exemple : 10.10.10.0/24).");
  $p = (int)$m[2];
  if ($p > 32) throw new VmnError("Préfixe invalide : /$p");
  $ip = vmn_ip2int($m[1]);
  $mask = $p === 0 ? 0 : ((0xFFFFFFFF << (32 - $p)) & 0xFFFFFFFF);
  $net = $ip & $mask;
  $size = 1 << (32 - $p);
  return ['net' => $net, 'prefix' => $p, 'mask' => $mask, 'size' => $size,
          'bcast' => $net + $size - 1, 'cidr' => vmn_int2ip($net) . '/' . $p];
}

function vmn_in_cidr(string $ip, array $c): bool {
  $i = vmn_ip2int($ip);
  return $i >= $c['net'] && $i <= $c['bcast'];
}

function vmn_host_in_cidr(string $ip, array $c): bool {
  $i = vmn_ip2int($ip);
  return $i > $c['net'] && $i < $c['bcast'];
}

function vmn_overlap(array $a, array $b): bool {
  return $a['net'] <= $b['bcast'] && $b['net'] <= $a['bcast'];
}

function vmn_netmask(int $p): string {
  return vmn_int2ip($p === 0 ? 0 : ((0xFFFFFFFF << (32 - $p)) & 0xFFFFFFFF));
}

/** Plage réservée aux conteneurs Docker : un bloc en fin de sous-réseau. */
function vmn_default_docker_range(array $c): string {
  $dp = min(max($c['prefix'] + 3, 24), 30);
  if ($dp <= $c['prefix']) $dp = $c['prefix'] + 1;
  if ($dp > 30) return '';
  $dsize = 1 << (32 - $dp);
  return vmn_int2ip($c['bcast'] + 1 - $dsize) . '/' . $dp;
}

/** Plage DHCP par défaut, placée avant la plage Docker. */
function vmn_default_dhcp(array $c, string $dockerRange): array {
  if ($c['size'] >= 64) {
    $start = $c['net'] + (int)ceil($c['size'] * 0.39);
    $end = $c['net'] + (int)floor($c['size'] * 0.78);
  } else {
    $start = $c['net'] + 2;
    $end = $c['bcast'] - 1;
  }
  if ($dockerRange !== '') {
    $d = vmn_cidr($dockerRange);
    if ($end >= $d['net']) $end = $d['net'] - 1;
  }
  if ($end < $start) $end = $start;
  return ['start' => vmn_int2ip($start), 'end' => vmn_int2ip($end)];
}

/* ------------------------------------------------------------------ */
/* Libvirt                                                             */
/* ------------------------------------------------------------------ */

function vmn_libvirt_ok(): bool {
  static $ok = null;
  if ($ok === null) { vmn_run(['virsh', 'net-list', '--all', '--name'], $rc); $ok = ($rc === 0); }
  return $ok;
}

function vmn_lines(string $s): array {
  return array_values(array_filter(array_map('trim', explode("\n", $s)), fn($l) => $l !== ''));
}

function vmn_net_names(): array {
  if (!vmn_libvirt_ok()) return [];
  return vmn_lines(vmn_run(['virsh', 'net-list', '--all', '--name']));
}

function vmn_net_info(string $name): array {
  $out = vmn_run(['virsh', 'net-info', $name], $rc);
  $info = ['active' => false, 'autostart' => false, 'persistent' => false, 'bridge' => ''];
  if ($rc !== 0) return $info;
  foreach (explode("\n", $out) as $l) {
    if (!preg_match('/^\s*([^:]+):\s*(.*)$/', $l, $m)) continue;
    $k = strtolower(trim($m[1])); $v = trim($m[2]);
    if ($k === 'active') $info['active'] = ($v === 'yes');
    elseif ($k === 'autostart') $info['autostart'] = ($v === 'yes');
    elseif ($k === 'persistent') $info['persistent'] = ($v === 'yes');
    elseif ($k === 'bridge') $info['bridge'] = $v;
  }
  return $info;
}

function vmn_net_xml(string $name): string {
  return vmn_must(['virsh', 'net-dumpxml', '--inactive', $name], "Lecture du réseau $name");
}

/** Transforme le XML libvirt d'un réseau en tableau simple. */
function vmn_parse_net_xml(string $xml): array {
  $prev = libxml_use_internal_errors(true);
  $x = simplexml_load_string($xml);
  libxml_use_internal_errors($prev);
  if (!$x) throw new VmnError("XML de réseau illisible.");
  $r = [
    'name' => (string)$x->name, 'uuid' => (string)$x->uuid,
    'bridge' => isset($x->bridge) ? (string)$x->bridge['name'] : '',
    'forward' => isset($x->forward) ? ((string)$x->forward['mode'] ?: 'nat') : '',
    'forward_dev' => isset($x->forward) ? (string)$x->forward['dev'] : '',
    'domain' => isset($x->domain) ? (string)$x->domain['name'] : '',
    'dns_hosts' => [], 'ip' => null, 'dhcp' => null,
  ];
  if (isset($x->dns)) {
    foreach ($x->dns->host as $h) {
      $names = [];
      foreach ($h->hostname as $hn) $names[] = (string)$hn;
      $r['dns_hosts'][] = ['ip' => (string)$h['ip'], 'names' => $names];
    }
  }
  foreach ($x->ip as $ip) {
    $fam = (string)$ip['family'];
    if ($fam !== '' && $fam !== 'ipv4') continue;
    $addr = (string)$ip['address'];
    if (!filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) continue;
    $prefix = (string)$ip['prefix'];
    if ($prefix === '' && (string)$ip['netmask'] !== '') {
      $prefix = (string)(32 - (int)log((~vmn_ip2int((string)$ip['netmask']) & 0xFFFFFFFF) + 1, 2));
    }
    if ($prefix === '') $prefix = '24';
    $c = vmn_cidr($addr . '/' . (int)$prefix);
    $r['ip'] = ['address' => $addr, 'prefix' => (int)$prefix, 'cidr' => $c['cidr']];
    if (isset($ip->dhcp)) {
      $d = ['start' => '', 'end' => '', 'hosts' => []];
      if (isset($ip->dhcp->range)) {
        $d['start'] = (string)$ip->dhcp->range[0]['start'];
        $d['end'] = (string)$ip->dhcp->range[0]['end'];
      }
      foreach ($ip->dhcp->host as $h) {
        $d['hosts'][] = ['mac' => strtolower((string)$h['mac']), 'ip' => (string)$h['ip'], 'name' => (string)$h['name']];
      }
      $r['dhcp'] = $d;
    }
    break; // seule la première adresse IPv4 est gérée
  }
  // Mode simplifié présenté à l'utilisateur
  if ($r['forward'] === 'bridge' || $r['forward'] === 'passthrough') $r['mode'] = 'bridge';
  elseif ($r['ip'] === null) $r['mode'] = 'l2';
  elseif ($r['forward'] === 'nat') $r['mode'] = 'nat';
  elseif ($r['forward'] === 'route') $r['mode'] = 'route';
  elseif ($r['forward'] === '') $r['mode'] = 'isolated';
  else $r['mode'] = 'other';
  return $r;
}

/**
 * Construit le XML libvirt d'un réseau.
 * $n : name, uuid?, bridge, mode (isolated|nat|route|l2), host_ip, prefix,
 *      dhcp{enabled,start,end,hosts[]}, domain, dns_hosts[{ip,names[]}]
 */
function vmn_build_net_xml(array $n): string {
  $d = new DOMDocument('1.0');
  $d->formatOutput = true;
  $net = $d->createElement('network');
  $d->appendChild($net);
  $add = function (DOMElement $parent, string $tag, array $attrs = [], ?string $text = null) use ($d): DOMElement {
    $e = $d->createElement($tag);
    foreach ($attrs as $k => $v) $e->setAttribute($k, (string)$v);
    if ($text !== null) $e->appendChild($d->createTextNode($text));
    $parent->appendChild($e);
    return $e;
  };
  $add($net, 'name', [], $n['name']);
  if (!empty($n['uuid'])) $add($net, 'uuid', [], $n['uuid']);
  if (in_array($n['mode'], ['nat', 'route'], true)) $add($net, 'forward', ['mode' => $n['mode']]);
  // Réseau local via Wi-Fi : routé, et seulement vers l'interface de sortie.
  if ($n['mode'] === 'lan') $add($net, 'forward', ['mode' => 'route', 'dev' => $n['lan_dev']]);
  $add($net, 'bridge', ['name' => $n['bridge'], 'stp' => 'on', 'delay' => '0']);
  if ($n['mode'] !== 'l2') {
    if (!empty($n['domain'])) $add($net, 'domain', ['name' => $n['domain'], 'localOnly' => 'yes']);
    if (!empty($n['dns_hosts'])) {
      $dns = $add($net, 'dns');
      foreach ($n['dns_hosts'] as $h) {
        $he = $add($dns, 'host', ['ip' => $h['ip']]);
        foreach ($h['names'] as $hn) $add($he, 'hostname', [], $hn);
      }
    }
    $ip = $add($net, 'ip', ['address' => $n['host_ip'], 'prefix' => (string)$n['prefix']]);
    $dh = $n['dhcp'] ?? [];
    $hosts = $dh['hosts'] ?? [];
    if (!empty($dh['enabled']) || $hosts) {
      $de = $add($ip, 'dhcp');
      if (!empty($dh['enabled'])) $add($de, 'range', ['start' => $dh['start'], 'end' => $dh['end']]);
      foreach ($hosts as $h) {
        $attrs = ['mac' => $h['mac'], 'ip' => $h['ip']];
        if (!empty($h['name'])) $attrs['name'] = $h['name'];
        $add($de, 'host', $attrs);
      }
    }
  }
  return $d->saveXML($net);
}

function vmn_net_define(string $xml): void {
  $f = vmn_tmpfile($xml);
  try { vmn_must(['virsh', 'net-define', $f], "Définition du réseau"); }
  finally { @unlink($f); }
}

/* ------------------------------------------------------------------ */
/* Ponts de l'hôte (br0, VLAN…)                                        */
/* ------------------------------------------------------------------ */

function vmn_host_addrs(): array {
  // nom d'interface => [ ['ip'=>..., 'prefix'=>...], ... ]
  $out = vmn_run(['ip', '-o', '-4', 'addr', 'show'], $rc);
  $r = [];
  if ($rc !== 0) return $r;
  foreach (explode("\n", $out) as $l) {
    if (preg_match('/^\d+:\s+([^\s@:]+)\S*\s+inet\s+(\d+\.\d+\.\d+\.\d+)\/(\d+)/', $l, $m)) {
      $r[$m[1]][] = ['ip' => $m[2], 'prefix' => (int)$m[3]];
    }
  }
  return $r;
}

function vmn_default_route(): array {
  $out = vmn_run(['ip', '-4', 'route', 'show', 'default'], $rc);
  if ($rc === 0 && preg_match('/default via (\S+) dev (\S+)/', $out, $m)) return ['gw' => $m[1], 'dev' => $m[2]];
  return ['gw' => '', 'dev' => ''];
}

function vmn_host_bridges(array $libvirtBridges): array {
  $r = [];
  $addrs = vmn_host_addrs();
  foreach (glob(VMN_SYS_NET . '/*/bridge', GLOB_ONLYDIR) ?: [] as $p) {
    $name = basename(dirname($p));
    if (in_array($name, $libvirtBridges, true)) continue;
    if ($name === 'docker0' || str_starts_with($name, 'br-') || str_starts_with($name, 'virbr')) continue;
    $vlan = preg_match('/\.(\d+)$/', $name, $m) ? (int)$m[1] : null;
    $carrier = @file_get_contents(VMN_SYS_NET . "/$name/carrier");
    $ip = $addrs[$name][0] ?? null;
    $r[] = ['name' => $name, 'vlan' => $vlan,
            'ip' => $ip ? $ip['ip'] . '/' . $ip['prefix'] : '',
            'link' => trim((string)$carrier) === '1',
            'apipa' => $ip ? str_starts_with($ip['ip'], '169.254.') : false];
  }
  usort($r, fn($a, $b) => strnatcmp($a['name'], $b['name']));
  return $r;
}

function vmn_existing_ifaces(): array {
  return array_map('basename', glob(VMN_SYS_NET . '/*') ?: []);
}

/* ------------------------------------------------------------------ */
/* Machines virtuelles                                                 */
/* ------------------------------------------------------------------ */

function vmn_vm_names(): array {
  if (!vmn_libvirt_ok()) return [];
  $out = vmn_run(['virsh', 'list', '--all', '--name'], $rc);
  if ($rc !== 0) return [];
  return array_values(array_filter(array_map('rtrim', explode("\n", $out)), fn($l) => trim($l) !== ''));
}

function vmn_domstate(string $vm): string {
  return trim(vmn_run(['virsh', 'domstate', $vm]));
}

function vmn_domiflist(string $vm, bool $inactive = false): array {
  $out = vmn_run(array_merge(['virsh', 'domiflist'], $inactive ? ['--inactive'] : [], [$vm]), $rc);
  $r = [];
  if ($rc !== 0) return $r;
  $past = false;
  foreach (explode("\n", $out) as $l) {
    if (!$past) { if (preg_match('/^\s*-{5,}/', $l)) $past = true; continue; }
    $f = preg_split('/\s+/', trim($l));
    if (count($f) < 5) continue;
    $r[] = ['iface' => $f[0], 'type' => $f[1], 'source' => $f[2], 'model' => $f[3], 'mac' => strtolower($f[4])];
  }
  return $r;
}

function vmn_domifaddr(string $vm, string $source): array {
  $out = vmn_run(['virsh', 'domifaddr', $vm, '--source', $source], $rc);
  $r = [];
  if ($rc !== 0) return $r;
  $past = false;
  foreach (explode("\n", $out) as $l) {
    if (!$past) { if (preg_match('/^\s*-{5,}/', $l)) $past = true; continue; }
    $f = preg_split('/\s+/', trim($l));
    if (count($f) >= 4 && $f[2] === 'ipv4') $r[strtolower($f[1])] = explode('/', $f[3])[0];
  }
  return $r;
}

function vmn_vm_exists(string $vm): bool {
  return in_array($vm, vmn_vm_names(), true);
}

function vmn_all_vm_macs(): array {
  $m = [];
  foreach (vmn_vm_names() as $vm) foreach (vmn_domiflist($vm) as $if) $m[$if['mac']] = $vm;
  return $m;
}

function vmn_random_mac(): string {
  $used = vmn_all_vm_macs();
  for ($i = 0; $i < 100; $i++) {
    $mac = sprintf('52:54:00:%02x:%02x:%02x', random_int(0, 255), random_int(0, 255), random_int(0, 255));
    if (!isset($used[$mac])) return $mac;
  }
  throw new VmnError("Impossible de générer une adresse MAC libre.");
}

/** Rebranche les interfaces des VM allumées sur le pont (après redémarrage d'un réseau). */
function vmn_reattach_taps(string $bridge): void {
  foreach (vmn_vm_names() as $vm) {
    if (vmn_domstate($vm) !== 'running') continue;
    foreach (vmn_domiflist($vm) as $if) {
      if ($if['source'] === $bridge && $if['iface'] !== '-' && $if['iface'] !== '') {
        vmn_run(['ip', 'link', 'set', $if['iface'], 'master', $bridge]);
        vmn_run(['ip', 'link', 'set', $if['iface'], 'up']);
      }
    }
  }
}

/* ------------------------------------------------------------------ */
/* Docker                                                              */
/* ------------------------------------------------------------------ */

function vmn_docker_ok(): bool {
  static $ok = null;
  if ($ok === null) { vmn_run(['docker', 'version', '--format', '{{.Server.Version}}'], $rc); $ok = ($rc === 0); }
  return $ok;
}

/** Liste des conteneurs avec leurs réseaux Docker et leurs ports. */
function vmn_containers(): array {
  if (!vmn_docker_ok()) return [];
  $out = vmn_run(['docker', 'ps', '-a', '--format', '{{.ID}}'], $rc);
  if ($rc !== 0) return [];
  $ids = vmn_lines($out);
  if (!$ids) return [];
  // Une ligne JSON par conteneur : robuste même si un nom ou une étiquette contient un séparateur.
  $fmt = '[{{json .Name}},{{json .State.Status}},{{json .Config.Image}},{{json .Config.Labels}},{{json .NetworkSettings.Networks}},'
       . '{{json .NetworkSettings.Ports}},{{json .Config.ExposedPorts}},{{json .HostConfig.NetworkMode}}]';
  $out = vmn_run(array_merge(['docker', 'inspect', '--format', $fmt], $ids), $rc);
  $r = [];
  foreach (explode("\n", $out) as $l) {
    $j = json_decode($l, true);
    if (!is_array($j) || count($j) < 8) continue;
    $name = ltrim((string)$j[0], '/');
    $nets = [];
    foreach ((array)$j[4] as $nn => $nv) {
      $nets[$nn] = ['ip' => $nv['IPAddress'] ?? '', 'mac' => strtolower($nv['MacAddress'] ?? '')];
    }
    $labels = (array)$j[3];
    $mode = (string)$j[7];
    $r[$name] = ['name' => $name, 'state' => (string)$j[1], 'image' => (string)$j[2],
                 'router' => $labels['vmnetworks.router'] ?? '', 'proxy' => isset($labels['vmnetworks.proxy']),
                 'network_mode' => $mode, 'networks' => $nets,
                 'ports' => vmn_parse_ports((array)$j[5], (array)$j[6], $mode === 'host')];
  }
  ksort($r, SORT_NATURAL | SORT_FLAG_CASE);
  return $r;
}

/**
 * Ports d'un conteneur : publiés sur Unraid (NetworkSettings.Ports) et seulement exposés (Config.ExposedPorts).
 * Renvoie [{port, proto, host_port}] ; host_port vide = port joignable seulement depuis les réseaux du conteneur.
 */
function vmn_parse_ports(array $published, array $exposed, bool $hostMode): array {
  $list = [];
  foreach (array_unique(array_merge(array_keys($published), array_keys($exposed))) as $key) {
    if (!preg_match('#^(\d+)/(tcp|udp|sctp)$#', (string)$key, $m)) continue;
    $hp = '';
    foreach ((array)($published[$key] ?? []) as $b) if (!empty($b['HostPort'])) { $hp = (string)$b['HostPort']; break; }
    if ($hostMode) $hp = $m[1];
    $list[] = ['port' => (int)$m[1], 'proto' => $m[2], 'host_port' => $hp];
  }
  // Ports publiés d'abord, puis TCP, puis par numéro : les plus utiles en tête.
  usort($list, fn($a, $b) => [$a['host_port'] === '', $a['proto'] !== 'tcp', $a['port']] <=> [$b['host_port'] === '', $b['proto'] !== 'tcp', $b['port']]);
  return $list;
}

function vmn_docker_net_exists(string $dn): bool {
  vmn_run(['docker', 'network', 'inspect', $dn], $rc);
  return $rc === 0;
}

function vmn_docker_net_info(string $dn): ?array {
  $out = vmn_run(['docker', 'network', 'inspect', '--format', '{{json .}}', $dn], $rc);
  if ($rc !== 0) return null;
  $j = json_decode($out, true);
  return is_array($j) ? $j : null;
}

function vmn_docker_used_ips(string $dn): array {
  $info = vmn_docker_net_info($dn);
  $ips = [];
  foreach ((array)($info['Containers'] ?? []) as $c) {
    if (!empty($c['IPv4Address'])) $ips[] = explode('/', $c['IPv4Address'])[0];
  }
  return $ips;
}

function vmn_docker_autostart_list(): array {
  if (!is_file(VMN_DOCKER_AUTOSTART)) return [];
  $r = [];
  foreach (vmn_lines((string)file_get_contents(VMN_DOCKER_AUTOSTART)) as $l) $r[] = preg_split('/\s+/', $l)[0];
  return $r;
}

/* ------------------------------------------------------------------ */
/* Modèle unifié des réseaux                                           */
/* ------------------------------------------------------------------ */

/** Charge tous les réseaux libvirt dans un format unifié pour l'interface. */
function vmn_networks(?array $cfg = null): array {
  $cfg = $cfg ?? vmn_cfg_load();
  $r = [];
  foreach (vmn_net_names() as $name) {
    try { $p = vmn_parse_net_xml(vmn_net_xml($name)); } catch (VmnError $e) { continue; }
    $info = vmn_net_info($name);
    $meta = $cfg['networks'][$name] ?? [];
    $n = [
      'id' => 'net:' . $name, 'name' => $name, 'uuid' => $p['uuid'],
      'bridge' => $p['bridge'] ?: $info['bridge'], 'mode' => $p['mode'],
      'active' => $info['active'], 'autostart' => $info['autostart'],
      'system' => in_array($name, VMN_SYSTEM_NETS, true),
      'description' => (string)($meta['description'] ?? ''),
      'subnet' => '', 'host_ip' => '', 'services_by' => 'none',
      'dhcp' => ['enabled' => false, 'start' => '', 'end' => '', 'hosts' => []],
      'dns' => ['domain' => '', 'hosts' => []],
      'docker_range' => (string)($meta['docker_range'] ?? ''),
      'docker_network' => '', 'leases' => [], 'lan_dev' => '',
    ];
    if ($p['ip']) {
      $n['subnet'] = $p['ip']['cidr'];
      $n['host_ip'] = $p['ip']['address'];
      $n['services_by'] = 'libvirt';
      if ($p['dhcp']) {
        $n['dhcp'] = ['enabled' => $p['dhcp']['start'] !== '', 'start' => $p['dhcp']['start'],
                      'end' => $p['dhcp']['end'], 'hosts' => $p['dhcp']['hosts']];
      }
      $n['dns']['domain'] = $p['domain'];
      foreach ($p['dns_hosts'] as $h) foreach ($h['names'] as $hn) $n['dns']['hosts'][] = ['ip' => $h['ip'], 'name' => $hn];
    } elseif ($p['mode'] === 'l2') {
      $n['subnet'] = (string)($meta['subnet'] ?? '');
      $sv = $meta['services'] ?? [];
      $n['dhcp'] = array_replace(['enabled' => false, 'start' => '', 'end' => '', 'hosts' => []], (array)($sv['dhcp'] ?? []));
      $n['dns'] = array_replace(['domain' => '', 'hosts' => []], (array)($sv['dns'] ?? []));
      $rt = vmn_services_router($cfg, $name);
      if ($rt !== '') $n['services_by'] = 'router:' . $rt;
    }
    if ($p['mode'] === 'route' && ($meta['lan_dev'] ?? '') !== '') {
      $n['mode'] = 'lan';
      $n['lan_dev'] = (string)$meta['lan_dev'];
    }
    if ($n['subnet'] !== '' && $n['docker_range'] === '') {
      try { $n['docker_range'] = vmn_default_docker_range(vmn_cidr($n['subnet'])); } catch (VmnError $e) {}
    }
    $r[$name] = $n;
  }
  return $r;
}

/** Routeur qui fournit DHCP/DNS à un réseau de niveau 2 (le premier relié). */
function vmn_services_router(array $cfg, string $net): string {
  $ids = array_keys($cfg['routers']);
  natsort($ids);
  foreach ($ids as $id) if (isset($cfg['routers'][$id]['links'][$net])) return (string)$id;
  return '';
}

function vmn_get_network(string $name, ?array $cfg = null): array {
  $nets = vmn_networks($cfg);
  if (!isset($nets[$name])) throw new VmnError("Réseau introuvable : $name");
  return $nets[$name];
}

/** Sous-réseaux déjà utilisés (hôte, libvirt, Docker) pour éviter les chevauchements. */
function vmn_used_subnets(array $cfg, string $exceptNet = ''): array {
  $used = [];
  $nets = vmn_networks($cfg);
  // Les ponts des réseaux libvirt sont comptés plus bas, par réseau (et le réseau modifié est exclu).
  $netBridges = array_filter(array_map(fn($n) => $n['bridge'], $nets));
  foreach (vmn_host_addrs() as $ifc => $list) {
    if ($ifc === 'lo' || in_array($ifc, $netBridges, true)) continue;
    foreach ($list as $a) {
      if (str_starts_with($a['ip'], '169.254.')) continue;
      try { $used[] = ['what' => "interface $ifc", 'c' => vmn_cidr($a['ip'] . '/' . $a['prefix'])]; } catch (VmnError $e) {}
    }
  }
  foreach ($nets as $n) {
    if ($n['name'] === $exceptNet || $n['subnet'] === '') continue;
    $used[] = ['what' => "réseau {$n['name']}", 'c' => vmn_cidr($n['subnet'])];
  }
  if (vmn_docker_ok()) {
    $out = vmn_run(['docker', 'network', 'ls', '-q'], $rc);
    if ($rc === 0 && trim($out) !== '') {
      $o = vmn_run(array_merge(['docker', 'network', 'inspect', '--format', '{{.Name}}|{{range .IPAM.Config}}{{.Subnet}} {{end}}'], vmn_lines($out)));
      foreach (explode("\n", $o) as $l) {
        [$dn, $subs] = array_pad(explode('|', $l, 2), 2, '');
        if ($exceptNet !== '' && $dn === VMN_DOCKER_PREFIX . $exceptNet) continue;
        foreach (preg_split('/\s+/', trim($subs)) as $s) {
          if (strpos($s, '.') === false) continue;
          try { $used[] = ['what' => "réseau Docker $dn", 'c' => vmn_cidr($s)]; } catch (VmnError $e) {}
        }
      }
    }
  }
  return $used;
}

function vmn_next_bridge(): string {
  $exist = vmn_existing_ifaces();
  foreach (vmn_networks() as $n) $exist[] = $n['bridge'];
  for ($i = 1; $i < 200; $i++) if (!in_array("virbr$i", $exist, true)) return "virbr$i";
  throw new VmnError("Aucun nom de pont libre.");
}

/**
 * Valide et normalise les paramètres d'un réseau (création ou modification).
 * Renvoie un tableau prêt pour vmn_build_net_xml() + les métadonnées du plugin.
 */
function vmn_normalize_net_params(array $in, array $cfg, ?array $existing = null): array {
  $name = $existing ? $existing['name'] : vmn_valid_net_name((string)($in['name'] ?? ''));
  $mode = (string)($in['mode'] ?? ($existing['mode'] ?? 'isolated'));
  if (!in_array($mode, ['isolated', 'nat', 'route', 'l2', 'lan'], true)) throw new VmnError("Mode de réseau inconnu : $mode");
  $c = vmn_cidr((string)($in['subnet'] ?? ''));
  if ($c['prefix'] < 16 || $c['prefix'] > 29) throw new VmnError("Choisissez un sous-réseau entre /16 et /29.");
  // Réseau local via Wi-Fi : une partie du réseau local lui-même (le chevauchement avec lui est voulu).
  $up = $mode === 'lan' ? vmn_lan_check($c) : null;
  foreach (vmn_used_subnets($cfg, $name) as $u) {
    if ($up && $u['c']['cidr'] === $up['c']['cidr']) continue;
    if (vmn_overlap($c, $u['c'])) throw new VmnError("Le sous-réseau {$c['cidr']} chevauche {$u['what']} ({$u['c']['cidr']}).");
  }
  $docker = trim((string)($in['docker_range'] ?? ''));
  if ($docker === '') $docker = vmn_default_docker_range($c);
  if ($docker !== '') {
    $dc = vmn_cidr($docker);
    if ($dc['net'] < $c['net'] || $dc['bcast'] > $c['bcast']) throw new VmnError("La plage Docker doit être dans le sous-réseau.");
    $docker = $dc['cidr'];
  }
  $hostIp = '';
  if ($mode !== 'l2') {
    $hostIp = trim((string)($in['host_ip'] ?? '')) ?: vmn_int2ip($c['net'] + 1);
    if (!vmn_host_in_cidr($hostIp, $c)) throw new VmnError("L'adresse de la passerelle doit être dans le sous-réseau.");
  }
  $dEnabled = vmn_bool($in['dhcp_enabled'] ?? true);
  $def = vmn_default_dhcp($c, $docker);
  if ($mode === 'lan') {
    // Petite plage : on distribue tout ce qui reste entre la passerelle et la plage Docker.
    $def = ['start' => vmn_int2ip($c['net'] + 2),
            'end' => vmn_int2ip(($docker !== '' ? vmn_cidr($docker)['net'] : $c['bcast']) - 1)];
  }
  $dStart = trim((string)($in['dhcp_start'] ?? '')) ?: $def['start'];
  $dEnd = trim((string)($in['dhcp_end'] ?? '')) ?: $def['end'];
  if ($dEnabled) {
    if (!vmn_host_in_cidr($dStart, $c) || !vmn_host_in_cidr($dEnd, $c)) throw new VmnError("La plage DHCP doit être dans le sous-réseau.");
    if (vmn_ip2int($dStart) > vmn_ip2int($dEnd)) throw new VmnError("Début de plage DHCP après la fin.");
    if ($hostIp !== '' && vmn_ip2int($hostIp) >= vmn_ip2int($dStart) && vmn_ip2int($hostIp) <= vmn_ip2int($dEnd))
      throw new VmnError("La passerelle ($hostIp) ne doit pas être dans la plage DHCP.");
    if ($docker !== '') {
      $dc = vmn_cidr($docker);
      if (vmn_ip2int($dEnd) >= $dc['net'] && vmn_ip2int($dStart) <= $dc['bcast'])
        throw new VmnError("La plage DHCP chevauche la plage réservée à Docker ($docker).");
    }
  }
  $domain = vmn_valid_domain((string)($in['domain'] ?? ''));
  // Réservations et entrées DNS existantes : on garde celles qui restent dans le sous-réseau.
  $hosts = [];
  $dnsHosts = [];
  if ($existing) {
    foreach ($existing['dhcp']['hosts'] as $h) if ($h['ip'] === '' || vmn_in_cidr($h['ip'], $c)) $hosts[] = $h;
    foreach ($existing['dns']['hosts'] as $h) if (vmn_in_cidr($h['ip'], $c)) $dnsHosts[] = $h;
  }
  return [
    'name' => $name, 'uuid' => $existing['uuid'] ?? '', 'mode' => $mode,
    'bridge' => $existing ? $existing['bridge'] : vmn_next_bridge(),
    'subnet' => $c['cidr'], 'prefix' => $c['prefix'], 'host_ip' => $hostIp,
    'dhcp' => ['enabled' => $dEnabled, 'start' => $dStart, 'end' => $dEnd, 'hosts' => $hosts],
    'domain' => $domain, 'dns_hosts_flat' => $dnsHosts,
    'docker_range' => $docker, 'description' => mb_substr(trim((string)($in['description'] ?? ($existing['description'] ?? ''))), 0, 200),
    'lan_dev' => $up ? $up['dev'] : '',
    'autostart' => vmn_bool($in['autostart'] ?? ($existing['autostart'] ?? true)),
  ];
}

function vmn_group_dns(array $flat): array {
  $g = [];
  foreach ($flat as $h) $g[$h['ip']][] = $h['name'];
  $r = [];
  foreach ($g as $ip => $names) $r[] = ['ip' => $ip, 'names' => array_values(array_unique($names))];
  return $r;
}

/** Enregistre les paramètres normalisés : XML libvirt + métadonnées du plugin. */
function vmn_apply_net(array $p, array &$cfg): void {
  $xml = vmn_build_net_xml([
    'name' => $p['name'], 'uuid' => $p['uuid'], 'bridge' => $p['bridge'], 'mode' => $p['mode'],
    'host_ip' => $p['host_ip'], 'prefix' => $p['prefix'], 'dhcp' => $p['dhcp'],
    'domain' => $p['domain'], 'dns_hosts' => vmn_group_dns($p['dns_hosts_flat']), 'lan_dev' => $p['lan_dev'],
  ]);
  vmn_net_define($xml);
  $meta = $cfg['networks'][$p['name']] ?? [];
  $meta['docker_range'] = $p['docker_range'];
  $meta['description'] = $p['description'];
  if ($p['lan_dev'] !== '') $meta['lan_dev'] = $p['lan_dev'];
  else unset($meta['lan_dev']);
  if ($p['mode'] === 'l2') {
    $meta['subnet'] = $p['subnet'];
    $meta['services'] = [
      'dhcp' => $p['dhcp'],
      'dns' => ['domain' => $p['domain'], 'hosts' => $p['dns_hosts_flat']],
    ];
  } else {
    unset($meta['subnet'], $meta['services']);
  }
  $cfg['networks'][$p['name']] = $meta;
}

/* ------------------------------------------------------------------ */
/* Actions sur les réseaux                                             */
/* ------------------------------------------------------------------ */

function vmn_create_network(array $in): array {
  if (!vmn_libvirt_ok()) throw new VmnError("Le service VM (libvirt) n'est pas démarré.");
  $cfg = vmn_cfg_load();
  $p = vmn_normalize_net_params($in, $cfg, null);
  if (in_array($p['name'], vmn_net_names(), true)) throw new VmnError("Un réseau « {$p['name']} » existe déjà.");
  vmn_apply_net($p, $cfg);
  vmn_must(['virsh', 'net-start', $p['name']], "Démarrage du réseau {$p['name']}");
  if ($p['autostart']) vmn_run(['virsh', 'net-autostart', $p['name']]);
  vmn_cfg_save($cfg);
  if ($p['mode'] === 'lan') vmn_lan_proxy_sync(vmn_get_network($p['name'], $cfg), true);
  vmn_log("réseau créé: {$p['name']} ({$p['mode']}, {$p['subnet']}, {$p['bridge']})");
  return ['name' => $p['name'], 'bridge' => $p['bridge']];
}

function vmn_update_network(array $in): array {
  $cfg = vmn_cfg_load();
  $name = vmn_valid_net_name((string)($in['name'] ?? ''));
  $old = vmn_get_network($name, $cfg);
  if ($old['system']) throw new VmnError("Le réseau « $name » est géré par Unraid : modifiez seulement ses réservations et entrées DNS.");
  if (!in_array($old['mode'], ['isolated', 'nat', 'route', 'l2', 'lan'], true))
    throw new VmnError("Ce réseau a une configuration avancée que le plugin ne sait pas modifier.");
  $p = vmn_normalize_net_params($in, $cfg, $old);
  $structural = ($p['mode'] !== $old['mode'] || $p['subnet'] !== $old['subnet'] || $p['host_ip'] !== $old['host_ip']);
  if ($structural) {
    $links = array_keys($cfg['docker_links']['net:' . $name] ?? []);
    $routers = array_keys(array_filter($cfg['routers'], fn($r) => isset($r['links'][$name])));
    if ($links || $routers) {
      throw new VmnError("Déconnectez d'abord les conteneurs (" . implode(', ', $links ?: ['—']) .
        ") et routeurs (" . implode(', ', $routers ?: ['—']) . ") avant de changer le mode ou le sous-réseau.");
    }
  }
  if ($old['mode'] === 'lan') vmn_lan_proxy_sync($old, false);
  vmn_apply_net($p, $cfg);
  vmn_run(['virsh', 'net-autostart', $name, ...($p['autostart'] ? [] : ['--disable'])]);
  if ($old['active']) {
    // Redémarre le réseau pour appliquer, puis rebranche les VM allumées.
    vmn_run(['virsh', 'net-destroy', $name]);
    vmn_must(['virsh', 'net-start', $name], "Redémarrage du réseau $name");
    vmn_reattach_taps($p['bridge']);
    if ($p['mode'] === 'lan') vmn_lan_proxy_sync(vmn_get_network($name, $cfg), true);
  }
  if (vmn_docker_ok() && vmn_docker_net_exists(VMN_DOCKER_PREFIX . $name)) {
    if ($structural) {
      // Aucun conteneur relié (vérifié plus haut) : l'ancien réseau Docker n'a plus de sens.
      vmn_run(['docker', 'network', 'rm', VMN_DOCKER_PREFIX . $name]);
    } elseif ($p['docker_range'] !== $old['docker_range']) {
      vmn_recreate_docker_network($name, $cfg);
    }
  }
  vmn_cfg_save($cfg);
  vmn_regen_routers_for($name, $cfg);
  return ['name' => $name, 'restarted' => $old['active']];
}

function vmn_delete_network(string $name): array {
  $cfg = vmn_cfg_load();
  vmn_valid_net_name($name);
  $n = vmn_get_network($name, $cfg);
  if ($n['system']) throw new VmnError("Le réseau « $name » est géré par Unraid et ne peut pas être supprimé ici.");
  $vms = [];
  foreach (vmn_vm_names() as $vm) foreach (vmn_domiflist($vm) as $if) if ($if['source'] === $n['bridge'] || $if['source'] === $name) $vms[] = $vm;
  if ($vms) throw new VmnError("Des VM sont encore reliées à ce réseau : " . implode(', ', array_unique($vms)) . ". Déconnectez-les d'abord.");
  // Détache les conteneurs et routeurs
  foreach (array_keys($cfg['docker_links']['net:' . $name] ?? []) as $ct) {
    vmn_run(['docker', 'network', 'disconnect', '-f', VMN_DOCKER_PREFIX . $name, $ct]);
  }
  unset($cfg['docker_links']['net:' . $name]);
  $touched = [];
  foreach ($cfg['routers'] as $id => &$rt) {
    if (isset($rt['links'][$name])) {
      vmn_run(['docker', 'network', 'disconnect', '-f', VMN_DOCKER_PREFIX . $name, VMN_ROUTER_PREFIX . $id]);
      unset($rt['links'][$name]);
      $touched[] = $id;
    }
  }
  unset($rt);
  if (vmn_docker_ok() && vmn_docker_net_exists(VMN_DOCKER_PREFIX . $name)) vmn_run(['docker', 'network', 'rm', VMN_DOCKER_PREFIX . $name]);
  if ($n['mode'] === 'lan') vmn_lan_proxy_sync($n, false);
  if ($n['active']) vmn_run(['virsh', 'net-destroy', $name]);
  vmn_must(['virsh', 'net-undefine', $name], "Suppression du réseau $name");
  unset($cfg['networks'][$name], $cfg['layout']['net:' . $name]);
  vmn_cfg_save($cfg);
  foreach ($touched as $id) vmn_write_router_files($id, $cfg);
  vmn_log("réseau supprimé: $name");
  return ['name' => $name];
}

function vmn_set_network_state(string $name, string $op): array {
  vmn_valid_net_name($name);
  $n = vmn_get_network($name);
  switch ($op) {
    case 'start':
      vmn_must(['virsh', 'net-start', $name], "Démarrage du réseau $name");
      vmn_reattach_taps($n['bridge']);
      if ($n['mode'] === 'lan') vmn_lan_proxy_sync($n, true);
      break;
    case 'stop':
      if ($n['system']) throw new VmnError("Le réseau « $name » est géré par Unraid.");
      vmn_must(['virsh', 'net-destroy', $name], "Arrêt du réseau $name");
      if ($n['mode'] === 'lan') vmn_lan_proxy_sync($n, false);
      break;
    case 'autostart_on':
      vmn_must(['virsh', 'net-autostart', $name], "Démarrage auto");
      break;
    case 'autostart_off':
      vmn_must(['virsh', 'net-autostart', $name, '--disable'], "Démarrage auto");
      break;
    default:
      throw new VmnError("Opération inconnue.");
  }
  return ['name' => $name, 'op' => $op];
}

/* ------------------------------------------------------------------ */
/* DHCP : réservations (IP fixe par adresse MAC)                       */
/* ------------------------------------------------------------------ */

function vmn_ip_conflicts(array $n, string $ip, string $exceptMac = ''): void {
  $c = vmn_cidr($n['subnet']);
  if (!vmn_host_in_cidr($ip, $c)) throw new VmnError("L'adresse $ip n'est pas dans le sous-réseau {$n['subnet']}.");
  if ($ip === $n['host_ip']) throw new VmnError("$ip est l'adresse de la passerelle.");
  if ($n['docker_range'] !== '' && vmn_in_cidr($ip, vmn_cidr($n['docker_range'])))
    throw new VmnError("$ip est dans la plage réservée aux conteneurs Docker ({$n['docker_range']}).");
  foreach ($n['dhcp']['hosts'] as $h) {
    if ($h['ip'] === $ip && $h['mac'] !== $exceptMac) throw new VmnError("$ip est déjà réservée pour {$h['mac']}.");
  }
}

function vmn_add_dhcp_host(string $net, string $mac, string $ip, string $hostname = ''): array {
  $cfg = vmn_cfg_load();
  $n = vmn_get_network(vmn_valid_net_name($net), $cfg);
  if ($n['subnet'] === '') throw new VmnError("Ce réseau n'a pas de sous-réseau défini.");
  $mac = vmn_valid_mac($mac);
  vmn_ip2int($ip);
  $hostname = $hostname !== '' ? vmn_valid_hostname($hostname) : '';
  foreach ($n['dhcp']['hosts'] as $h) if ($h['mac'] === $mac) throw new VmnError("Une réservation existe déjà pour $mac : supprimez-la d'abord.");
  vmn_ip_conflicts($n, $ip, $mac);
  if ($n['services_by'] === 'libvirt') {
    $d = new DOMDocument();
    $e = $d->createElement('host');
    $e->setAttribute('mac', $mac);
    $e->setAttribute('ip', $ip);
    if ($hostname !== '') $e->setAttribute('name', $hostname);
    $xml = $d->saveXML($e);
    vmn_must(['virsh', 'net-update', $net, 'add-last', 'ip-dhcp-host', $xml, '--config', ...($n['active'] ? ['--live'] : [])],
      "Ajout de la réservation");
  } else {
    $cfg['networks'][$net]['services']['dhcp']['hosts'][] = ['mac' => $mac, 'ip' => $ip, 'name' => $hostname];
    vmn_cfg_save($cfg);
    vmn_regen_routers_for($net, $cfg);
  }
  return ['net' => $net, 'mac' => $mac, 'ip' => $ip];
}

function vmn_del_dhcp_host(string $net, string $mac): array {
  $cfg = vmn_cfg_load();
  $n = vmn_get_network(vmn_valid_net_name($net), $cfg);
  $mac = vmn_valid_mac($mac);
  $found = null;
  foreach ($n['dhcp']['hosts'] as $h) if ($h['mac'] === $mac) $found = $h;
  if (!$found) throw new VmnError("Aucune réservation pour $mac.");
  if ($n['services_by'] === 'libvirt') {
    $d = new DOMDocument();
    $e = $d->createElement('host');
    $e->setAttribute('mac', $mac);
    if ($found['ip'] !== '') $e->setAttribute('ip', $found['ip']);
    if ($found['name'] !== '') $e->setAttribute('name', $found['name']);
    vmn_must(['virsh', 'net-update', $net, 'delete', 'ip-dhcp-host', $d->saveXML($e), '--config', ...($n['active'] ? ['--live'] : [])],
      "Suppression de la réservation");
  } else {
    $list = $cfg['networks'][$net]['services']['dhcp']['hosts'] ?? [];
    $cfg['networks'][$net]['services']['dhcp']['hosts'] = array_values(array_filter($list, fn($h) => strtolower($h['mac']) !== $mac));
    vmn_cfg_save($cfg);
    vmn_regen_routers_for($net, $cfg);
  }
  return ['net' => $net, 'mac' => $mac];
}

/** Supprime les réservations liées à une MAC dans tous les réseaux (quand on déconnecte une VM). */
function vmn_forget_mac(string $mac): void {
  foreach (vmn_networks() as $n) {
    foreach ($n['dhcp']['hosts'] as $h) {
      if ($h['mac'] === $mac) { try { vmn_del_dhcp_host($n['name'], $mac); } catch (VmnError $e) {} }
    }
  }
}

/* ------------------------------------------------------------------ */
/* DNS interne                                                         */
/* ------------------------------------------------------------------ */

function vmn_add_dns_host(string $net, string $ip, string $hostname): array {
  $cfg = vmn_cfg_load();
  $n = vmn_get_network(vmn_valid_net_name($net), $cfg);
  if ($n['subnet'] === '') throw new VmnError("Ce réseau n'a pas de sous-réseau défini.");
  $hostname = vmn_valid_hostname($hostname);
  vmn_ip2int($ip);
  if (!vmn_in_cidr($ip, vmn_cidr($n['subnet']))) throw new VmnError("$ip n'est pas dans le sous-réseau {$n['subnet']}.");
  foreach ($n['dns']['hosts'] as $h) if ($h['name'] === $hostname) throw new VmnError("Le nom « $hostname » existe déjà ({$h['ip']}).");
  if ($n['services_by'] === 'libvirt') {
    // libvirt gère les entrées par adresse IP : on remplace l'entrée complète.
    $names = [$hostname];
    foreach ($n['dns']['hosts'] as $h) if ($h['ip'] === $ip) $names[] = $h['name'];
    if (count($names) > 1) vmn_run(['virsh', 'net-update', $net, 'delete', 'dns-host', vmn_dns_xml($ip, array_slice($names, 1)), '--config', ...($n['active'] ? ['--live'] : [])]);
    vmn_must(['virsh', 'net-update', $net, 'add-last', 'dns-host', vmn_dns_xml($ip, array_reverse($names)), '--config', ...($n['active'] ? ['--live'] : [])],
      "Ajout de l'entrée DNS");
  } else {
    $cfg['networks'][$net]['services']['dns']['hosts'][] = ['ip' => $ip, 'name' => $hostname];
    vmn_cfg_save($cfg);
    vmn_regen_routers_for($net, $cfg);
  }
  return ['net' => $net, 'ip' => $ip, 'name' => $hostname];
}

function vmn_del_dns_host(string $net, string $ip, string $hostname): array {
  $cfg = vmn_cfg_load();
  $n = vmn_get_network(vmn_valid_net_name($net), $cfg);
  $hostname = strtolower(trim($hostname));
  if ($n['services_by'] === 'libvirt') {
    $names = [];
    foreach ($n['dns']['hosts'] as $h) if ($h['ip'] === $ip) $names[] = $h['name'];
    if (!in_array($hostname, $names, true)) throw new VmnError("Entrée DNS introuvable.");
    vmn_must(['virsh', 'net-update', $net, 'delete', 'dns-host', vmn_dns_xml($ip, $names), '--config', ...($n['active'] ? ['--live'] : [])],
      "Suppression de l'entrée DNS");
    $rest = array_values(array_diff($names, [$hostname]));
    if ($rest) vmn_run(['virsh', 'net-update', $net, 'add-last', 'dns-host', vmn_dns_xml($ip, $rest), '--config', ...($n['active'] ? ['--live'] : [])]);
  } else {
    $list = $cfg['networks'][$net]['services']['dns']['hosts'] ?? [];
    $cfg['networks'][$net]['services']['dns']['hosts'] = array_values(array_filter($list, fn($h) => !($h['ip'] === $ip && $h['name'] === $hostname)));
    vmn_cfg_save($cfg);
    vmn_regen_routers_for($net, $cfg);
  }
  return ['net' => $net, 'ip' => $ip, 'name' => $hostname];
}

function vmn_dns_xml(string $ip, array $names): string {
  $d = new DOMDocument();
  $h = $d->createElement('host');
  $h->setAttribute('ip', $ip);
  foreach ($names as $n) { $e = $d->createElement('hostname'); $e->appendChild($d->createTextNode($n)); $h->appendChild($e); }
  return $d->saveXML($h);
}

/* ------------------------------------------------------------------ */
/* Baux DHCP (statut)                                                  */
/* ------------------------------------------------------------------ */

function vmn_leases(array $n, array $cfg): array {
  $r = [];
  if ($n['services_by'] === 'libvirt' && $n['bridge'] !== '') {
    $f = VMN_LIBVIRT_STATUS_DIR . '/' . $n['bridge'] . '.status';
    if (is_file($f)) {
      foreach ((array)json_decode((string)file_get_contents($f), true) as $l) {
        $r[] = ['mac' => strtolower($l['mac-address'] ?? ''), 'ip' => $l['ip-address'] ?? '',
                'hostname' => $l['hostname'] ?? '', 'expiry' => (int)($l['expiry-time'] ?? 0)];
      }
    }
  } elseif (str_starts_with($n['services_by'], 'router:') && vmn_docker_ok() && $n['subnet'] !== '') {
    $id = substr($n['services_by'], 7);
    $out = vmn_run(['docker', 'exec', VMN_ROUTER_PREFIX . $id, 'cat', '/tmp/dnsmasq.leases'], $rc);
    if ($rc === 0) {
      $c = vmn_cidr($n['subnet']);
      foreach (vmn_lines($out) as $l) {
        $f = preg_split('/\s+/', $l);
        if (count($f) >= 4 && filter_var($f[2], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && vmn_in_cidr($f[2], $c)) {
          $r[] = ['mac' => strtolower($f[1]), 'ip' => $f[2], 'hostname' => $f[3] === '*' ? '' : $f[3], 'expiry' => (int)$f[0]];
        }
      }
    }
  }
  return $r;
}

/* ------------------------------------------------------------------ */
/* Liens VM <-> réseau                                                 */
/* ------------------------------------------------------------------ */

/** Résout une cible « net:nom » ou « br:pont » en nom de pont. */
function vmn_resolve_target(string $target, array $cfg): array {
  if (str_starts_with($target, 'net:')) {
    $n = vmn_get_network(vmn_valid_net_name(substr($target, 4)), $cfg);
    if (!$n['active']) throw new VmnError("Le réseau « {$n['name']} » est arrêté : démarrez-le d'abord.");
    return ['kind' => 'net', 'bridge' => $n['bridge'], 'net' => $n];
  }
  if (str_starts_with($target, 'br:')) {
    $br = substr($target, 3);
    if (!preg_match('/^[A-Za-z0-9_.-]{1,15}$/', $br) || !is_dir(VMN_SYS_NET . "/$br/bridge")) throw new VmnError("Pont introuvable : $br");
    return ['kind' => 'br', 'bridge' => $br, 'net' => null];
  }
  if (str_starts_with($target, 'wifi:')) {
    $w = vmn_wifi_direct();
    if (!$w || $w['dev'] !== substr($target, 5)) throw new VmnError("Interface Wi-Fi introuvable : " . substr($target, 5));
    return ['kind' => 'wifi', 'bridge' => $w['shim'], 'net' => null, 'wifi' => $w];
  }
  throw new VmnError("Cible de connexion inconnue.");
}

/** Modèle des cartes réseau déjà présentes dans la VM (la nouvelle carte utilisera les mêmes pilotes). */
function vmn_vm_default_model(string $vm): string {
  foreach (vmn_domiflist($vm) as $i) if ($i['model'] !== '' && $i['model'] !== '-') return $i['model'];
  return 'virtio';
}

/** Explication lisible d'un échec de branchement à chaud. */
function vmn_hotplug_reason(string $out): string {
  if (stripos($out, 'No more available PCI slots') !== false || stripos($out, 'no free') !== false)
    return "la VM n'a plus d'emplacement PCI libre pour un branchement à chaud";
  if (stripos($out, 'not supported') !== false || stripos($out, 'unsupported') !== false)
    return "la VM ne permet pas ce changement à chaud";
  $l = trim(preg_replace('/^error:\s*/mi', '', explode("\n", trim($out))[0] ?? ''));
  return $l !== '' ? $l : 'refus de libvirt';
}

/**
 * Ajoute une carte réseau à la VM. Allumée : branchement à chaud si possible ; sinon (machine q35 sans
 * emplacement libre, passthrough…) la carte est ajoutée à la configuration et sera active au prochain démarrage.
 */
function vmn_link_vm(string $vm, string $target, string $reserveIp = '', string $model = 'auto'): array {
  $cfg = vmn_cfg_load();
  if (!vmn_vm_exists($vm)) throw new VmnError("VM introuvable : $vm");
  if ($model === '' || $model === 'auto') $model = vmn_vm_default_model($vm);
  if (!in_array($model, ['virtio', 'virtio-net', 'virtio-transitional', 'e1000', 'e1000e', 'rtl8139', 'vmxnet3'], true)) $model = 'virtio';
  $t = vmn_resolve_target($target, $cfg);
  // Wi-Fi direct : carte « ethernet » sur shim-wlan0, IP fixe obligatoire (voir wifi.php).
  if ($t['kind'] === 'wifi') return vmn_link_vm_wifi($vm, $reserveIp, $model);
  $mac = vmn_random_mac();
  $running = vmn_domstate($vm) === 'running';
  if ($reserveIp !== '') {
    if (!$t['net'] || $t['net']['subnet'] === '') throw new VmnError("Ce réseau ne gère pas de réservations DHCP.");
    vmn_ip2int($reserveIp);
    vmn_ip_conflicts($t['net'], $reserveIp);
  }
  $base = ['virsh', 'attach-interface', '--domain', $vm, '--type', 'bridge', '--source', $t['bridge'],
           '--model', $model, '--mac', $mac, '--config'];
  $live = false;
  $why = '';
  if ($running) {
    $out = vmn_run(array_merge($base, ['--live']), $rc);
    if ($rc === 0) $live = true;
    else $why = vmn_hotplug_reason($out);
  }
  if (!$live) vmn_must($base, "Ajout d'une carte réseau à « $vm »");
  if ($reserveIp !== '') vmn_add_dhcp_host($t['net']['name'], $mac, $reserveIp, vmn_hostname_from($vm));
  vmn_log("VM reliée: $vm -> {$t['bridge']} ($mac, $model" . ($running && !$live ? ", au prochain démarrage : $why" : '') . ")");
  return ['vm' => $vm, 'mac' => $mac, 'bridge' => $t['bridge'], 'model' => $model, 'live' => $live,
          'pending' => $running && !$live, 'reason' => $why];
}

/**
 * Change le réseau d'une carte existante (même adresse MAC, même modèle).
 * Allumée : à chaud si libvirt le permet, sinon au prochain démarrage de la VM.
 */
function vmn_move_vm_iface(string $vm, string $mac, string $target, string $reserveIp = ''): array {
  $cfg = vmn_cfg_load();
  if (!vmn_vm_exists($vm)) throw new VmnError("VM introuvable : $vm");
  $mac = vmn_valid_mac($mac);
  $t = vmn_resolve_target($target, $cfg);
  if ($t['kind'] === 'wifi') throw new VmnError("Pour le Wi-Fi direct, ajoutez une nouvelle carte (elle prend l'adresse MAC du Wi-Fi), puis retirez l'ancienne.");
  $w = vmn_wifi_direct();
  if ($w && $mac === $w['mac']) throw new VmnError("C'est la carte Wi-Fi direct : retirez-la et ajoutez une carte sur l'autre réseau.");
  if ($reserveIp !== '') {
    if (!$t['net'] || $t['net']['subnet'] === '') throw new VmnError("Ce réseau ne gère pas de réservations DHCP.");
    vmn_ip2int($reserveIp);
    vmn_ip_conflicts($t['net'], $reserveIp);
  }
  $xml = vmn_must(['virsh', 'dumpxml', '--inactive', $vm], "Lecture de la configuration de « $vm »");
  $d = new DOMDocument();
  $prev = libxml_use_internal_errors(true);
  $ok = $d->loadXML($xml);
  libxml_use_internal_errors($prev);
  if (!$ok) throw new VmnError("Configuration de « $vm » illisible.");
  $xp = new DOMXPath($d);
  $if = null;
  foreach ($xp->query('/domain/devices/interface') as $n) {
    if (strtolower($xp->evaluate('string(mac/@address)', $n)) === $mac) $if = $n;
  }
  if (!$if) throw new VmnError("Carte $mac introuvable dans la configuration de « $vm ».");
  $old = $if->getAttribute('type') === 'network' ? $xp->evaluate('string(source/@network)', $if) : $xp->evaluate('string(source/@bridge)', $if);
  if ($if->getAttribute('type') === 'bridge' && $old === $t['bridge']) throw new VmnError("Cette carte est déjà sur ce réseau.");
  // Nouvelle source : pont du réseau choisi. On retire ce qui ne vaut que pour l'ancienne (portgroup, virtualport, target).
  foreach (['source', 'virtualport', 'target', 'vlan'] as $tag) foreach (iterator_to_array($xp->query($tag, $if)) as $x) $if->removeChild($x);
  $if->setAttribute('type', 'bridge');
  $src = $d->createElement('source');
  $src->setAttribute('bridge', $t['bridge']);
  $macEl = $xp->query('mac', $if)->item(0);
  $if->insertBefore($src, $macEl ? $macEl->nextSibling : $if->firstChild);
  $file = vmn_tmpfile($d->saveXML($if));
  $running = vmn_domstate($vm) === 'running';
  $live = false;
  $why = '';
  try {
    if ($running) {
      $out = vmn_run(['virsh', 'update-device', $vm, $file, '--config', '--live'], $rc);
      if ($rc === 0) $live = true;
      else $why = vmn_hotplug_reason($out);
    }
    if (!$live) vmn_must(['virsh', 'update-device', $vm, $file, '--config'], "Changement de réseau de la carte $mac");
  } finally {
    @unlink($file);
  }
  // Les réservations de l'ancien réseau ne valent plus.
  vmn_forget_mac($mac);
  if ($reserveIp !== '') vmn_add_dhcp_host($t['net']['name'], $mac, $reserveIp, vmn_hostname_from($vm));
  vmn_log("VM $vm : carte $mac déplacée de $old vers {$t['bridge']}" . ($running && !$live ? " (au prochain démarrage : $why)" : ''));
  return ['vm' => $vm, 'mac' => $mac, 'from' => $old, 'bridge' => $t['bridge'], 'live' => $live,
          'pending' => $running && !$live, 'reason' => $why];
}

function vmn_unlink_vm(string $vm, string $mac): array {
  if (!vmn_vm_exists($vm)) throw new VmnError("VM introuvable : $vm");
  $mac = vmn_valid_mac($mac);
  $if = null;
  // Configuration enregistrée d'abord (une carte « au prochain démarrage » n'est pas encore branchée).
  foreach (array_merge(vmn_domiflist($vm), vmn_domiflist($vm, true)) as $i) if ($i['mac'] === $mac) $if = $i;
  if (!$if) throw new VmnError("Interface $mac introuvable sur la VM.");
  $type = in_array($if['type'], ['network', 'ethernet', 'direct'], true) ? $if['type'] : 'bridge';
  $isWifi = vmn_wifi_is_iface($if, vmn_wifi_direct());
  $running = vmn_domstate($vm) === 'running';
  $base = ['virsh', 'detach-interface', '--domain', $vm, '--type', $type, '--mac', $mac, '--config'];
  $live = false;
  $why = '';
  if ($running) {
    $out = vmn_run(array_merge($base, ['--live']), $rc);
    if ($rc === 0) $live = true;
    else $why = vmn_hotplug_reason($out);
  }
  if (!$live) {
    $out = vmn_run($base, $rc);
    // Carte déjà absente de la configuration (retrait déjà enregistré) : rien d'autre à faire.
    if ($rc !== 0 && in_array($mac, array_column(vmn_domiflist($vm, true), 'mac'), true))
      throw new VmnError("Déconnexion de la VM « $vm » : " . trim(preg_replace('/^error:\s*/mi', '', $out)));
  }
  vmn_forget_mac($mac);
  if ($isWifi) vmn_wifi_forget($vm);
  vmn_log("VM déconnectée: $vm ($mac)" . ($running && !$live ? " au prochain démarrage : $why" : ''));
  return ['vm' => $vm, 'mac' => $mac, 'live' => $live, 'pending' => $running && !$live, 'reason' => $why];
}

/* ------------------------------------------------------------------ */
/* Liens conteneur Docker <-> réseau                                   */
/* ------------------------------------------------------------------ */

/** Passerelle déclarée au réseau Docker macvlan (adresse de l'hôte, sinon une adresse réservée en fin de plage). */
function vmn_docker_gateway(array $n): string {
  if ($n['host_ip'] !== '') return $n['host_ip'];
  $c = vmn_cidr($n['subnet']);
  return vmn_int2ip($c['bcast'] - 1);
}

function vmn_ensure_docker_network(array $n): string {
  if (!vmn_docker_ok()) throw new VmnError("Le service Docker n'est pas démarré.");
  if ($n['subnet'] === '') throw new VmnError("Définissez un sous-réseau pour « {$n['name']} » avant d'y relier des conteneurs.");
  if (!$n['active']) throw new VmnError("Le réseau « {$n['name']} » est arrêté.");
  $dn = VMN_DOCKER_PREFIX . $n['name'];
  $info = vmn_docker_net_info($dn);
  if ($info) {
    $parent = $info['Options']['parent'] ?? '';
    if ($parent !== $n['bridge']) throw new VmnError("Le réseau Docker $dn existe mais n'utilise pas le pont {$n['bridge']}.");
    return $dn;
  }
  $args = ['docker', 'network', 'create', '-d', 'macvlan', '--subnet', $n['subnet'], '--gateway', vmn_docker_gateway($n)];
  if ($n['docker_range'] !== '') array_push($args, '--ip-range', $n['docker_range']);
  array_push($args, '-o', 'parent=' . $n['bridge'], '-o', 'macvlan_mode=bridge', '--label', 'vmnetworks.net=' . $n['name'], $dn);
  vmn_must($args, "Création du réseau Docker $dn");
  return $dn;
}

/** Recrée le réseau Docker d'un réseau (après changement de plage) et rebranche les conteneurs. */
function vmn_recreate_docker_network(string $name, array &$cfg): void {
  $dn = VMN_DOCKER_PREFIX . $name;
  $members = [];
  foreach ($cfg['docker_links']['net:' . $name] ?? [] as $ct => $ip) $members[$ct] = $ip;
  foreach ($cfg['routers'] as $id => $rt) if (isset($rt['links'][$name])) $members[VMN_ROUTER_PREFIX . $id] = $rt['links'][$name];
  foreach (array_keys($members) as $ct) vmn_run(['docker', 'network', 'disconnect', '-f', $dn, $ct]);
  vmn_run(['docker', 'network', 'rm', $dn]);
  $n = vmn_get_network($name, $cfg);
  vmn_ensure_docker_network($n);
  foreach ($members as $ct => $ip) vmn_run(['docker', 'network', 'connect', '--ip', $ip, $dn, $ct]);
}

/** Toutes les adresses déjà prises dans un réseau (pour choisir une IP libre). */
function vmn_taken_ips(array $n, array $cfg): array {
  $t = [$n['host_ip'], vmn_docker_gateway($n)];
  foreach ($n['dhcp']['hosts'] as $h) $t[] = $h['ip'];
  foreach ($cfg['docker_links']['net:' . $n['name']] ?? [] as $ip) $t[] = $ip;
  foreach ($cfg['routers'] as $rt) if (isset($rt['links'][$n['name']])) $t[] = $rt['links'][$n['name']];
  if (!empty($cfg['proxy']['joins'][$n['name']])) $t[] = $cfg['proxy']['joins'][$n['name']];
  if (vmn_docker_ok()) foreach (vmn_docker_used_ips(VMN_DOCKER_PREFIX . $n['name']) as $ip) $t[] = $ip;
  return array_values(array_filter(array_unique($t)));
}

function vmn_pick_ip(array $n, array $cfg, string $range): string {
  $c = vmn_cidr($range);
  $sub = vmn_cidr($n['subnet']);
  $taken = array_flip(vmn_taken_ips($n, $cfg));
  for ($i = max($c['net'], $sub['net'] + 1); $i <= min($c['bcast'], $sub['bcast'] - 1); $i++) {
    $ip = vmn_int2ip($i);
    if (!isset($taken[$ip])) return $ip;
  }
  throw new VmnError("Plus d'adresse libre dans $range.");
}

function vmn_link_container(string $container, string $target, string $ip = ''): array {
  $cfg = vmn_cfg_load();
  $container = vmn_valid_container_name($container);
  if (!vmn_docker_ok()) throw new VmnError("Le service Docker n'est pas démarré.");
  $cts = vmn_containers();
  if (!isset($cts[$container])) throw new VmnError("Conteneur introuvable : $container");
  if ($cts[$container]['router'] !== '') throw new VmnError("Utilisez les réglages du routeur pour le relier.");
  if ($cts[$container]['proxy']) throw new VmnError("Le proxy des frontends rejoint tout seul les réseaux dont il a besoin.");
  if (str_starts_with($target, 'br:')) {
    // Pont de l'hôte (br0, VLAN) : on utilise le réseau Docker personnalisé créé par Unraid.
    $br = substr($target, 3);
    if (!vmn_docker_net_exists($br)) throw new VmnError("Unraid n'a pas de réseau Docker « $br ». Activez-le dans Réglages → Docker (réseaux personnalisés).");
    $args = ['docker', 'network', 'connect'];
    if ($ip !== '') { vmn_ip2int($ip); array_push($args, '--ip', $ip); }
    vmn_must(array_merge($args, [$br, $container]), "Connexion du conteneur");
    $cfg['docker_links'][$target][$container] = $ip;
    vmn_cfg_save($cfg);
    return ['container' => $container, 'target' => $target, 'ip' => $ip];
  }
  $t = vmn_resolve_target($target, $cfg);
  if ($t['kind'] === 'wifi') throw new VmnError("Un conteneur ne peut pas utiliser le Wi-Fi direct : Docker gère déjà le Wi-Fi (réseau ipvlan d'Unraid).");
  $n = $t['net'];
  $dn = vmn_ensure_docker_network($n);
  if ($ip === '') {
    $ip = vmn_pick_ip($n, $cfg, $n['docker_range'] !== '' ? $n['docker_range'] : $n['subnet']);
  } else {
    if (!vmn_host_in_cidr($ip, vmn_cidr($n['subnet']))) throw new VmnError("$ip n'est pas dans {$n['subnet']}.");
    if (in_array($ip, vmn_taken_ips($n, $cfg), true)) throw new VmnError("$ip est déjà utilisée.");
  }
  vmn_must(['docker', 'network', 'connect', '--ip', $ip, $dn, $container], "Connexion du conteneur « $container »");
  $cfg['docker_links'][$target][$container] = $ip;
  vmn_cfg_save($cfg);
  // Entrée DNS automatique : le conteneur devient joignable par son nom.
  if ($n['services_by'] !== 'none') {
    try { vmn_add_dns_host($n['name'], $ip, vmn_hostname_from($container)); } catch (VmnError $e) {}
  }
  vmn_log("conteneur relié: $container -> {$n['name']} ($ip)");
  return ['container' => $container, 'target' => $target, 'ip' => $ip];
}

function vmn_unlink_container(string $container, string $target): array {
  $cfg = vmn_cfg_load();
  $container = vmn_valid_container_name($container);
  $ip = $cfg['docker_links'][$target][$container] ?? null;
  $dn = str_starts_with($target, 'br:') ? substr($target, 3) : VMN_DOCKER_PREFIX . substr($target, 4);
  vmn_run(['docker', 'network', 'disconnect', '-f', $dn, $container]);
  unset($cfg['docker_links'][$target][$container]);
  if (empty($cfg['docker_links'][$target])) unset($cfg['docker_links'][$target]);
  vmn_cfg_save($cfg);
  if ($ip && str_starts_with($target, 'net:')) {
    try { vmn_del_dns_host(substr($target, 4), $ip, vmn_hostname_from($container)); } catch (VmnError $e) {}
  }
  return ['container' => $container, 'target' => $target];
}

/* ------------------------------------------------------------------ */
/* Routeurs virtuels (conteneur dnsmasq + iptables)                    */
/* ------------------------------------------------------------------ */

function vmn_router_dir(string $id): string {
  return VMN_RUN_DIR . '/routers/' . $id;
}

/**
 * Nom d'image versionné par le contenu (Dockerfile + entrypoint) : après une mise à jour du plugin
 * qui modifie le routeur ou le proxy, une nouvelle image est construite et les conteneurs recréés.
 */
function vmn_image(string $kind): string {
  static $tags = [];
  if (!isset($tags[$kind])) {
    $dir = VMN_PLUGIN_DIR . '/' . $kind;
    $sum = md5((string)@file_get_contents("$dir/Dockerfile") . "\0" . (string)@file_get_contents("$dir/entrypoint.sh"));
    $tags[$kind] = "vmnetworks-$kind:" . substr($sum, 0, 10);
  }
  return $tags[$kind];
}

function vmn_ensure_router_image(): void {
  vmn_run(['docker', 'image', 'inspect', vmn_image('router')], $rc);
  if ($rc === 0) return;
  vmn_must(['docker', 'build', '-t', vmn_image('router'), VMN_PLUGIN_DIR . '/router'],
    "Construction de l'image du routeur (Internet nécessaire la première fois)");
}

/** Génère dnsmasq.conf et router.env pour un routeur. */
function vmn_write_router_files(string $id, array $cfg): void {
  $rt = $cfg['routers'][$id] ?? null;
  if (!$rt) return;
  $dir = vmn_router_dir($id);
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $nets = vmn_networks($cfg);
  $conf = ["# Généré par le plugin vmnetworks - ne pas modifier", "bind-dynamic", "except-interface=lo",
           "no-hosts", "dhcp-leasefile=/tmp/dnsmasq.leases", "dhcp-authoritative", "domain-needed", "bogus-priv"];
  $subnets = [];
  $masq = [];
  foreach ($rt['links'] ?? [] as $net => $rip) {
    $n = $nets[$net] ?? null;
    if (!$n || $n['subnet'] === '') continue;
    $subnets[] = $n['subnet'];
    // Les machines de ce réseau n'ont pas ce routeur comme passerelle : sans masquerade,
    // leurs réponses partiraient vers leur propre passerelle et seraient perdues.
    if ($n['services_by'] !== 'router:' . $id) { $masq[] = $n['subnet']; continue; }
    $tag = preg_replace('/[^A-Za-z0-9_]/', '_', $net);
    $mask = vmn_netmask(vmn_cidr($n['subnet'])['prefix']);
    if (!empty($n['dhcp']['enabled'])) $conf[] = "dhcp-range=set:$tag,{$n['dhcp']['start']},{$n['dhcp']['end']},$mask,12h";
    elseif ($n['dhcp']['hosts']) $conf[] = "dhcp-range=set:$tag," . vmn_int2ip(vmn_cidr($n['subnet'])['net']) . ",static,$mask,12h";
    $conf[] = "dhcp-option=tag:$tag,option:router,$rip";
    $conf[] = "dhcp-option=tag:$tag,option:dns-server,$rip";
    $dom = $n['dns']['domain'];
    if ($dom !== '') { $conf[] = "domain=$dom,{$n['subnet']},local"; }
    foreach ($n['dhcp']['hosts'] as $h) {
      $conf[] = "dhcp-host={$h['mac']},{$h['ip']}" . ($h['name'] !== '' ? ",{$h['name']}" : '');
    }
    foreach ($n['dns']['hosts'] as $h) {
      $conf[] = "host-record=" . ($dom !== '' ? "{$h['name']}.$dom,{$h['name']}" : $h['name']) . ",{$h['ip']}";
    }
  }
  file_put_contents("$dir/dnsmasq.conf", implode("\n", $conf) . "\n");
  $env = [
    'NAT=' . (!empty($rt['nat']) ? '1' : '0'),
    'FORWARD=' . (!empty($rt['forward']) ? '1' : '0'),
    'SUBNETS="' . implode(' ', $subnets) . '"',
    'MASQ_SUBNETS="' . implode(' ', $masq) . '"',
    'UPLINK_GW="' . vmn_docker_bridge_gw() . '"',
  ];
  file_put_contents("$dir/router.env", implode("\n", $env) . "\n");
}

/** Passerelle du réseau Docker « bridge » : la sortie Internet des routeurs. */
function vmn_docker_bridge_gw(): string {
  static $gw = null;
  if ($gw === null) {
    $gw = '';
    if (vmn_docker_ok()) {
      $out = trim(vmn_run(['docker', 'network', 'inspect', '--format', '{{range .IPAM.Config}}{{.Gateway}} {{end}}', 'bridge'], $rc));
      foreach (preg_split('/\s+/', $out) as $g) if ($rc === 0 && filter_var($g, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) { $gw = $g; break; }
    }
  }
  return $gw;
}

function vmn_regen_routers_for(string $net, array $cfg): void {
  foreach ($cfg['routers'] as $id => $rt) if (isset($rt['links'][$net])) vmn_write_router_files((string)$id, $cfg);
}

function vmn_router_run(string $id): void {
  $name = VMN_ROUTER_PREFIX . $id;
  $c = vmn_containers()[$name] ?? null;
  if ($c && $c['image'] === vmn_image('router')) {
    if ($c['state'] !== 'running') vmn_run(['docker', 'start', $name]);
    return;
  }
  if ($c) vmn_run(['docker', 'rm', '-f', $name]); // image d'une ancienne version du plugin
  vmn_must(['docker', 'run', '-d', '--name', $name, '--hostname', $name, '--restart', 'unless-stopped',
            '--cap-add', 'NET_ADMIN', '--cap-add', 'NET_RAW', '--sysctl', 'net.ipv4.ip_forward=1',
            '-v', vmn_router_dir($id) . ':/config:ro', '--label', 'vmnetworks.router=' . $id, vmn_image('router')],
    "Démarrage du routeur");
  if ($c) {
    // Recréé : on le rebranche sur ses réseaux.
    $cfg = vmn_cfg_load();
    foreach ($cfg['routers'][$id]['links'] ?? [] as $net => $ip) {
      vmn_run(['docker', 'network', 'connect', '--ip', $ip, VMN_DOCKER_PREFIX . $net, $name]);
    }
  }
}

function vmn_create_router(array $in): array {
  if (!vmn_docker_ok()) throw new VmnError("Le routeur virtuel utilise Docker : activez Docker dans Unraid.");
  $cfg = vmn_cfg_load();
  $label = mb_substr(trim((string)($in['label'] ?? '')), 0, 40) ?: 'Routeur';
  $i = 1;
  while (isset($cfg['routers']["r$i"])) $i++;
  $id = "r$i";
  $cfg['routers'][$id] = ['label' => $label, 'nat' => vmn_bool($in['nat'] ?? true), 'forward' => vmn_bool($in['forward'] ?? true), 'links' => []];
  vmn_ensure_router_image();
  vmn_write_router_files($id, $cfg);
  vmn_router_run($id);
  vmn_cfg_save($cfg);
  vmn_log("routeur créé: $id ($label)");
  return ['id' => $id];
}

function vmn_update_router(array $in): array {
  $cfg = vmn_cfg_load();
  $id = vmn_valid_router_id((string)($in['id'] ?? ''));
  if (!isset($cfg['routers'][$id])) throw new VmnError("Routeur introuvable.");
  $rt = &$cfg['routers'][$id];
  if (isset($in['label'])) $rt['label'] = mb_substr(trim((string)$in['label']), 0, 40) ?: $rt['label'];
  if (isset($in['nat'])) $rt['nat'] = vmn_bool($in['nat']);
  if (isset($in['forward'])) $rt['forward'] = vmn_bool($in['forward']);
  unset($rt);
  vmn_cfg_save($cfg);
  vmn_write_router_files($id, $cfg);
  return ['id' => $id];
}

function vmn_delete_router(string $id): array {
  $cfg = vmn_cfg_load();
  $id = vmn_valid_router_id($id);
  if (!isset($cfg['routers'][$id])) throw new VmnError("Routeur introuvable.");
  vmn_run(['docker', 'rm', '-f', VMN_ROUTER_PREFIX . $id]);
  $nets = array_keys($cfg['routers'][$id]['links'] ?? []);
  unset($cfg['routers'][$id], $cfg['layout']['rt:' . $id]);
  vmn_cfg_save($cfg);
  foreach ($nets as $net) vmn_regen_routers_for($net, $cfg);
  @array_map('unlink', glob(vmn_router_dir($id) . '/*') ?: []);
  @rmdir(vmn_router_dir($id));
  return ['id' => $id];
}

function vmn_default_router_ip(array $n, array $cfg): string {
  $c = vmn_cidr($n['subnet']);
  $taken = array_flip(vmn_taken_ips($n, $cfg));
  $dhcp = !empty($n['dhcp']['enabled']) ? [vmn_ip2int($n['dhcp']['start']), vmn_ip2int($n['dhcp']['end'])] : null;
  $dock = $n['docker_range'] !== '' ? vmn_cidr($n['docker_range']) : null;
  for ($i = $c['net'] + 1; $i < $c['bcast']; $i++) {
    $ip = vmn_int2ip($i);
    if (isset($taken[$ip])) continue;
    if ($dhcp && $i >= $dhcp[0] && $i <= $dhcp[1]) continue;
    if ($dock && $i >= $dock['net'] && $i <= $dock['bcast']) continue;
    return $ip;
  }
  throw new VmnError("Aucune adresse libre pour le routeur dans {$n['subnet']}.");
}

function vmn_link_router(string $id, string $target, string $ip = ''): array {
  $cfg = vmn_cfg_load();
  $id = vmn_valid_router_id($id);
  if (!isset($cfg['routers'][$id])) throw new VmnError("Routeur introuvable.");
  if (!str_starts_with($target, 'net:')) throw new VmnError("Un routeur se relie à un réseau virtuel (pas à br0 ni à un VLAN).");
  $t = vmn_resolve_target($target, $cfg);
  $n = $t['net'];
  if (isset($cfg['routers'][$id]['links'][$n['name']])) throw new VmnError("Ce routeur est déjà relié à {$n['name']}.");
  $dn = vmn_ensure_docker_network($n);
  if ($ip === '') $ip = vmn_default_router_ip($n, $cfg);
  else {
    if (!vmn_host_in_cidr($ip, vmn_cidr($n['subnet']))) throw new VmnError("$ip n'est pas dans {$n['subnet']}.");
    if (in_array($ip, vmn_taken_ips($n, $cfg), true)) throw new VmnError("$ip est déjà utilisée.");
  }
  vmn_router_run($id);
  vmn_must(['docker', 'network', 'connect', '--ip', $ip, $dn, VMN_ROUTER_PREFIX . $id], "Connexion du routeur");
  $cfg['routers'][$id]['links'][$n['name']] = $ip;
  vmn_cfg_save($cfg);
  vmn_regen_routers_for($n['name'], $cfg);
  return ['id' => $id, 'net' => $n['name'], 'ip' => $ip,
          'provides_services' => ($n['mode'] === 'l2' && vmn_services_router($cfg, $n['name']) === $id)];
}

function vmn_unlink_router(string $id, string $target): array {
  $cfg = vmn_cfg_load();
  $id = vmn_valid_router_id($id);
  $net = str_starts_with($target, 'net:') ? substr($target, 4) : '';
  if (!isset($cfg['routers'][$id]['links'][$net])) throw new VmnError("Ce routeur n'est pas relié à ce réseau.");
  vmn_run(['docker', 'network', 'disconnect', '-f', VMN_DOCKER_PREFIX . $net, VMN_ROUTER_PREFIX . $id]);
  unset($cfg['routers'][$id]['links'][$net]);
  vmn_cfg_save($cfg);
  vmn_write_router_files($id, $cfg);
  vmn_regen_routers_for($net, $cfg);
  return ['id' => $id, 'net' => $net];
}

/* ------------------------------------------------------------------ */
/* Disposition graphique                                               */
/* ------------------------------------------------------------------ */

function vmn_save_layout(array $layout): array {
  $cfg = vmn_cfg_load();
  $clean = [];
  foreach ($layout as $k => $pos) {
    if (!is_string($k) || strlen($k) > 160 || !preg_match('/^(net|br|vm|ct|rt|px|uplink)(:|$)/', $k)) continue;
    if (!is_array($pos) || !is_numeric($pos['x'] ?? null) || !is_numeric($pos['y'] ?? null)) continue;
    $clean[$k] = ['x' => round((float)$pos['x'], 1), 'y' => round((float)$pos['y'], 1)];
  }
  $cfg['layout'] = $clean;
  vmn_cfg_save($cfg);
  return ['saved' => count($clean)];
}

/* ------------------------------------------------------------------ */
/* État complet pour l'interface                                        */
/* ------------------------------------------------------------------ */

/**
 * Inventaire complet : réseaux (avec baux), ponts de l'hôte, VM (cartes + IP connues), conteneurs bruts.
 * Utilisé par l'interface et par le proxy (pour trouver l'adresse des cibles).
 */
function vmn_collect(array $cfg): array {
  $libvirt = vmn_libvirt_ok();
  $docker = vmn_docker_ok();
  $nets = $libvirt ? vmn_networks($cfg) : [];
  $leasesByMac = [];
  $reservedByMac = [];
  foreach ($nets as $name => &$n) {
    foreach ($n['dhcp']['hosts'] as $h) if ($h['ip'] !== '') $reservedByMac[$h['mac']] = $h['ip'];
    $n['leases'] = vmn_leases($n, $cfg);
    foreach ($n['leases'] as $l) $leasesByMac[$l['mac']] = $l['ip'];
    if ($docker && vmn_docker_net_exists(VMN_DOCKER_PREFIX . $name)) $n['docker_network'] = VMN_DOCKER_PREFIX . $name;
  }
  unset($n);
  $bridgesOfNets = array_values(array_filter(array_map(fn($n) => $n['bridge'], $nets)));
  $hostBridges = vmn_host_bridges($bridgesOfNets);
  $bridgeToTarget = [];
  foreach ($nets as $n) $bridgeToTarget[$n['bridge']] = 'net:' . $n['name'];
  foreach ($hostBridges as $b) $bridgeToTarget[$b['name']] = 'br:' . $b['name'];

  $vms = [];
  $toTarget = fn(string $src) => $bridgeToTarget[$src] ?? (isset($nets[$src]) ? 'net:' . $src : '');
  $wifi = vmn_wifi_direct();
  // Carte « ethernet » sur shim-wlan0 : Wi-Fi direct (IP fixe connue par la configuration du plugin).
  $targetOf = function (array $if) use ($toTarget, $wifi) {
    return vmn_wifi_is_iface($if, $wifi) ? 'wifi:' . $wifi['dev'] : $toTarget($if['source']);
  };
  foreach (vmn_vm_names() as $vm) {
    $state = vmn_domstate($vm);
    $ifs = vmn_domiflist($vm);
    $ips = [];
    // VM allumée : la configuration enregistrée peut différer (changements appliqués au prochain démarrage).
    $next = [];
    if ($state === 'running') {
      $ips = vmn_domifaddr($vm, 'lease') + vmn_domifaddr($vm, 'arp');
      foreach (vmn_domiflist($vm, true) as $i) $next[$i['mac']] = $i;
    }
    $list = [];
    $seen = [];
    foreach ($ifs as $if) {
      $src = $if['source'];
      $seen[$if['mac']] = true;
      $pending = '';
      $nextTarget = '';
      if ($state === 'running') {
        if (!isset($next[$if['mac']])) $pending = 'remove';
        elseif ($next[$if['mac']]['source'] !== $src) { $pending = 'move'; $nextTarget = $toTarget($next[$if['mac']]['source']) ?: $next[$if['mac']]['source']; }
      }
      $tg = $targetOf($if);
      $list[] = ['mac' => $if['mac'], 'type' => $if['type'], 'source' => $tg !== '' && str_starts_with($tg, 'wifi:') ? $wifi['shim'] : $src, 'model' => $if['model'],
                 'tap' => $if['iface'], 'target' => $tg,
                 'ip' => str_starts_with($tg, 'wifi:') ? ($cfg['wifi_vms'][$vm]['ip'] ?? '') : ($ips[$if['mac']] ?? ($leasesByMac[$if['mac']] ?? ($reservedByMac[$if['mac']] ?? ''))),
                 'reserved' => $reservedByMac[$if['mac']] ?? '', 'pending' => $pending, 'next_target' => $nextTarget];
    }
    foreach ($next as $mac => $if) {
      if (isset($seen[$mac])) continue;
      $tg = $targetOf($if);
      $list[] = ['mac' => $mac, 'type' => $if['type'], 'source' => str_starts_with($tg, 'wifi:') ? $wifi['shim'] : $if['source'], 'model' => $if['model'], 'tap' => '-',
                 'target' => $tg, 'ip' => str_starts_with($tg, 'wifi:') ? ($cfg['wifi_vms'][$vm]['ip'] ?? '') : ($reservedByMac[$mac] ?? ''),
                 'reserved' => $reservedByMac[$mac] ?? '', 'pending' => 'add', 'next_target' => ''];
    }
    $vms[$vm] = ['id' => 'vm:' . $vm, 'name' => $vm, 'state' => $state, 'ifaces' => $list];
  }
  return ['libvirt' => $libvirt, 'docker' => $docker, 'nets' => $nets, 'hostBridges' => $hostBridges,
          'vms' => $vms, 'cts' => $docker ? vmn_containers() : []];
}

/** Adresse IPv4 de la sortie Internet d'Unraid (ex. 192.168.3.242/24). */
function vmn_uplink(): array {
  $route = vmn_default_route();
  $addrs = vmn_host_addrs();
  $a = $route['dev'] !== '' ? ($addrs[$route['dev']][0] ?? null) : null;
  return ['id' => 'uplink', 'dev' => $route['dev'], 'gw' => $route['gw'], 'ip' => $a ? $a['ip'] . '/' . $a['prefix'] : '',
          'wifi' => $route['dev'] !== '' && (is_dir(VMN_SYS_NET . '/' . $route['dev'] . '/wireless') || is_dir(VMN_SYS_NET . '/' . $route['dev'] . '/phy80211'))];
}

function vmn_state(): array {
  $cfg = vmn_cfg_load();
  $col = vmn_collect($cfg);
  $nets = $col['nets'];
  $cts = $col['cts'];
  $containers = [];
  $routers = [];
  foreach ($cts as $name => $c) {
    if ($c['router'] !== '' || $c['proxy']) continue;
    $links = [];
    foreach ($cfg['docker_links'] as $target => $members) {
      if (array_key_exists($name, $members)) {
        $dn = str_starts_with($target, 'br:') ? substr($target, 3) : VMN_DOCKER_PREFIX . substr($target, 4);
        $links[] = ['target' => $target, 'ip' => $c['networks'][$dn]['ip'] ?? $members[$name],
                    'connected' => isset($c['networks'][$dn])];
      }
    }
    $containers[] = ['id' => 'ct:' . $name, 'name' => $name, 'state' => $c['state'], 'image' => $c['image'],
                     'docker_networks' => array_keys($c['networks']), 'network_mode' => $c['network_mode'],
                     'ports' => vmn_ports_with_unpublished($name, $c['ports'], $cfg),
                     'template' => vmn_ct_template($name) !== '', 'links' => $links];
  }
  foreach ($cfg['routers'] as $id => $rt) {
    $c = $cts[VMN_ROUTER_PREFIX . $id] ?? null;
    $links = [];
    foreach ($rt['links'] ?? [] as $net => $ip) {
      $links[] = ['target' => 'net:' . $net, 'ip' => $ip,
                  'connected' => $c ? isset($c['networks'][VMN_DOCKER_PREFIX . $net]) : false,
                  'services' => vmn_services_router($cfg, $net) === (string)$id && (($nets[$net]['mode'] ?? '') === 'l2')];
    }
    $routers[] = ['id' => 'rt:' . $id, 'rid' => (string)$id, 'label' => $rt['label'] ?? $id,
                  'nat' => !empty($rt['nat']), 'forward' => !empty($rt['forward']),
                  'state' => $c['state'] ?? 'absent', 'links' => $links];
  }
  $uplink = vmn_uplink();
  $uplink['lan_suggest'] = $col['libvirt'] ? vmn_lan_suggest($col['nets']) : '';
  $w = vmn_wifi_direct();
  $uplink['wifi_direct'] = $w ? ['dev' => $w['dev'], 'shim' => $w['shim'], 'available' => $w['available'], 'reason' => $w['reason'],
                                 'vms' => (object)$cfg['wifi_vms'], 'suggest' => $w['net'] ? vmn_wifi_suggest_ip($w, $cfg) : ''] : null;
  return [
    'services' => ['libvirt' => $col['libvirt'], 'docker' => $col['docker']],
    'uplink' => $uplink,
    'networks' => array_values($nets),
    'bridges' => array_map(fn($b) => $b + ['id' => 'br:' . $b['name'], 'uplink' => $b['name'] === $uplink['dev']], $col['hostBridges']),
    'vms' => array_values($col['vms']),
    'containers' => $containers,
    'routers' => $routers,
    'proxy' => vmn_proxy_state($cfg, $col, $uplink),
    'layout' => (object)$cfg['layout'],
  ];
}

/* ------------------------------------------------------------------ */
/* Réapplication (au démarrage du serveur ou à la demande)             */
/* ------------------------------------------------------------------ */

function vmn_reapply(): array {
  $report = [];
  $cfg = vmn_cfg_load();
  if (vmn_libvirt_ok()) {
    foreach (vmn_networks($cfg) as $n) {
      if ($n['autostart'] && !$n['active']) {
        vmn_run(['virsh', 'net-start', $n['name']], $rc);
        $report[] = "réseau {$n['name']} : " . ($rc === 0 ? 'démarré' : 'échec du démarrage');
      }
    }
    $report = array_merge($report, vmn_lan_ensure_all($cfg));
  }
  if (!vmn_docker_ok()) return $report;
  $nets = vmn_networks($cfg);
  $auto = vmn_docker_autostart_list();
  $cts = vmn_containers();
  // Routeurs
  foreach ($cfg['routers'] as $id => $rt) {
    vmn_write_router_files((string)$id, $cfg);
    try { vmn_ensure_router_image(); vmn_router_run((string)$id); } catch (VmnError $e) { $report[] = "routeur $id : " . $e->getMessage(); continue; }
    foreach ($rt['links'] ?? [] as $net => $ip) {
      if (!isset($nets[$net])) continue;
      try {
        $dn = vmn_ensure_docker_network($nets[$net]);
        $c = vmn_containers()[VMN_ROUTER_PREFIX . $id] ?? null;
        if (!$c || !isset($c['networks'][$dn])) vmn_run(['docker', 'network', 'connect', '--ip', $ip, $dn, VMN_ROUTER_PREFIX . $id]);
      } catch (VmnError $e) { $report[] = "routeur $id / $net : " . $e->getMessage(); }
    }
  }
  // Conteneurs reliés
  foreach ($cfg['docker_links'] as $target => $members) {
    foreach ($members as $ct => $ip) {
      if (!isset($cts[$ct])) { $report[] = "conteneur $ct absent"; continue; }
      try {
        if (str_starts_with($target, 'net:')) {
          $net = substr($target, 4);
          if (!isset($nets[$net])) continue;
          $dn = vmn_ensure_docker_network($nets[$net]);
        } else {
          $dn = substr($target, 3);
          if (!vmn_docker_net_exists($dn)) continue;
        }
        $fresh = vmn_containers()[$ct] ?? $cts[$ct];
        if (!isset($fresh['networks'][$dn])) {
          vmn_run(array_merge(['docker', 'network', 'connect'], $ip !== '' ? ['--ip', $ip] : [], [$dn, $ct]));
          $report[] = "conteneur $ct rebranché sur $dn";
        }
        if ($fresh['state'] !== 'running' && in_array($ct, $auto, true)) {
          vmn_run(['docker', 'start', $ct]);
          $report[] = "conteneur $ct démarré";
        }
      } catch (VmnError $e) { $report[] = "conteneur $ct : " . $e->getMessage(); }
    }
  }
  // Frontends : le proxy est recréé si besoin et sa configuration suit les nouvelles adresses.
  if ($cfg['proxy']['rules']) {
    try {
      $pc = vmn_cfg_load();
      $res = vmn_proxy_apply($pc);
      vmn_cfg_save($pc);
      foreach ($res['report'] as $l) $report[] = "proxy : $l";
    } catch (VmnError $e) { $report[] = 'proxy : ' . $e->getMessage(); }
  }
  return $report;
}

require_once __DIR__ . '/proxy.php';
require_once __DIR__ . '/ports.php';
require_once __DIR__ . '/lan.php';
require_once __DIR__ . '/wifi.php';

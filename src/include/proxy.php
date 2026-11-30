<?php
/*
 * vmnetworks - frontends : un proxy nginx (conteneur vmnet-proxy) qui rend les applications
 * des VM et des conteneurs joignables depuis le réseau local, par port ou par nom de domaine.
 *
 * Chaque règle : nom, type (http|tcp), port d'écoute sur Unraid, domaine(s) et chemin (http),
 * HTTPS (certificat auto-signé), cible (conteneur, VM ou adresse IP) + port de la cible.
 * Le plugin trouve l'adresse de la cible, fait rejoindre au proxy les réseaux nécessaires,
 * génère nginx.conf, le fait vérifier par nginx (nginx -t) puis le proxy le recharge.
 */

function vmn_proxy_default(): array {
  return ['rules' => [], 'joins' => [], 'custom_http' => '', 'custom_stream' => '', 'extra_ports' => ''];
}

function vmn_proxy_dir(): string { return VMN_RUN_DIR . '/proxy'; }
function vmn_proxy_data_dir(): string { return VMN_CFG_DIR . '/proxy-data'; }

/** Ports TCP en écoute sur Unraid (lus dans /proc/net/tcp et tcp6). */
function vmn_host_listen_ports(): array {
  $ports = [];
  foreach (['tcp', 'tcp6'] as $f) {
    $lines = @file(VMN_PROC_NET . "/$f", FILE_IGNORE_NEW_LINES) ?: [];
    foreach (array_slice($lines, 1) as $l) {
      $p = preg_split('/\s+/', trim($l));
      if (count($p) > 3 && $p[3] === '0A' && preg_match('/:([0-9A-F]{4})$/i', $p[1], $m)) $ports[hexdec($m[1])] = true;
    }
  }
  $ports = array_keys($ports);
  sort($ports);
  return $ports;
}

/** Ports publiés par le conteneur du proxy (à ne pas compter comme « déjà pris »). */
function vmn_proxy_published(?array $c): array {
  $r = [];
  foreach ($c['ports'] ?? [] as $p) if ($p['host_port'] !== '' && $p['proto'] === 'tcp') $r[] = (int)$p['host_port'];
  sort($r);
  return array_values(array_unique($r));
}

function vmn_parse_port($v, string $what): int {
  $s = trim((string)$v);
  if (!preg_match('/^\d{1,5}$/', $s) || (int)$s < 1 || (int)$s > 65535) throw new VmnError("$what invalide : « $s » (1 à 65535).");
  return (int)$s;
}

function vmn_proxy_extra_ports(string $s): array {
  $r = [];
  foreach (preg_split('/[\s,;]+/', trim($s)) as $p) if ($p !== '') $r[] = vmn_parse_port($p, 'Port supplémentaire');
  $r = array_values(array_unique($r));
  sort($r);
  return $r;
}

/** Valide et normalise une règle. $id = règle modifiée (exclue des conflits). */
function vmn_proxy_normalize(array $in, array $cfg, string $id, array $busyPorts): array {
  $name = trim((string)($in['name'] ?? ''));
  if ($name === '' || mb_strlen($name) > 40) throw new VmnError("Donnez un nom au frontend (40 caractères max).");
  $type = (string)($in['type'] ?? 'http');
  if (!in_array($type, ['http', 'tcp'], true)) throw new VmnError("Type inconnu : $type");
  $listen = vmn_parse_port($in['listen'] ?? '', "Port d'écoute");
  $target = (string)($in['target'] ?? '');
  $targetIp = '';
  if ($target === 'ip') {
    $targetIp = trim((string)($in['target_ip'] ?? ''));
    if (!filter_var($targetIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) throw new VmnError("Adresse IP de la cible invalide.");
  } elseif (!preg_match('/^(vm|ct):.{1,200}$/s', $target)) {
    throw new VmnError("Choisissez la cible (conteneur, VM ou adresse IP).");
  }
  $targetPort = vmn_parse_port($in['target_port'] ?? '', 'Port de la cible');
  $domains = [];
  $path = '/';
  $keepPath = false;
  $https = false;
  $targetHttps = false;
  if ($type === 'http') {
    foreach (preg_split('/[\s,;]+/', strtolower(trim((string)($in['domain'] ?? '')))) as $d) {
      if ($d === '') continue;
      if (!preg_match('/^(\*\.)?[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $d) || strlen($d) > 253)
        throw new VmnError("Nom de domaine invalide : $d");
      $domains[] = $d;
    }
    $domains = array_values(array_unique($domains));
    $path = trim((string)($in['path'] ?? '/'));
    if ($path === '') $path = '/';
    if ($path[0] !== '/') $path = '/' . $path;
    if (!preg_match('#^/[A-Za-z0-9._~/-]*$#', $path) || str_contains($path, '//') || str_contains($path, '/../'))
      throw new VmnError("Chemin invalide : utilisez des lettres, chiffres, « - », « _ », « . » et « / ».");
    if ($path !== '/') $path = rtrim($path, '/') . '/';
    $keepPath = $path !== '/' && vmn_bool($in['keep_path'] ?? false);
    $https = vmn_bool($in['https'] ?? false);
    $targetHttps = vmn_bool($in['target_https'] ?? false);
  }
  $rule = ['name' => $name, 'type' => $type, 'listen' => $listen, 'domain' => implode(' ', $domains), 'path' => $path, 'keep_path' => $keepPath,
           'https' => $https, 'target' => $target, 'target_ip' => $targetIp, 'target_port' => $targetPort,
           'target_https' => $targetHttps, 'enabled' => vmn_bool($in['enabled'] ?? true)];

  // Conflits avec les autres règles et avec les ports déjà pris sur Unraid
  if ($rule['enabled']) {
    if (in_array($listen, $busyPorts, true))
      throw new VmnError("Le port $listen est déjà utilisé sur Unraid" . ($listen === 80 || $listen === 443 ? " (interface web d'Unraid)" : '') . " : choisissez-en un autre.");
    if (in_array($listen, vmn_proxy_extra_ports((string)$cfg['proxy']['extra_ports']), true))
      throw new VmnError("Le port $listen est réservé à la configuration nginx supplémentaire.");
    foreach ($cfg['proxy']['rules'] as $oid => $o) {
      if ((string)$oid === $id || empty($o['enabled']) || (int)$o['listen'] !== $listen) continue;
      if ($o['type'] !== $type || $type === 'tcp')
        throw new VmnError("Le port $listen est déjà utilisé par « {$o['name']} »" . ($type === 'tcp' || $o['type'] === 'tcp' ? ' (un port TCP ne sert qu’une seule cible)' : '') . '.');
      if ((bool)$o['https'] !== $https)
        throw new VmnError("Le port $listen sert déjà « {$o['name']} » en " . ($o['https'] ? 'HTTPS' : 'HTTP') . " : un même port ne peut pas mélanger HTTP et HTTPS.");
      $od = $o['domain'] === '' ? ['_'] : explode(' ', $o['domain']);
      $nd = $domains ?: ['_'];
      if (array_intersect($od, $nd) && $o['path'] === $path)
        throw new VmnError("« {$o['name']} » utilise déjà le port $listen avec le même nom et le même chemin.");
    }
  }
  return $rule;
}

/**
 * Trouve l'adresse à joindre pour une règle.
 * Renvoie ['ip', 'port', 'join' => [réseau Docker => ip fixe ou ''], 'via', 'error'].
 */
function vmn_proxy_resolve(array $rule, array $cfg, array $col): array {
  $res = ['ip' => '', 'port' => (int)$rule['target_port'], 'join' => [], 'via' => '', 'error' => ''];
  $nets = $col['nets'];
  $joinNet = function (string $net) use (&$res, $nets, $cfg) {
    $n = $nets[$net] ?? null;
    if (!$n || $n['subnet'] === '') { $res['error'] = "réseau $net introuvable"; return false; }
    if (!$n['active']) { $res['error'] = "réseau $net arrêté"; return false; }
    $res['join'][VMN_DOCKER_PREFIX . $net] = $cfg['proxy']['joins'][$net] ?? '';
    $res['via'] = $net;
    return true;
  };
  $t = $rule['target'];
  if ($t === 'ip') {
    $res['ip'] = $rule['target_ip'];
    foreach ($nets as $n) {
      if ($n['subnet'] !== '' && vmn_in_cidr($res['ip'], vmn_cidr($n['subnet']))) { $joinNet($n['name']); break; }
    }
    return $res;
  }
  if (str_starts_with($t, 'ct:')) {
    $name = substr($t, 3);
    $c = $col['cts'][$name] ?? null;
    if (!$c) { $res['error'] = "conteneur « $name » introuvable"; return $res; }
    if ($c['network_mode'] === 'host') {
      $res['ip'] = vmn_docker_bridge_gw() ?: '172.17.0.1';
      $res['via'] = 'hôte';
      return $res;
    }
    if (str_starts_with($c['network_mode'], 'container:')) {
      $res['error'] = "« $name » utilise le réseau d’un autre conteneur : ciblez celui-là";
      return $res;
    }
    // 1. Réseau Docker « bridge » (le cas le plus courant sur Unraid)
    if (($c['networks']['bridge']['ip'] ?? '') !== '') {
      $res['ip'] = $c['networks']['bridge']['ip'];
      $res['via'] = 'bridge';
      return $res;
    }
    // 2. Réseau d'une VM auquel le conteneur est relié par le plugin
    foreach ($cfg['docker_links'] as $target => $members) {
      if (!str_starts_with($target, 'net:') || !array_key_exists($name, $members)) continue;
      $net = substr($target, 4);
      $ip = $c['networks'][VMN_DOCKER_PREFIX . $net]['ip'] ?? '' ?: (string)$members[$name];
      if ($ip !== '' && $joinNet($net)) { $res['ip'] = $ip; return $res; }
    }
    // 3. Autre réseau Docker (réseau personnalisé, br0 d'Unraid…) : le proxy le rejoint
    foreach ($c['networks'] as $dn => $nv) {
      if (in_array($dn, ['bridge', 'host', 'none'], true) || str_starts_with($dn, VMN_DOCKER_PREFIX) || $nv['ip'] === '') continue;
      $res['ip'] = $nv['ip'];
      $res['join'][$dn] = '';
      $res['via'] = $dn;
      return $res;
    }
    // 4. Conteneur arrêté mais port publié sur Unraid : on passe par l'hôte
    foreach ($c['ports'] as $p) {
      if ($p['port'] === (int)$rule['target_port'] && $p['proto'] === 'tcp' && $p['host_port'] !== '') {
        $res['ip'] = vmn_docker_bridge_gw() ?: '172.17.0.1';
        $res['port'] = (int)$p['host_port'];
        $res['via'] = 'hôte';
        return $res;
      }
    }
    $res['error'] = $c['state'] === 'running' ? "« $name » n’a pas d’adresse joignable" : "« $name » est arrêté";
    return $res;
  }
  if (str_starts_with($t, 'vm:')) {
    $name = substr($t, 3);
    $vm = $col['vms'][$name] ?? null;
    if (!$vm) { $res['error'] = "VM « $name » introuvable"; return $res; }
    // Réseaux virtuels d'abord (le proxy y entre), puis ponts d'Unraid (LAN, VLAN)
    foreach ([true, false] as $wantNet) {
      foreach ($vm['ifaces'] as $i) {
        if ($i['ip'] === '' || str_starts_with($i['target'], 'net:') !== $wantNet) continue;
        $res['ip'] = $i['ip'];
        if ($wantNet) {
          if ($joinNet(substr($i['target'], 4))) return $res;
          $res['ip'] = '';
          continue;
        }
        $br = substr($i['target'], 3);
        if ($br !== '' && vmn_docker_net_exists($br)) $res['join'][$br] = '';
        $res['via'] = $br ?: $i['source'];
        return $res;
      }
    }
    if (!$res['error']) $res['error'] = "adresse de « $name » inconnue : donnez-lui une IP fixe (réservation DHCP)";
    return $res;
  }
  $res['error'] = 'cible inconnue';
  return $res;
}

/** URL d'accès affichée pour une règle. */
function vmn_proxy_url(array $rule, string $hostIp): string {
  $host = $rule['domain'] !== '' ? explode(' ', $rule['domain'])[0] : $hostIp;
  if (str_starts_with($host, '*.')) $host = 'app' . substr($host, 1);
  if ($rule['type'] === 'tcp') return $hostIp . ':' . $rule['listen'];
  $scheme = $rule['https'] ? 'https' : 'http';
  $port = ($scheme === 'http' && $rule['listen'] === 80) || ($scheme === 'https' && $rule['listen'] === 443) ? '' : ':' . $rule['listen'];
  return "$scheme://$host$port" . $rule['path'];
}

/** Génère nginx.conf. Renvoie conf, ports à publier, réseaux à rejoindre et état de chaque règle. */
function vmn_proxy_build(array $cfg, array $col): array {
  $status = [];
  $http = [];   // port => ['https' => bool, 'servers' => [server_name => [path => upstream]]]
  $stream = []; // port => upstream
  $joins = [];
  foreach ($cfg['proxy']['rules'] as $id => $r) {
    if (empty($r['enabled'])) { $status[$id] = ['state' => 'off', 'ip' => '', 'error' => '']; continue; }
    $res = vmn_proxy_resolve($r, $cfg, $col);
    if ($res['error'] !== '' || $res['ip'] === '') {
      $status[$id] = ['state' => 'error', 'ip' => '', 'error' => $res['error'] ?: 'cible injoignable'];
      continue;
    }
    foreach ($res['join'] as $dn => $ip) $joins[$dn] = $ip;
    $status[$id] = ['state' => 'ok', 'ip' => $res['ip'] . ':' . $res['port'], 'via' => $res['via'], 'error' => ''];
    $up = $res['ip'] . ':' . $res['port'];
    if ($r['type'] === 'tcp') { $stream[(int)$r['listen']] = $up; continue; }
    $p = (int)$r['listen'];
    $http[$p] = $http[$p] ?? ['https' => !empty($r['https']), 'servers' => []];
    // Un bloc server par nom : plusieurs règles peuvent partager un nom avec des chemins différents.
    foreach ($r['domain'] !== '' ? explode(' ', $r['domain']) : ['_'] as $sn) {
      $http[$p]['servers'][$sn][$r['path']] = ['up' => $up, 'tls' => !empty($r['target_https']), 'name' => $r['name'], 'keep' => !empty($r['keep_path'])];
    }
  }
  ksort($http);
  ksort($stream);

  $L = ["# Généré par le plugin vmnetworks (onglet Frontends) - ne pas modifier à la main.",
        "include /etc/nginx/modules/*.conf;", "worker_processes auto;", "pid /tmp/nginx.pid;", "error_log /dev/stderr warn;",
        "events { worker_connections 2048; }", "", "http {",
        "  access_log off;", "  server_tokens off;", "  client_max_body_size 0;",
        "  client_body_temp_path /tmp/nginx-body;", "  proxy_temp_path /tmp/nginx-proxy;",
        "  proxy_http_version 1.1;", "  proxy_buffering off;", "  proxy_request_buffering off;",
        "  proxy_read_timeout 1h;", "  proxy_send_timeout 1h;",
        "  map \$http_upgrade \$connection_upgrade { default upgrade; '' close; }",
        "  proxy_set_header Host \$http_host;", "  proxy_set_header X-Real-IP \$remote_addr;",
        "  proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;", "  proxy_set_header X-Forwarded-Proto \$scheme;",
        "  proxy_set_header X-Forwarded-Host \$host;", "  proxy_set_header X-Forwarded-Port \$server_port;",
        "  proxy_set_header Upgrade \$http_upgrade;", "  proxy_set_header Connection \$connection_upgrade;",
        "  ssl_certificate /data/cert.pem;", "  ssl_certificate_key /data/key.pem;", "  ssl_protocols TLSv1.2 TLSv1.3;"];
  foreach ($http as $port => $def) {
    $ssl = $def['https'] ? ' ssl' : '';
    $hasDefault = isset($def['servers']['_']);
    if (!$hasDefault) {
      $L[] = "";
      $L[] = "  server {";
      $L[] = "    listen $port$ssl default_server;";
      $L[] = "    server_name _;";
      $L[] = "    default_type text/plain;";
      $L[] = "    return 404 \"Aucun frontend pour ce nom sur le port $port.\\n\";";
      $L[] = "  }";
    }
    foreach ($def['servers'] as $sn => $paths) {
      $L[] = "";
      $L[] = "  server {";
      $L[] = "    listen $port$ssl" . ($sn === '_' ? ' default_server' : '') . ";";
      $L[] = "    server_name $sn;";
      if (!isset($paths['/'])) {
        $L[] = "    location = / { default_type text/plain; return 404 \"Aucun frontend à la racine.\\n\"; }";
      }
      krsort($paths);
      foreach ($paths as $path => $u) {
        $scheme = $u['tls'] ? 'https' : 'http';
        $L[] = "    # " . str_replace(["\n", "\r"], ' ', $u['name']);
        if ($path === '/') {
          $L[] = "    location / {";
          $L[] = "      proxy_pass $scheme://{$u['up']};";
        } else {
          $L[] = "    location = " . rtrim($path, '/') . " { return 301 \$scheme://\$http_host$path; }";
          $L[] = "    location $path {";
          // Sans « / » final, nginx transmet le chemin complet (préfixe conservé) ; avec, il retire le préfixe.
          $L[] = "      proxy_pass $scheme://{$u['up']}" . ($u['keep'] ? '' : '/') . ";";
          if (!$u['keep']) { $L[] = "      proxy_redirect default;"; $L[] = "      proxy_redirect / $path;"; }
        }
        if ($u['tls']) { $L[] = "      proxy_ssl_verify off;"; $L[] = "      proxy_ssl_server_name on;"; }
        $L[] = "    }";
      }
      $L[] = "  }";
    }
  }
  if (trim((string)$cfg['proxy']['custom_http']) !== '') {
    $L[] = "";
    $L[] = "  # --- Configuration supplémentaire (bloc http) ---";
    foreach (explode("\n", str_replace("\r", '', (string)$cfg['proxy']['custom_http'])) as $l) $L[] = "  $l";
  }
  $L[] = "}";
  if ($stream || trim((string)$cfg['proxy']['custom_stream']) !== '') {
    $L[] = "";
    $L[] = "stream {";
    foreach ($stream as $port => $up) {
      $L[] = "  server { listen $port; proxy_pass $up; }";
    }
    if (trim((string)$cfg['proxy']['custom_stream']) !== '') {
      $L[] = "  # --- Configuration supplémentaire (bloc stream) ---";
      foreach (explode("\n", str_replace("\r", '', (string)$cfg['proxy']['custom_stream'])) as $l) $L[] = "  $l";
    }
    $L[] = "}";
  }
  $ports = array_merge(array_keys($http), array_keys($stream), vmn_proxy_extra_ports((string)$cfg['proxy']['extra_ports']));
  $ports = array_values(array_unique($ports));
  sort($ports);
  return ['conf' => implode("\n", $L) . "\n", 'ports' => $ports, 'joins' => $joins, 'status' => $status];
}

function vmn_ensure_proxy_image(): void {
  vmn_run(['docker', 'image', 'inspect', vmn_image('proxy')], $rc);
  if ($rc === 0) return;
  vmn_must(['docker', 'build', '-t', vmn_image('proxy'), VMN_PLUGIN_DIR . '/proxy'],
    "Construction de l'image du proxy (Internet nécessaire la première fois)");
}

function vmn_proxy_run(array $ports): void {
  $args = ['docker', 'run', '-d', '--name', VMN_PROXY_NAME, '--hostname', VMN_PROXY_NAME, '--restart', 'unless-stopped',
           '--cap-add', 'NET_ADMIN'];
  foreach ($ports as $p) array_push($args, '-p', "$p:$p");
  array_push($args, '-v', vmn_proxy_dir() . ':/config:ro', '-v', vmn_proxy_data_dir() . ':/data',
             '--label', 'vmnetworks.proxy=1', vmn_image('proxy'));
  vmn_must($args, "Démarrage du proxy");
}

/**
 * Met en place le proxy selon $cfg (modifiée : adresses du proxy dans les réseaux des VM).
 * Lève une erreur si nginx refuse la configuration (l'ancienne reste alors en service).
 */
function vmn_proxy_apply(array &$cfg, ?array $col = null): array {
  if (!vmn_docker_ok()) throw new VmnError("Les frontends utilisent Docker : activez Docker dans Unraid.");
  $col = $col ?? vmn_collect($cfg);
  $b = vmn_proxy_build($cfg, $col);
  $dir = vmn_proxy_dir();
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  if (!is_dir(vmn_proxy_data_dir())) @mkdir(vmn_proxy_data_dir(), 0700, true);
  $cur = $col['cts'][VMN_PROXY_NAME] ?? null;
  $report = [];

  if (!$b['ports']) {
    if ($cur) { vmn_run(['docker', 'rm', '-f', VMN_PROXY_NAME]); $report[] = 'proxy arrêté (aucun frontend actif)'; }
    $cfg['proxy']['joins'] = [];
    @file_put_contents("$dir/nginx.conf", $b['conf']);
    return ['report' => $report, 'status' => $b['status']];
  }

  // Adresse fixe du proxy dans chaque réseau de VM qu'il doit rejoindre
  $joins = [];
  $keep = [];
  foreach ($b['joins'] as $dn => $ip) {
    if (str_starts_with($dn, VMN_DOCKER_PREFIX)) {
      $net = substr($dn, strlen(VMN_DOCKER_PREFIX));
      $n = $col['nets'][$net];
      vmn_ensure_docker_network($n);
      $ip = $cfg['proxy']['joins'][$net] ?? '';
      if ($ip === '' || !vmn_in_cidr($ip, vmn_cidr($n['subnet']))) {
        unset($cfg['proxy']['joins'][$net]);
        $ip = vmn_pick_ip($n, $cfg, $n['docker_range'] !== '' ? $n['docker_range'] : $n['subnet']);
      }
      $keep[$net] = $ip;
    }
    $joins[$dn] = $ip;
  }
  $cfg['proxy']['joins'] = $keep;
  file_put_contents("$dir/proxy.env", 'UPLINK_GW="' . vmn_docker_bridge_gw() . "\"\n");

  // Le conteneur : recréé seulement si la liste des ports publiés change
  vmn_ensure_proxy_image();
  if ($cur && (vmn_proxy_published($cur) !== $b['ports'] || $cur['image'] !== vmn_image('proxy'))) {
    vmn_run(['docker', 'rm', '-f', VMN_PROXY_NAME]);
    $cur = null;
    $report[] = 'proxy recréé (ports : ' . implode(', ', $b['ports']) . ')';
  }
  if (!$cur) {
    vmn_proxy_run($b['ports']);
    $cur = vmn_containers()[VMN_PROXY_NAME] ?? ['networks' => [], 'state' => 'running'];
  } elseif ($cur['state'] !== 'running') {
    vmn_run(['docker', 'start', VMN_PROXY_NAME]);
  }
  foreach ($joins as $dn => $ip) {
    if (isset($cur['networks'][$dn])) continue;
    vmn_must(array_merge(['docker', 'network', 'connect'], $ip !== '' ? ['--ip', $ip] : [], [$dn, VMN_PROXY_NAME]),
      "Connexion du proxy au réseau $dn");
  }
  foreach (array_keys($cur['networks']) as $dn) {
    if (str_starts_with($dn, VMN_DOCKER_PREFIX) && !isset($joins[$dn])) vmn_run(['docker', 'network', 'disconnect', '-f', $dn, VMN_PROXY_NAME]);
  }

  // Vérification par nginx avant de remplacer la configuration en service
  $old = @file_get_contents("$dir/nginx.conf");
  if ($old !== $b['conf']) {
    file_put_contents("$dir/nginx.conf.new", $b['conf']);
    $out = vmn_run(['docker', 'exec', VMN_PROXY_NAME, 'nginx', '-t', '-q', '-c', '/config/nginx.conf.new'], $rc);
    if ($rc !== 0) {
      @unlink("$dir/nginx.conf.new");
      $lines = [];
      foreach (explode("\n", $out) as $l) {
        $l = preg_replace(['/^(nginx: )?(\d{4}\/\d\d\/\d\d [\d:]+ )?\[(emerg|alert|crit|error)\]( \d+#\d+:)?\s*/', '/ in \S*nginx\.conf\.new:(\d+)$/', '/ in \S+\.conf:(\d+)$/'], ['', ' (ligne $1)', ' (ligne $1)'], trim($l));
        if ($l !== '' && !preg_match('/test failed|^nginx: configuration/', $l)) $lines[$l] = true;
      }
      $msg = implode(' ; ', array_keys($lines));
      throw new VmnError("nginx refuse la configuration : " . ($msg ?: 'erreur inconnue'));
    }
    rename("$dir/nginx.conf.new", "$dir/nginx.conf");
    $report[] = 'configuration nginx mise à jour';
  }
  return ['report' => $report, 'status' => $b['status']];
}

/** Ports déjà pris sur Unraid, hors ports publiés par le proxy lui-même. */
function vmn_proxy_busy_ports(array $col): array {
  $own = vmn_proxy_published($col['cts'][VMN_PROXY_NAME] ?? null);
  return array_values(array_diff(vmn_host_listen_ports(), $own));
}

function vmn_proxy_save_rule(array $in): array {
  $cfg = vmn_cfg_load();
  $col = vmn_collect($cfg);
  $id = (string)($in['id'] ?? '');
  if ($id !== '' && !isset($cfg['proxy']['rules'][$id])) throw new VmnError("Frontend introuvable.");
  if ($id === '') { $i = 1; while (isset($cfg['proxy']['rules']["f$i"])) $i++; $id = "f$i"; }
  $prev = $cfg['proxy']['rules'][$id] ?? null;
  $busy = vmn_proxy_busy_ports($col);
  // Option : retirer la publication Docker du port de l'application (le frontend peut alors reprendre ce port).
  $unpub = null;
  if (vmn_bool($in['unpublish'] ?? false) && str_starts_with((string)($in['target'] ?? ''), 'ct:')) {
    $ctName = substr((string)$in['target'], 3);
    $tp = (int)($in['target_port'] ?? 0);
    foreach ($col['cts'][$ctName]['ports'] ?? [] as $p) {
      if ($p['port'] === $tp && $p['proto'] === 'tcp' && $p['host_port'] !== '') $unpub = [$ctName, $tp, (int)$p['host_port']];
    }
    if (!$unpub) throw new VmnError("Le port $tp de « $ctName » n’est pas publié par Docker.");
    $busy = array_values(array_diff($busy, [$unpub[2]]));
  }
  $rule = vmn_proxy_normalize($in, $cfg, $id, $busy);
  if ($unpub) {
    vmn_unpublish_port($unpub[0], $unpub[1], 'tcp');
    $cfg = vmn_cfg_load();
    $col = vmn_collect($cfg);
  }
  $cfg['proxy']['rules'][$id] = $rule;
  try {
    $res = vmn_proxy_apply($cfg, $col);
  } catch (VmnError $e) {
    if ($unpub) { try { vmn_republish_port($unpub[0], $unpub[1], 'tcp'); } catch (VmnError $e2) {} }
    throw $e;
  }
  vmn_cfg_save($cfg);
  $st = $res['status'][$id] ?? ['state' => 'off', 'error' => ''];
  vmn_log("frontend " . ($prev ? 'modifié' : 'créé') . ": {$rule['name']} (:{$rule['listen']})");
  return ['id' => $id, 'url' => vmn_proxy_url($rule, explode('/', vmn_uplink()['ip'])[0] ?: 'unraid'),
          'state' => $st['state'], 'error' => $st['error']];
}

function vmn_proxy_delete_rule(string $id, bool $republish = false): array {
  $cfg = vmn_cfg_load();
  $r = $cfg['proxy']['rules'][$id] ?? null;
  if (!$r) throw new VmnError("Frontend introuvable.");
  unset($cfg['proxy']['rules'][$id]);
  vmn_proxy_apply($cfg);
  vmn_cfg_save($cfg);
  $res = ['id' => $id, 'republished' => false];
  // Option : remettre la publication Docker retirée pour ce frontend (le port d'Unraid est libre maintenant).
  if ($republish && str_starts_with($r['target'], 'ct:')) {
    $ct = substr($r['target'], 3);
    if (isset($cfg['unpublished'][$ct][vmn_port_key((int)$r['target_port'], 'tcp')])) {
      $rp = vmn_republish_port($ct, (int)$r['target_port'], 'tcp');
      $res['republished'] = $rp['host_port'];
    }
  }
  return $res;
}

function vmn_proxy_settings(array $in): array {
  $cfg = vmn_cfg_load();
  $col = vmn_collect($cfg);
  $extra = vmn_proxy_extra_ports((string)($in['extra_ports'] ?? ''));
  $busy = vmn_proxy_busy_ports($col);
  foreach ($extra as $p) {
    if (in_array($p, $busy, true)) throw new VmnError("Le port $p est déjà utilisé sur Unraid.");
    foreach ($cfg['proxy']['rules'] as $r) if (!empty($r['enabled']) && (int)$r['listen'] === $p) throw new VmnError("Le port $p est déjà utilisé par « {$r['name']} ».");
  }
  foreach (['custom_http', 'custom_stream'] as $k) {
    $v = str_replace("\r", '', (string)($in[$k] ?? ''));
    if (strlen($v) > 20000) throw new VmnError("Configuration trop longue.");
    $cfg['proxy'][$k] = $v;
  }
  $cfg['proxy']['extra_ports'] = implode(', ', $extra);
  $res = vmn_proxy_apply($cfg, $col);
  vmn_cfg_save($cfg);
  return ['report' => $res['report']];
}

/** Configuration nginx générée (et celle en service) pour l'affichage. */
function vmn_proxy_config_text(): array {
  $cfg = vmn_cfg_load();
  $b = vmn_proxy_build($cfg, vmn_collect($cfg));
  return ['generated' => $b['conf'], 'live' => (string)@file_get_contents(vmn_proxy_dir() . '/nginx.conf')];
}

function vmn_proxy_restart(): array {
  $cfg = vmn_cfg_load();
  vmn_run(['docker', 'rm', '-f', VMN_PROXY_NAME]);
  @unlink(vmn_proxy_dir() . '/nginx.conf');
  $res = vmn_proxy_apply($cfg);
  vmn_cfg_save($cfg);
  return ['report' => $res['report']];
}

/** Rafraîchit le proxy si l'adresse d'une cible a changé (tâche planifiée, toutes les 2 minutes). */
function vmn_proxy_refresh(): array {
  $cfg = vmn_cfg_load();
  if (!$cfg['proxy']['rules'] || !vmn_docker_ok()) return [];
  $col = vmn_collect($cfg);
  $b = vmn_proxy_build($cfg, $col);
  $cur = $col['cts'][VMN_PROXY_NAME] ?? null;
  $live = (string)@file_get_contents(vmn_proxy_dir() . '/nginx.conf');
  if ($b['conf'] === $live && ($cur === null) === !$b['ports'] && ($cur['state'] ?? '') !== 'exited') return [];
  $res = vmn_proxy_apply($cfg, $col);
  vmn_cfg_save($cfg);
  return $res['report'];
}

/** Partie « proxy » de l'état envoyé à l'interface. */
function vmn_proxy_state(array $cfg, array $col, array $uplink): array {
  $hostIp = explode('/', $uplink['ip'])[0] ?: 'unraid';
  $c = $col['cts'][VMN_PROXY_NAME] ?? null;
  $rules = [];
  $status = $col['docker'] ? vmn_proxy_build($cfg, $col)['status'] : [];
  foreach ($cfg['proxy']['rules'] as $id => $r) {
    $st = $status[$id] ?? ['state' => 'error', 'ip' => '', 'error' => 'Docker arrêté'];
    if ($st['state'] === 'ok' && (!$c || $c['state'] !== 'running')) $st = ['state' => 'error', 'ip' => $st['ip'], 'error' => 'proxy arrêté'];
    $rules[] = $r + ['id' => (string)$id, 'url' => vmn_proxy_url($r, $hostIp), 'status' => $st['state'],
                     'resolved' => $st['ip'] ?? '', 'via' => $st['via'] ?? '', 'error' => $st['error'] ?? ''];
  }
  return [
    'available' => $col['docker'],
    'state' => $c['state'] ?? 'absent',
    'published' => vmn_proxy_published($c),
    'host_ip' => $hostIp,
    'busy_ports' => $col['docker'] ? vmn_proxy_busy_ports($col) : vmn_host_listen_ports(),
    'rules' => $rules,
    'joins' => (object)$cfg['proxy']['joins'],
    'custom_http' => (string)$cfg['proxy']['custom_http'],
    'custom_stream' => (string)$cfg['proxy']['custom_stream'],
    'extra_ports' => (string)$cfg['proxy']['extra_ports'],
  ];
}

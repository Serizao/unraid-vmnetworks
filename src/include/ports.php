<?php
/*
 * vmnetworks - publication Docker des ports d'un conteneur (« -p hôte:conteneur »).
 *
 * Retirer la publication d'un port demande de recréer le conteneur. Pour que ce soit durable,
 * on modifie aussi le modèle Unraid du conteneur (dockerMan, templates-user) : l'entrée
 * <Config Type="Port"> est retirée et gardée dans la configuration du plugin, ce qui permet
 * de la remettre à l'identique (« republier »). Une copie du modèle est sauvegardée avant chaque
 * modification. Le conteneur est recréé à partir du modèle, comme le fait Unraid, sans
 * télécharger de nouvelle image.
 */

define('VMN_DOCKERMAN_TEMPLATES', getenv('VMNET_DOCKERMAN_TEMPLATES') ?: '/boot/config/plugins/dockerMan/templates-user');

/** Modèles Unraid des conteneurs : nom du conteneur => fichier. */
function vmn_ct_templates(): array {
  static $map = null;
  if ($map !== null) return $map;
  $map = [];
  foreach (glob(VMN_DOCKERMAN_TEMPLATES . '/*.xml') ?: [] as $f) {
    $prev = libxml_use_internal_errors(true);
    $x = @simplexml_load_file($f);
    libxml_use_internal_errors($prev);
    if (!$x) continue;
    $name = trim((string)$x->Name);
    // Le fichier « my-<nom>.xml » l'emporte, comme dans Unraid.
    if ($name !== '' && (!isset($map[$name]) || basename($f) === "my-$name.xml")) $map[$name] = $f;
  }
  return $map;
}

function vmn_ct_template(string $ct): string {
  return vmn_ct_templates()[$ct] ?? '';
}

function vmn_port_key(int $port, string $proto): string { return $port . '/' . $proto; }

/** Ouvre un modèle en gardant sa mise en forme. */
function vmn_tpl_load(string $file): DOMDocument {
  $d = new DOMDocument();
  $d->preserveWhiteSpace = true;
  $d->formatOutput = false;
  $prev = libxml_use_internal_errors(true);
  $ok = $d->load($file);
  libxml_use_internal_errors($prev);
  if (!$ok || !$d->documentElement) throw new VmnError("Modèle Unraid illisible : " . basename($file));
  return $d;
}

/** Entrées du modèle qui publient ce port (format actuel <Config> et ancien <Networking><Publish>). */
function vmn_tpl_port_nodes(DOMDocument $d, int $port, string $proto): array {
  $xp = new DOMXPath($d);
  $nodes = [];
  foreach ($xp->query('/Container/Config[translate(@Type,"PORT","port")="port"]') as $n) {
    $mode = strtolower($n->getAttribute('Mode') ?: 'tcp');
    if ((int)$n->getAttribute('Target') === $port && $mode === $proto) $nodes[] = $n;
  }
  if ($d->documentElement->getAttribute('version') !== '2') {
    foreach ($xp->query('/Container/Networking/Publish/Port') as $n) {
      $cp = (int)trim((string)$xp->evaluate('string(ContainerPort)', $n));
      $pr = strtolower(trim((string)$xp->evaluate('string(Protocol)', $n)) ?: 'tcp');
      if ($cp === $port && $pr === $proto) $nodes[] = $n;
    }
  }
  return $nodes;
}

function vmn_tpl_backup(string $file): void {
  $dir = VMN_CFG_DIR . '/template-backups';
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  @copy($file, $dir . '/' . basename($file) . '.' . date('Ymd-His'));
  // On garde les 20 dernières copies de chaque modèle.
  $old = glob($dir . '/' . basename($file) . '.*') ?: [];
  sort($old);
  foreach (array_slice($old, 0, max(0, count($old) - 20)) as $f) @unlink($f);
}

/**
 * Recrée un conteneur depuis son modèle Unraid (sans télécharger d'image), puis le rebranche
 * sur les réseaux des VM auxquels le plugin l'avait relié.
 */
function vmn_ct_recreate(string $ct): void {
  $cmd = getenv('VMNET_RECREATE_CMD');
  $argv = $cmd ? array_merge(preg_split('/\s+/', trim($cmd)), [$ct]) : ['php', VMN_PLUGIN_DIR . '/scripts/recreate.php', $ct];
  $out = vmn_run(array_merge(['timeout', '300'], $argv), $rc);
  if ($rc !== 0) {
    $msg = trim(implode(' ', array_slice(explode("\n", trim($out)), -3)));
    throw new VmnError("Recréation du conteneur « $ct » impossible : " . ($msg ?: "code $rc"));
  }
  vmn_ct_relink($ct);
}

/** Échec de recréation : on remet le modèle d'origine, et on recrée le conteneur s'il a disparu. */
function vmn_ct_restore(string $ct, string $file, string $orig): void {
  file_put_contents($file, $orig);
  if (!isset(vmn_containers()[$ct])) {
    try { vmn_ct_recreate($ct); } catch (VmnError $e) { vmn_log("restauration de $ct impossible : " . $e->getMessage()); }
  }
}

/** Rebranche un conteneur recréé sur les réseaux des VM (avec les mêmes adresses). */
function vmn_ct_relink(string $ct): void {
  $cfg = vmn_cfg_load();
  $cur = vmn_containers()[$ct] ?? null;
  if (!$cur) return;
  foreach ($cfg['docker_links'] as $target => $members) {
    if (!array_key_exists($ct, $members)) continue;
    $dn = str_starts_with($target, 'br:') ? substr($target, 3) : VMN_DOCKER_PREFIX . substr($target, 4);
    if (isset($cur['networks'][$dn])) continue;
    $ip = (string)$members[$ct];
    vmn_run(array_merge(['docker', 'network', 'connect'], $ip !== '' ? ['--ip', $ip] : [], [$dn, $ct]));
  }
}

/** Retire la publication Docker d'un port (modèle Unraid + recréation). */
function vmn_unpublish_port(string $ct, int $port, string $proto = 'tcp', bool $recreate = true): array {
  $ct = vmn_valid_container_name($ct);
  $proto = in_array($proto, ['tcp', 'udp', 'sctp'], true) ? $proto : 'tcp';
  $c = vmn_containers()[$ct] ?? null;
  if (!$c) throw new VmnError("Conteneur introuvable : $ct");
  if ($c['router'] !== '' || $c['proxy']) throw new VmnError("Ce conteneur est géré par le plugin.");
  if ($c['network_mode'] === 'host') throw new VmnError("« $ct » utilise le réseau de l’hôte : ses ports ne sont pas publiés par Docker, il n’y a rien à retirer.");
  $p = null;
  foreach ($c['ports'] as $x) if ($x['port'] === $port && $x['proto'] === $proto) $p = $x;
  if (!$p || $p['host_port'] === '') throw new VmnError("Le port $port/$proto de « $ct » n’est pas publié sur Unraid.");
  $file = vmn_ct_template($ct);
  if ($file === '') throw new VmnError("« $ct » n’a pas de modèle Unraid (créé hors de l’onglet Docker) : ses ports ne peuvent pas être modifiés ici.");

  $d = vmn_tpl_load($file);
  $nodes = vmn_tpl_port_nodes($d, $port, $proto);
  if (!$nodes) throw new VmnError("Le port $port/$proto n’apparaît pas dans le modèle de « $ct » (ajouté par un paramètre supplémentaire ?) : retirez-le dans Docker → Modifier.");
  $saved = [];
  foreach ($nodes as $n) {
    $saved[] = ['kind' => $n->nodeName, 'xml' => $d->saveXML($n)];
    // Retire aussi le retour à la ligne qui précède, pour garder un fichier propre.
    $prevNode = $n->previousSibling;
    if ($prevNode && $prevNode->nodeType === XML_TEXT_NODE && trim($prevNode->nodeValue) === '') $prevNode->parentNode->removeChild($prevNode);
    $n->parentNode->removeChild($n);
  }
  vmn_tpl_backup($file);
  $cfg = vmn_cfg_load();
  $cfg['unpublished'][$ct][vmn_port_key($port, $proto)] = ['host_port' => $p['host_port'], 'nodes' => $saved, 'template' => basename($file), 'when' => time()];
  $orig = file_get_contents($file);
  file_put_contents($file, $d->saveXML());
  if ($recreate) {
    try { vmn_ct_recreate($ct); }
    catch (VmnError $e) { vmn_ct_restore($ct, $file, $orig); throw $e; }
  }
  vmn_cfg_save($cfg);
  vmn_log("port $port/$proto de $ct dépublié (était :{$p['host_port']})");
  return ['container' => $ct, 'port' => $port, 'proto' => $proto, 'was' => $p['host_port']];
}

/** Remet la publication Docker d'un port retiré par le plugin. */
function vmn_republish_port(string $ct, int $port, string $proto = 'tcp'): array {
  $ct = vmn_valid_container_name($ct);
  $key = vmn_port_key($port, $proto);
  $cfg = vmn_cfg_load();
  $u = $cfg['unpublished'][$ct][$key] ?? null;
  if (!$u) throw new VmnError("Le port $key de « $ct » n’a pas été retiré par le plugin.");
  $file = vmn_ct_template($ct);
  if ($file === '') throw new VmnError("Le modèle Unraid de « $ct » est introuvable.");
  // Le port d'Unraid doit être libre (un frontend a pu le reprendre).
  $hp = (int)$u['host_port'];
  foreach ($cfg['proxy']['rules'] as $r) {
    if (!empty($r['enabled']) && (int)$r['listen'] === $hp && $proto === 'tcp')
      throw new VmnError("Le port $hp d’Unraid est utilisé par le frontend « {$r['name']} » : supprimez-le ou changez son port d’abord.");
  }
  if ($proto === 'tcp' && in_array($hp, vmn_host_listen_ports(), true)) {
    $own = array_filter(vmn_containers()[$ct]['ports'] ?? [], fn($x) => (int)$x['host_port'] === $hp);
    if (!$own) throw new VmnError("Le port $hp est déjà utilisé sur Unraid.");
  }
  $d = vmn_tpl_load($file);
  if (!vmn_tpl_port_nodes($d, $port, $proto)) {
    $root = $d->documentElement;
    foreach ($u['nodes'] as $n) {
      $frag = $d->createDocumentFragment();
      if (!@$frag->appendXML($n['xml'])) continue;
      if ($n['kind'] === 'Port') {
        $xp = new DOMXPath($d);
        $pub = $xp->query('/Container/Networking/Publish')->item(0);
        if (!$pub) continue;
        $pub->appendChild($frag);
      } else {
        $root->appendChild($d->createTextNode("  "));
        $root->appendChild($frag);
        $root->appendChild($d->createTextNode("\n"));
      }
    }
  }
  vmn_tpl_backup($file);
  $orig = file_get_contents($file);
  file_put_contents($file, $d->saveXML());
  try { vmn_ct_recreate($ct); }
  catch (VmnError $e) { vmn_ct_restore($ct, $file, $orig); throw $e; }
  unset($cfg['unpublished'][$ct][$key]);
  if (empty($cfg['unpublished'][$ct])) unset($cfg['unpublished'][$ct]);
  vmn_cfg_save($cfg);
  vmn_log("port $key de $ct republié (:{$u['host_port']})");
  return ['container' => $ct, 'port' => $port, 'proto' => $proto, 'host_port' => $u['host_port']];
}

/** Ajoute aux ports d'un conteneur ceux que le plugin a dépubliés (pour l'affichage). */
function vmn_ports_with_unpublished(string $ct, array $ports, array $cfg): array {
  $u = $cfg['unpublished'][$ct] ?? [];
  foreach ($ports as &$p) {
    $key = vmn_port_key($p['port'], $p['proto']);
    $p['unpublished'] = isset($u[$key]);
    $p['was'] = $u[$key]['host_port'] ?? '';
    // Port retiré par le plugin mais revenu (mise à jour du modèle par son auteur, modification dans Docker…)
    $p['came_back'] = isset($u[$key]) && $p['host_port'] !== '';
    unset($u[$key]);
  }
  unset($p);
  foreach ($u as $key => $info) {
    [$port, $proto] = explode('/', $key) + [1 => 'tcp'];
    $ports[] = ['port' => (int)$port, 'proto' => $proto, 'host_port' => '', 'unpublished' => true, 'was' => $info['host_port'], 'came_back' => false];
  }
  return $ports;
}

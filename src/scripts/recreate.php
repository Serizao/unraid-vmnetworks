<?php
/*
 * vmnetworks - recrée un conteneur à partir de son modèle Unraid (dockerMan), comme le bouton
 * « Appliquer » de l'onglet Docker, mais sans télécharger de nouvelle image.
 * Usage : php recreate.php <nom du conteneur>
 * Utilise les fonctions d'Unraid (xmlToCommand, connectExtraNetworks) pour rester identique.
 */
$name = (string)($argv[1] ?? '');
if ($name === '') { fwrite(STDERR, "nom du conteneur manquant\n"); exit(2); }

$docroot = '/usr/local/emhttp';
$dm = "$docroot/plugins/dynamix.docker.manager";
foreach (["$docroot/webGui/include/Wrappers.php", "$dm/include/DockerClient.php"] as $f) {
  if (!is_file($f)) { fwrite(STDERR, "fichier d'Unraid introuvable : $f\n"); exit(3); }
}
require_once "$docroot/webGui/include/Wrappers.php";
if (function_exists('parse_plugin_cfg')) extract(parse_plugin_cfg('dynamix', true));
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '';
require_once "$dm/include/DockerClient.php";

$var = parse_ini_file('/var/local/emhttp/var.ini');
$DockerClient = new DockerClient();
$DockerTemplates = new DockerTemplates();
$custom = DockerUtil::custom();
$subnet = DockerUtil::network($custom);
$cpus = method_exists('DockerUtil', 'cpus') ? DockerUtil::cpus() : null;
$driver = DockerUtil::driver();

if (!function_exists('xmlToCommand')) { fwrite(STDERR, "version d'Unraid non prise en charge (xmlToCommand absent)\n"); exit(3); }
$tmpl = $DockerTemplates->getUserTemplate($name);
if (!$tmpl) { fwrite(STDERR, "modèle Unraid introuvable pour $name\n"); exit(4); }
$xml = file_get_contents($tmpl);
[$cmd, $Name, $Repository] = xmlToCommand($tmpl);
if ($Name !== $name) { fwrite(STDERR, "le modèle ne correspond pas au conteneur ($Name)\n"); exit(4); }

$info = $DockerClient->getContainerDetails($Name);
$running = !empty($info['State']['Running']);
if ($running) $DockerClient->stopContainer($Name);
$r = $DockerClient->removeContainer($Name);
if ($r !== true && !empty($info)) { fwrite(STDERR, "suppression impossible : $r\n"); exit(5); }
if ($running) $cmd = str_replace('/docker create ', '/docker run -d ', $cmd);

exec("$cmd 2>&1", $out, $rc);
if ($rc !== 0) {
  fwrite(STDERR, "création impossible : " . implode(' ', array_slice($out, -3)) . "\n");
  exit(6);
}
if (function_exists('connectExtraNetworks') && function_exists('getXmlVal')) {
  connectExtraNetworks($Name, getXmlVal($xml, 'ExtraNetworks'), getXmlVal($xml, 'Network'));
}
echo json_encode(['ok' => true, 'name' => $Name, 'running' => $running]), "\n";

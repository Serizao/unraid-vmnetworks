<?php
/*
 * Scénario « publication Docker des ports » : retirer / remettre un port publié,
 * seul ou à la création / suppression d'un frontend. Modèles Unraid et recréation simulés.
 */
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
function ct(string $n): array { return array_column(vmn_state()['containers'], null, 'name')[$n]; }
function port(string $n, int $p): array { return array_column(ct($n)['ports'], null, 'port')[$p] ?? []; }
function tpl(string $n): string { return file_get_contents(getenv('T') . "/templates/my-$n.xml"); }
function section(string $t): void { echo "\n== $t\n"; }

// Un conteneur créé hors de l'onglet Docker (sans modèle Unraid)
$m = mock();
$m['containers']['portainer'] = ['id' => 'dddddddddddd', 'name' => 'portainer', 'state' => 'running', 'image' => 'portainer/portainer-ce',
  'labels' => [], 'networks' => ['bridge' => ['ip' => '172.17.0.9']], 'ports' => ['9000/tcp' => '9000'], 'exposed' => ['9000/tcp']];
file_put_contents(getenv('VMNET_MOCK_STATE'), json_encode($m));

section("Détection");
ok(ct('jellyfin')['template'] && ct('nginx')['template'] && !ct('homeassistant')['template'] && !ct('portainer')['template'], "modèles Unraid trouvés pour jellyfin et nginx seulement");
ok(port('jellyfin', 8096)['host_port'] === '8096' && !port('jellyfin', 8096)['unpublished'], "jellyfin : 8096 publié");

section("Refus");
throws(fn() => vmn_unpublish_port('homeassistant', 8123), "conteneur en réseau hôte", 'hôte');
throws(fn() => vmn_unpublish_port('jellyfin', 8920), "port seulement exposé", 'pas publié');
throws(fn() => vmn_unpublish_port('portainer', 9000), "conteneur sans modèle Unraid", 'modèle');
throws(fn() => vmn_republish_port('jellyfin', 8096), "republier un port jamais retiré", 'pas été retiré');

section("Retirer puis remettre un port (manuel)");
vmn_create_network(['name' => 'lab', 'mode' => 'nat', 'subnet' => '10.10.0.0/24']);
vmn_link_container('jellyfin', 'net:lab', '10.10.0.230');
$before = tpl('jellyfin');
$oldId = mock()['containers']['jellyfin']['id'];
$r = vmn_unpublish_port('jellyfin', 8096);
ok($r['was'] === '8096', "8096 retiré (était publié sur 8096)");
ok(!str_contains(tpl('jellyfin'), 'Target="8096"') && str_contains(tpl('jellyfin'), 'Target="/config"'), "modèle : entrée du port retirée, le reste intact");
ok(simplexml_load_string(tpl('jellyfin')) !== false, "modèle toujours valide");
ok(count(glob("$T/cfg/template-backups/my-jellyfin.xml.*")) === 1, "copie de sauvegarde du modèle");
$c = mock()['containers']['jellyfin'];
ok($c['id'] !== $oldId && $c['ports'] === [], "conteneur recréé sans port publié");
ok(($c['networks']['vmnet-lab']['ip'] ?? '') === '10.10.0.230', "rebranché sur lab avec la même adresse");
$p = port('jellyfin', 8096);
ok($p['host_port'] === '' && $p['unpublished'] && $p['was'] === '8096', "état : 8096 « retiré » (était 8096)");
ok(!in_array(8096, vmn_host_listen_ports(), true), "8096 libéré sur Unraid");
vmn_republish_port('jellyfin', 8096);
ok(str_contains(tpl('jellyfin'), 'Target="8096"') && port('jellyfin', 8096)['host_port'] === '8096', "remis : modèle et conteneur publient 8096");
ok(!isset(vmn_cfg_load()['unpublished']['jellyfin']), "plus rien en attente");
ok(($c = mock()['containers']['jellyfin']) && isset($c['networks']['vmnet-lab']), "toujours relié à lab");

section("Ancien format de modèle (Networking/Publish)");
vmn_unpublish_port('nginx', 80);
ok(!str_contains(tpl('nginx'), '<HostPort>8088</HostPort>') && str_contains(tpl('nginx'), '<Publish>'), "Port retiré de <Publish>");
ok(mock()['containers']['nginx']['ports'] === [] && mock()['containers']['nginx']['state'] === 'exited', "conteneur recréé, toujours arrêté");
vmn_republish_port('nginx', 80);
ok(str_contains(tpl('nginx'), '<HostPort>8088</HostPort>') && mock()['containers']['nginx']['ports'] === ['80/tcp' => '8088'], "remis dans <Publish> : 80 → 8088");

section("Échec de la recréation");
putenv('VMNET_RECREATE_FAIL=1');
$tplBefore = tpl('jellyfin');
throws(fn() => vmn_unpublish_port('jellyfin', 8096), "échec signalé", 'simulation');
putenv('VMNET_RECREATE_FAIL');
ok(tpl('jellyfin') === $tplBefore, "modèle d'origine remis");
ok(!isset(vmn_cfg_load()['unpublished']['jellyfin']), "rien n'est noté comme retiré");

section("Frontend qui reprend le port publié");
$base = ['name' => 'Jellyfin', 'type' => 'http', 'target' => 'ct:jellyfin', 'target_port' => 8096, 'listen' => 8096];
throws(fn() => vmn_proxy_save_rule($base), "sans l'option : 8096 déjà pris", 'déjà utilisé');
$r = vmn_proxy_save_rule($base + ['unpublish' => true]);
ok($r['state'] === 'ok' && $r['url'] === 'http://192.168.3.242:8096/', "avec l'option : frontend sur 8096 ({$r['url']})");
$ip = mock()['containers']['jellyfin']['networks']['bridge']['ip'];
ok(str_contains(file_get_contents(VMN_RUN_DIR . '/proxy/nginx.conf'), "proxy_pass http://$ip:8096;"), "le proxy vise la nouvelle adresse du conteneur recréé ($ip)");
ok(mock()['containers'][VMN_PROXY_NAME]['ports'] === ['8096/tcp' => '8096'] && mock()['containers']['jellyfin']['ports'] === [], "8096 publié par le proxy, plus par jellyfin");
throws(fn() => vmn_republish_port('jellyfin', 8096), "republier alors que le frontend tient le port", 'frontend');
$rid = $r['id'];

section("Suppression du frontend");
$r = vmn_proxy_delete_rule($rid, true);
ok($r['republished'] === '8096', "port republié à la suppression (option cochée)");
ok(mock()['containers']['jellyfin']['ports'] === ['8096/tcp' => '8096'] && !isset(mock()['containers'][VMN_PROXY_NAME]), "jellyfin republie 8096, plus de proxy");
$r = vmn_proxy_save_rule(['name' => 'Jellyfin', 'type' => 'http', 'target' => 'ct:jellyfin', 'target_port' => 8096, 'listen' => 8100, 'unpublish' => true]);
vmn_proxy_delete_rule($r['id'], false);
ok(port('jellyfin', 8096)['unpublished'] && port('jellyfin', 8096)['host_port'] === '', "option décochée : le port reste retiré");

section("Les frontends suivent un conteneur recréé à la main");
$r = vmn_proxy_save_rule(['name' => 'J', 'type' => 'http', 'target' => 'ct:jellyfin', 'target_port' => 8920, 'listen' => 8101]);
$_SERVER['REQUEST_METHOD'] = 'POST';
putenv('VMNET_NO_CSRF=1');
$api = function (string $action, array $data) {
  $_POST = ['action' => $action, 'data' => json_encode($data)];
  $out = shell_exec('php -r ' . escapeshellarg('$_SERVER["REQUEST_METHOD"]="POST"; $_POST=' . var_export($_POST, true) . '; include "' . __DIR__ . '/../src/include/api.php";'));
  return json_decode((string)$out, true);
};
$res = $api('republish_port', ['container' => 'jellyfin', 'port' => 8096]);
ok($res['ok'] ?? false, "API republish_port");
$ip = mock()['containers']['jellyfin']['networks']['bridge']['ip'];
ok(str_contains(file_get_contents(VMN_RUN_DIR . '/proxy/nginx.conf'), "proxy_pass http://$ip:8920;"), "le proxy suit la nouvelle adresse aussitôt ($ip)");
vmn_proxy_delete_rule($r['id']);
vmn_unpublish_port('jellyfin', 8096);

section("Port revenu après une mise à jour du modèle");
file_put_contents("$T/templates/my-jellyfin.xml", $before);
vmn_ct_recreate('jellyfin');
$p = port('jellyfin', 8096);
ok($p['came_back'] && $p['host_port'] === '8096', "signalé : port retiré par le plugin mais republié par le modèle");
vmn_unpublish_port('jellyfin', 8096);
ok(port('jellyfin', 8096)['host_port'] === '' && !port('jellyfin', 8096)['came_back'], "retiré à nouveau");

echo "\n$passes réussis, $fails échoués\n";
exit($fails ? 1 : 0);

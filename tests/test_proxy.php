<?php
/*
 * Scénario « frontends » (proxy nginx) et ports des conteneurs, avec virsh/docker simulés.
 * Chaque configuration est vérifiée par un vrai « nginx -t » (voir tests/mock.py).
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
function conf(): string { return (string)@file_get_contents(VMN_RUN_DIR . '/proxy/nginx.conf'); }
function rules(): array { return array_column(vmn_state()['proxy']['rules'], null, 'name'); }
function section(string $t): void { echo "\n== $t\n"; }

section("Ports des conteneurs");
$s = vmn_state();
$cts = array_column($s['containers'], null, 'name');
$jp = array_column($cts['jellyfin']['ports'], 'host_port', 'port');
ok($jp === [8096 => '8096', 8920 => '', 1900 => ''], "jellyfin : 8096 publié, 8920 et 1900 exposés seulement");
ok(array_column($cts['jellyfin']['ports'], 'proto', 'port')[1900] === 'udp', "1900 en UDP");
ok(array_column($cts['jellyfin']['ports'], 'port') === [8096, 8920, 1900], "ordre : publiés, puis TCP, puis UDP");
ok($cts['homeassistant']['network_mode'] === 'host' && $cts['homeassistant']['ports'][0]['host_port'] === '8123', "conteneur en mode host : port 8123 directement sur Unraid");
ok($cts['nginx']['ports'][0]['host_port'] === '8088', "nginx : 80 → 8088");
$p = $s['proxy'];
ok($p['available'] && $p['state'] === 'absent' && $p['host_ip'] === '192.168.3.242', "proxy absent tant qu'il n'y a pas de frontend");
ok(in_array(80, $p['busy_ports'], true) && in_array(8096, $p['busy_ports'], true) && !in_array(8088, $p['busy_ports'], true), "ports pris : 80 (Unraid), 8096 (jellyfin) ; 8088 libre (nginx arrêté)");

section("Validation");
$base = ['name' => 'Jellyfin', 'type' => 'http', 'target' => 'ct:jellyfin', 'target_port' => 8096];
throws(fn() => vmn_proxy_save_rule($base + ['listen' => 8096]), "port déjà publié par jellyfin refusé", 'déjà utilisé');
throws(fn() => vmn_proxy_save_rule($base + ['listen' => 80]), "port 80 refusé", "interface web");
throws(fn() => vmn_proxy_save_rule($base + ['listen' => 70000]), "port hors limites refusé", 'invalide');
throws(fn() => vmn_proxy_save_rule(['name' => '', 'listen' => 8100] + $base), "nom vide refusé", 'nom');
throws(fn() => vmn_proxy_save_rule($base + ['listen' => 8100, 'domain' => 'bad_domain!']), "domaine invalide refusé", 'domaine');
throws(fn() => vmn_proxy_save_rule($base + ['listen' => 8100, 'path' => '/a b']), "chemin invalide refusé", 'chemin');
throws(fn() => vmn_proxy_save_rule(['name' => 'X', 'type' => 'http', 'listen' => 8100, 'target' => 'ip', 'target_ip' => '300.1.1.1', 'target_port' => 80]), "IP de cible invalide refusée", 'IP');
ok(!isset(mock()['containers'][VMN_PROXY_NAME]), "aucun proxy créé après des erreurs");

section("Frontend HTTP par port");
$r = vmn_proxy_save_rule($base + ['listen' => 8097]);
ok($r['state'] === 'ok' && $r['url'] === 'http://192.168.3.242:8097/', "Jellyfin → {$r['url']}");
$px = mock()['containers'][VMN_PROXY_NAME] ?? null;
ok($px && $px['ports'] === ['8097/tcp' => '8097'], "proxy lancé, port 8097 publié");
ok(in_array(vmn_image('proxy'), mock()['images'], true), "image du proxy construite");
ok(str_contains(conf(), "listen 8097 default_server;") && str_contains(conf(), "proxy_pass http://172.17.0.2:8096;"), "nginx.conf : 8097 → 172.17.0.2:8096 (réseau bridge)");
$pxId = $px['id'];
$rid = $r['id'];

section("Plusieurs noms et chemins sur le même port");
$r = vmn_proxy_save_rule(['name' => 'Home Assistant', 'type' => 'http', 'listen' => 8097, 'domain' => 'ha.lan', 'target' => 'ct:homeassistant', 'target_port' => 8123]);
ok($r['url'] === 'http://ha.lan:8097/', "HA par nom → {$r['url']}");
ok(mock()['containers'][VMN_PROXY_NAME]['id'] === $pxId, "même port : proxy conservé (rechargement seulement)");
ok(str_contains(conf(), "server_name ha.lan;") && str_contains(conf(), "proxy_pass http://172.17.0.1:8123;"), "HA en mode host joint via la passerelle Docker");
$r = vmn_proxy_save_rule(['name' => 'Jellyfin (chemin)', 'type' => 'http', 'listen' => 8097, 'path' => 'films', 'target' => 'ct:jellyfin', 'target_port' => 8096]);
ok($r['url'] === 'http://192.168.3.242:8097/films/', "chemin normalisé → {$r['url']}");
ok(str_contains(conf(), "location /films/ {") && str_contains(conf(), "proxy_pass http://172.17.0.2:8096/;") && str_contains(conf(), "location = /films { return 301"), "location /films/ (préfixe retiré) + redirection /films");
$r = vmn_proxy_save_rule(['name' => 'Jellyfin (préfixe gardé)', 'type' => 'http', 'listen' => 8097, 'path' => '/jellyfin/', 'keep_path' => true, 'target' => 'ct:jellyfin', 'target_port' => 8096]);
ok(preg_match('#location /jellyfin/ \{\n\s+proxy_pass http://172\.17\.0\.2:8096;#', conf()) === 1, "préfixe conservé : proxy_pass sans « / » final");
throws(fn() => vmn_proxy_save_rule($base + ['listen' => 8097]), "même port, même nom, même chemin refusé", 'même chemin');
throws(fn() => vmn_proxy_save_rule($base + ['listen' => 8097, 'domain' => 'x.lan', 'https' => true]), "mélange HTTP/HTTPS sur un port refusé", 'HTTPS');
throws(fn() => vmn_proxy_save_rule(['name' => 'TCP', 'type' => 'tcp', 'listen' => 8097, 'target' => 'ct:jellyfin', 'target_port' => 8096]), "TCP sur un port HTTP refusé", 'déjà utilisé');

section("HTTPS (certificat auto-signé) et cible HTTPS");
$r = vmn_proxy_save_rule(['name' => 'Jellyfin TLS', 'type' => 'http', 'listen' => 8443, 'https' => true, 'domain' => 'jelly.lan *.media.lan', 'target' => 'ct:jellyfin', 'target_port' => 8920, 'target_https' => true]);
ok($r['url'] === 'https://jelly.lan:8443/', "HTTPS → {$r['url']}");
ok(str_contains(conf(), "listen 8443 ssl default_server;") && str_contains(conf(), "server_name jelly.lan;") && str_contains(conf(), "server_name *.media.lan;"), "port 8443 en TLS, un bloc par nom (dont joker)");
ok(str_contains(conf(), "proxy_pass https://172.17.0.2:8920;") && str_contains(conf(), "proxy_ssl_verify off;"), "cible en HTTPS sans vérification du certificat");
ok(mock()['containers'][VMN_PROXY_NAME]['ports'] === ['8097/tcp' => '8097', '8443/tcp' => '8443'], "nouveau port : proxy recréé avec 8097 et 8443");
ok(is_file("$T/cfg/proxy-data/cert.pem"), "certificat conservé sur la clé USB (config du plugin)");

section("Frontend TCP vers une VM, adresse trouvée plus tard");
vmn_create_network(['name' => 'lab', 'mode' => 'nat', 'subnet' => '10.10.0.0/24']);
$r = vmn_proxy_save_rule(['name' => 'SSH Windows', 'type' => 'tcp', 'listen' => 2222, 'target' => 'vm:Windows 11', 'target_port' => 22]);
ok($r['state'] === 'error' && str_contains($r['error'], 'IP fixe'), "VM sans adresse connue : enregistré, signalé (« {$r['error']} »)");
ok(!str_contains(conf(), 'listen 2222'), "pas de bloc pour une cible injoignable");
vmn_link_vm('Windows 11', 'net:lab', '10.10.0.60');
$rep = vmn_proxy_refresh();
echo "    rafraîchissement : " . implode(' | ', $rep) . "\n";
ok(str_contains(conf(), "server { listen 2222; proxy_pass 10.10.0.60:22; }"), "après réservation : stream 2222 → 10.10.0.60:22");
$px = mock()['containers'][VMN_PROXY_NAME];
$joinIp = vmn_cfg_load()['proxy']['joins']['lab'] ?? '';
ok(isset($px['networks']['vmnet-lab']) && $px['networks']['vmnet-lab']['ip'] === $joinIp && $joinIp === '10.10.0.224', "proxy entré dans le réseau lab ($joinIp)");
ok(isset($px['ports']['2222/tcp']), "port 2222 publié");
$st = rules();
ok($st['SSH Windows']['status'] === 'ok' && $st['SSH Windows']['resolved'] === '10.10.0.60:22' && $st['SSH Windows']['via'] === 'lab', "état : ok via lab");
$r = vmn_link_container('jellyfin', 'net:lab');
ok($r['ip'] === '10.10.0.225', "l'adresse du proxy n'est pas redonnée à un conteneur ({$r['ip']})");

section("Règle désactivée, adresse manuelle");
$r = vmn_proxy_save_rule(['name' => 'Box', 'type' => 'http', 'listen' => 8098, 'target' => 'ip', 'target_ip' => '192.168.3.1', 'target_port' => 80, 'enabled' => false]);
ok($r['state'] === 'off' && !str_contains(conf(), '192.168.3.1'), "désactivée : absente de nginx.conf");
$r = vmn_proxy_save_rule(['id' => $r['id'], 'name' => 'Box', 'type' => 'http', 'listen' => 8098, 'target' => 'ip', 'target_ip' => '192.168.3.1', 'target_port' => 80]);
ok($r['state'] === 'ok' && str_contains(conf(), 'proxy_pass http://192.168.3.1:80;'), "réactivée : adresse du LAN (pas de réseau à rejoindre)");

section("Configuration nginx supplémentaire");
throws(fn() => vmn_proxy_settings(['custom_http' => "server { listen 9000; ceci_nexiste_pas; }", 'extra_ports' => '9000']), "nginx refuse une config invalide", 'nginx refuse');
ok(!str_contains(conf(), 'ceci_nexiste_pas'), "l'ancienne configuration reste en service");
throws(fn() => vmn_proxy_settings(['extra_ports' => '8097']), "port supplémentaire déjà pris par une règle refusé", 'déjà utilisé');
vmn_proxy_settings(['custom_http' => "server {\n  listen 9000;\n  location / { return 200 \"ok\"; }\n}", 'extra_ports' => '9000']);
ok(str_contains(conf(), "  # --- Configuration supplémentaire (bloc http) ---") && str_contains(conf(), "    listen 9000;"), "bloc personnalisé ajouté dans http {}");
ok(isset(mock()['containers'][VMN_PROXY_NAME]['ports']['9000/tcp']), "port 9000 publié");
$txt = vmn_proxy_config_text();
ok($txt['generated'] === $txt['live'], "config générée = config en service");

section("Réapplication et suppression");
$m = mock();
unset($m['containers'][VMN_PROXY_NAME]);
foreach ($m['dnets'] as &$dn) unset($dn['members'][VMN_PROXY_NAME]);
unset($dn);
file_put_contents(getenv('VMNET_MOCK_STATE'), json_encode($m));
$rep = vmn_reapply();
echo "    rapport : " . implode(' | ', $rep) . "\n";
ok(isset(mock()['containers'][VMN_PROXY_NAME]['networks']['vmnet-lab']), "proxy recréé au redémarrage et rebranché sur lab");
$s = vmn_state();
ok(!in_array(VMN_PROXY_NAME, array_column($s['containers'], 'name'), true), "le proxy n'apparaît pas dans la liste des conteneurs");
foreach (vmn_state()['proxy']['rules'] as $r) vmn_proxy_delete_rule($r['id']);
vmn_proxy_settings(['custom_http' => '', 'extra_ports' => '']);
ok(!isset(mock()['containers'][VMN_PROXY_NAME]), "plus aucun frontend : proxy supprimé");
ok(vmn_cfg_load()['proxy']['joins'] === [], "adresses du proxy libérées");

echo "\n$passes réussis, $fails échoués\n";
exit($fails ? 1 : 0);

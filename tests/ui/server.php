<?php
// Serveur de test : php -S 127.0.0.1:8765 tests/ui/server.php (après source tests/setup_env.sh)
$src = realpath(__DIR__ . '/../../src');
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($uri, '/plugins/vmnetworks/assets/')) {
  $f = $src . '/assets/' . basename($uri);
  if (!is_file($f)) { http_response_code(404); return true; }
  header('Content-Type: ' . (str_ends_with($f, '.css') ? 'text/css' : 'application/javascript'));
  readfile($f);
  return true;
}
if ($uri === '/plugins/vmnetworks/include/api.php') { include $src . '/include/api.php'; return true; }
$dark = isset($_GET['dark']);
$GLOBALS['var'] = ['csrf_token' => 'test-token'];
?><!DOCTYPE html>
<html lang="fr"><head><meta charset="utf-8"><title>Réseaux VM (test)</title>
<style>
 body { margin:0; font-family: clear-sans, Arial, sans-serif; font-size: 13px; background: <?= $dark ? '#1c1b1b' : '#f2f2f2' ?>; color: <?= $dark ? '#f2f2f2' : '#1c1b1b' ?>; }
 #header { height: 56px; background: #1c1b1b; color: #ff8c2f; display:flex; align-items:center; padding: 0 20px; font-size: 20px; }
 .tabs { display:flex; gap: 4px; padding: 10px 20px 0; }
 .tabs button { padding: 8px 14px; border: 0; background: <?= $dark ? '#333' : '#ddd' ?>; color: inherit; cursor: pointer; }
 .tabs button.on { background: <?= $dark ? '#555' : '#fff' ?>; font-weight: bold; }
 .tab { display:none; padding: 16px 20px; } .tab.on { display:block; }
</style></head><body>
<div id="header">UNRAID · NUC-unraid</div>
<div class="tabs"><button id="t1" class="on" onclick="show(1)">Topologie</button><button id="t2" onclick="show(2)">Réseaux et routeurs</button><button id="t3" onclick="show(3)">Frontends</button></div>
<div class="tab on" id="tab1"><?php $vmnet_page = 'topology'; include $src . '/include/page.php'; ?></div>
<div class="tab" id="tab2"><?php $vmnet_page = 'manage'; include $src . '/include/page.php'; ?></div>
<div class="tab" id="tab3"><?php $vmnet_page = 'frontends'; include $src . '/include/page.php'; ?></div>
<script>function show(n){[1,2,3].forEach(i=>{document.getElementById('tab'+i).classList.toggle('on',i===n);document.getElementById('t'+i).classList.toggle('on',i===n);});}</script>
</body></html>

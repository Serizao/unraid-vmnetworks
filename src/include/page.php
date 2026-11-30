<?php
/*
 * vmnetworks - gabarit commun aux onglets.
 * Unraid affiche tous les onglets dans la même page : les ressources ne sont chargées qu'une fois.
 */
$vmnet_page = $vmnet_page ?? 'topology';
$vmnet_base = '/plugins/vmnetworks/assets';
$vmnet_dir = '/usr/local/emhttp/plugins/vmnetworks/assets';
if (empty($GLOBALS['vmnet_assets_loaded'])) {
  $GLOBALS['vmnet_assets_loaded'] = true;
  $vmnet_csrf = $GLOBALS['var']['csrf_token'] ?? '';
  if ($vmnet_csrf === '') {
    $vmnet_ini = @parse_ini_file('/var/local/emhttp/var.ini') ?: [];
    $vmnet_csrf = $vmnet_ini['csrf_token'] ?? '';
  }
  $vmnet_v = function ($f) use ($vmnet_dir) { return @filemtime("$vmnet_dir/$f") ?: '1'; };
  echo '<link rel="stylesheet" href="' . $vmnet_base . '/vmnet.css?v=' . $vmnet_v('vmnet.css') . '">' . "\n";
  echo '<script>window.VMNET_BOOT = ' . json_encode(['csrf' => $vmnet_csrf, 'api' => '/plugins/vmnetworks/include/api.php']) . ';</script>' . "\n";
  foreach (['vmnet.js', 'topology.js', 'manage.js', 'frontends.js'] as $vmnet_js) {
    echo '<script src="' . $vmnet_base . '/' . $vmnet_js . '?v=' . $vmnet_v($vmnet_js) . '"></script>' . "\n";
  }
}
echo '<div class="vmnet" id="vmnet-' . htmlspecialchars($vmnet_page) . '"></div>' . "\n";

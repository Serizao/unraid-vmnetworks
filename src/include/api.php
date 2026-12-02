<?php
/*
 * vmnetworks - point d'entrée JSON appelé par l'interface.
 * Toutes les requêtes sont en POST avec le jeton CSRF d'Unraid.
 */
require_once __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function vmn_reply(array $payload): void {
  echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'POST') !== 'POST') vmn_reply(['ok' => false, 'error' => 'POST attendu.']);

// Jeton CSRF : sur Unraid, local_prepend.php (auto_prepend_file de PHP) le vérifie avant nous,
// arrête la requête s'il est faux, puis le retire de $_POST. S'il n'a pas tourné, on vérifie nous-mêmes.
if (!getenv('VMNET_NO_CSRF') && !function_exists('csrf_terminate')) {
  $var = @parse_ini_file('/var/local/emhttp/var.ini') ?: [];
  $token = (string)($var['csrf_token'] ?? '');
  $sent = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
  if ($token === '' || !hash_equals($token, $sent)) {
    vmn_reply(['ok' => false, 'error' => 'Jeton de sécurité invalide : rechargez la page.']);
  }
}

$action = (string)($_POST['action'] ?? '');
$data = json_decode((string)($_POST['data'] ?? '{}'), true);
if (!is_array($data)) $data = [];
$s = fn(string $k, string $def = '') => trim((string)($data[$k] ?? $def));

$readOnly = ['state', 'proxy_config'];

/** Un conteneur recréé change d'adresse : les frontends suivent tout de suite. */
function vmn_api_follow(): void {
  try { vmn_proxy_refresh(); } catch (VmnError $e) { vmn_log('frontends : ' . $e->getMessage()); }
}
$lock = in_array($action, $readOnly, true) ? null : vmn_lock();

try {
  switch ($action) {
    case 'state':            $res = vmn_state(); break;
    case 'create_network':   $res = vmn_create_network($data); break;
    case 'update_network':   $res = vmn_update_network($data); break;
    case 'delete_network':   $res = vmn_delete_network($s('name')); break;
    case 'network_op':       $res = vmn_set_network_state($s('name'), $s('op')); break;
    case 'add_dhcp_host':    $res = vmn_add_dhcp_host($s('net'), $s('mac'), $s('ip'), $s('hostname')); break;
    case 'del_dhcp_host':    $res = vmn_del_dhcp_host($s('net'), $s('mac')); break;
    case 'add_dns_host':     $res = vmn_add_dns_host($s('net'), $s('ip'), $s('hostname')); break;
    case 'del_dns_host':     $res = vmn_del_dns_host($s('net'), $s('ip'), $s('hostname')); break;
    case 'link_vm':          $res = vmn_link_vm((string)($data['vm'] ?? ''), $s('target'), $s('reserve_ip'), $s('model', 'auto')); break;
    case 'move_vm_iface':    $res = vmn_move_vm_iface((string)($data['vm'] ?? ''), $s('mac'), $s('target'), $s('reserve_ip')); break;
    case 'unlink_vm':        $res = vmn_unlink_vm((string)($data['vm'] ?? ''), $s('mac')); break;
    case 'wifi_set_ip':      $res = vmn_wifi_set_ip((string)($data['vm'] ?? ''), $s('ip')); break;
    case 'link_container':   $res = vmn_link_container($s('container'), $s('target'), $s('ip')); break;
    case 'unlink_container': $res = vmn_unlink_container($s('container'), $s('target')); break;
    case 'create_router':    $res = vmn_create_router($data); break;
    case 'update_router':    $res = vmn_update_router($data); break;
    case 'delete_router':    $res = vmn_delete_router($s('id')); break;
    case 'link_router':      $res = vmn_link_router($s('id'), $s('target'), $s('ip')); break;
    case 'unlink_router':    $res = vmn_unlink_router($s('id'), $s('target')); break;
    case 'save_layout':      $res = vmn_save_layout((array)($data['layout'] ?? [])); break;
    case 'save_frontend':    $res = vmn_proxy_save_rule($data); break;
    case 'delete_frontend':  $res = vmn_proxy_delete_rule($s('id'), vmn_bool($data['republish'] ?? false)); vmn_api_follow(); break;
    case 'unpublish_port':   $res = vmn_unpublish_port($s('container'), (int)$s('port'), $s('proto', 'tcp')); vmn_api_follow(); break;
    case 'republish_port':   $res = vmn_republish_port($s('container'), (int)$s('port'), $s('proto', 'tcp')); vmn_api_follow(); break;
    case 'proxy_settings':   $res = vmn_proxy_settings($data); break;
    case 'proxy_config':     $res = vmn_proxy_config_text(); break;
    case 'proxy_restart':    $res = vmn_proxy_restart(); break;
    case 'reapply':          $res = ['report' => vmn_reapply()]; break;
    default:                 throw new VmnError("Action inconnue : $action");
  }
  vmn_reply(['ok' => true, 'result' => $res]);
} catch (VmnError $e) {
  vmn_reply(['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
  vmn_log('erreur interne: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
  vmn_reply(['ok' => false, 'error' => 'Erreur interne : ' . $e->getMessage()]);
}

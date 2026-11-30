<?php
/*
 * vmnetworks - tâche planifiée (toutes les 2 minutes) : si l'adresse d'une cible de frontend
 * a changé (conteneur redémarré, nouveau bail DHCP d'une VM…), la configuration du proxy suit.
 */
require_once dirname(__DIR__) . '/include/lib.php';

if (!is_dir(VMN_RUN_DIR)) @mkdir(VMN_RUN_DIR, 0755, true);
$fh = fopen(VMN_RUN_DIR . '/lock', 'c');
if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) exit(0); // une action est en cours : on repassera
try {
  foreach (vmn_proxy_refresh() as $line) vmn_log("proxy : $line");
} catch (Throwable $e) {
  vmn_log('rafraîchissement du proxy : ' . $e->getMessage());
}

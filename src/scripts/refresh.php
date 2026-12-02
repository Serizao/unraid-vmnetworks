<?php
/*
 * vmnetworks - tâche planifiée (toutes les 2 minutes) : remet les réponses ARP des réseaux locaux via Wi-Fi
 * et, si l'adresse d'une cible de frontend a changé (conteneur redémarré, nouveau bail DHCP…), la configuration du proxy suit.
 */
require_once dirname(__DIR__) . '/include/lib.php';

if (!is_dir(VMN_RUN_DIR)) @mkdir(VMN_RUN_DIR, 0755, true);
$fh = fopen(VMN_RUN_DIR . '/lock', 'c');
if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) exit(0); // une action est en cours : on repassera
try {
  // Réseaux locaux via Wi-Fi : une reconnexion du Wi-Fi efface les réponses ARP par proxy.
  foreach (vmn_lan_ensure_all() as $line) vmn_log($line);
  foreach (vmn_proxy_refresh() as $line) vmn_log("proxy : $line");
} catch (Throwable $e) {
  vmn_log('rafraîchissement du proxy : ' . $e->getMessage());
}

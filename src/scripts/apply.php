<?php
/*
 * vmnetworks - réapplique la configuration au démarrage du serveur :
 * démarre les réseaux, recrée les réseaux Docker, relance les routeurs
 * et rebranche les conteneurs reliés aux réseaux des VM.
 */
require_once dirname(__DIR__) . '/include/lib.php';

$wait = (int)($argv[1] ?? 0);
if ($wait > 0) sleep($wait);

$lock = vmn_lock();
try {
  $report = vmn_reapply();
  foreach ($report as $line) vmn_log($line);
  if (PHP_SAPI === 'cli') echo implode("\n", $report), $report ? "\n" : '';
} catch (Throwable $e) {
  vmn_log('réapplication: ' . $e->getMessage());
  if (PHP_SAPI === 'cli') fwrite(STDERR, $e->getMessage() . "\n");
  exit(1);
}

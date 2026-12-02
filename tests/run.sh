#!/bin/bash
# Lance les tests de la bibliothèque avec virsh/docker/ip simulés.
cd "$(dirname "$0")/.." || exit 1
rc=0
for t in tests/test_lib.php tests/test_proxy.php tests/test_ports.php tests/test_vmnic.php tests/test_lan.php tests/test_wifi.php; do
  echo "##### $t"
  source tests/setup_env.sh
  php "$t" || rc=1
done
exit $rc

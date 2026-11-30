#!/bin/bash
# Lance les tests de la bibliothèque avec virsh/docker/ip simulés.
cd "$(dirname "$0")/.." || exit 1
source tests/setup_env.sh
php tests/test_lib.php

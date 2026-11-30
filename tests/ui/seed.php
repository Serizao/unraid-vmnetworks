<?php
// Crée un scénario réaliste pour le test d'interface.
require __DIR__ . '/../../src/include/lib.php';
vmn_create_network(['name' => 'lab', 'mode' => 'nat', 'subnet' => '10.10.0.0/24', 'domain' => 'lab.lan', 'description' => 'Labo VM + conteneurs']);
vmn_create_network(['name' => 'iso', 'mode' => 'isolated', 'subnet' => '10.20.0.0/24']);
vmn_create_network(['name' => 'dmz', 'mode' => 'l2', 'subnet' => '10.30.0.0/24', 'domain' => 'dmz.lan']);
vmn_link_vm('Windows 11', 'net:lab', '10.10.0.60');
vmn_link_vm('Bazzite', 'net:iso');
vmn_link_container('jellyfin', 'net:lab');
vmn_create_router(['label' => 'Routeur DMZ']);
vmn_link_router('r1', 'net:dmz');
vmn_link_router('r1', 'net:lab');
vmn_link_container('nginx', 'net:dmz');
vmn_add_dhcp_host('dmz', '52:54:00:dd:00:01', '10.30.0.10', 'web');
echo "seed ok\n";

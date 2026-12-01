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
vmn_proxy_save_rule(['name' => 'Jellyfin', 'type' => 'http', 'listen' => 8097, 'target' => 'ct:jellyfin', 'target_port' => 8096]);
vmn_proxy_save_rule(['name' => 'Home Assistant', 'type' => 'http', 'listen' => 8097, 'domain' => 'ha.lan', 'target' => 'ct:homeassistant', 'target_port' => 8123]);
vmn_proxy_save_rule(['name' => 'Bureau Windows', 'type' => 'tcp', 'listen' => 3389, 'target' => 'vm:Windows 11', 'target_port' => 3389]);
// Bazzite (GPU en passthrough, machine q35) : pas d'emplacement libre pour un branchement à chaud.
$m = json_decode(file_get_contents(getenv('VMNET_MOCK_STATE')), true);
$m['vms']['Bazzite']['no_hotplug'] = true;
file_put_contents(getenv('VMNET_MOCK_STATE'), json_encode($m));
echo "seed ok\n";

#!/bin/bash
# Prépare un faux environnement Unraid (virsh/docker/ip simulés) dans $T.
# Usage : source tests/setup_env.sh
set -e
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
export T=${T:-/tmp/vmnet-test}
rm -rf "$T"
mkdir -p "$T/bin" "$T/cfg" "$T/run" "$T/libvirt" "$T/sys" "$T/proc"
for c in virsh docker ip; do ln -s "$HERE/mock.py" "$T/bin/$c"; done
# Interfaces de l'hôte : Wi-Fi en sortie, br0 sans câble (APIPA), docker0, virbr0, et un VLAN br0.20
for i in lo wlan0 br0 br0.20 docker0 virbr0; do mkdir -p "$T/sys/$i"; echo 1 > "$T/sys/$i/carrier"; done
echo 0 > "$T/sys/br0/carrier"; echo 0 > "$T/sys/br0.20/carrier"   # pas de câble : le VLAN suit br0
# Wi-Fi direct d'Unraid 7.1+ : shim-wlan0 (ipvtap sur wlan0, même adresse MAC)
mkdir -p "$T/sys/shim-wlan0" && echo 1 > "$T/sys/shim-wlan0/carrier"
echo "a4:c3:f0:12:34:56" > "$T/sys/wlan0/address"
mkdir -p "$T/sys/wlan0/wireless" "$T/sys/br0/bridge" "$T/sys/br0.20/bridge" "$T/sys/docker0/bridge" "$T/sys/virbr0/bridge"
cat > "$T/libvirt/virbr0.status" <<'EOF'
[
  { "ip-address": "192.168.122.57", "mac-address": "52:54:00:aa:bb:01", "hostname": "bazzite", "expiry-time": 1900000000 }
]
EOF
echo "jellyfin" > "$T/autostart"
mkdir -p "$T/procsys/net/ipv4" && echo 0 > "$T/procsys/net/ipv4/ip_forward"
export VMNET_MOCK_STATE="$T/state.json" VMNET_PROC_NET="$T/proc" VMNET_PROC_SYS="$T/procsys"
python3 - "$VMNET_MOCK_STATE" <<'EOF'
import json, sys
default_xml = """<network><name>default</name><uuid>11111111-2222-3333-4444-555555555555</uuid><forward mode="nat"/><bridge name="virbr0" stp="on" delay="0"/><ip address="192.168.122.1" netmask="255.255.255.0"><dhcp><range start="192.168.122.2" end="192.168.122.254"/></dhcp></ip></network>"""
st = {
  "nets": {"default": {"xml": default_xml, "active": True, "autostart": True, "uuid": "11111111-2222-3333-4444-555555555555"}},
  "vms": {
    "Bazzite": {"state": "running", "ifaces": [
      {"type": "network", "source": "default", "model": "virtio", "mac": "52:54:00:aa:bb:01", "ip": "192.168.122.57"}]},
    "Windows 11": {"state": "shut off", "ifaces": [
      {"type": "bridge", "source": "br0", "model": "virtio-net", "mac": "52:54:00:aa:bb:02", "ip": ""}]},
  },
  "containers": {
    "jellyfin": {"id": "aaaaaaaaaaaa", "name": "jellyfin", "state": "running", "image": "jellyfin/jellyfin", "labels": {}, "networks": {"bridge": {"ip": "172.17.0.2"}},
                 "ports": {"8096/tcp": "8096", "8920/tcp": ""}, "exposed": ["8096/tcp", "8920/tcp", "1900/udp"]},
    "nginx": {"id": "bbbbbbbbbbbb", "name": "nginx", "state": "exited", "image": "nginx:alpine", "labels": {}, "networks": {"bridge": {"ip": ""}},
              "ports": {"80/tcp": "8088"}, "exposed": ["80/tcp"]},
    "homeassistant": {"id": "cccccccccccc", "name": "homeassistant", "state": "running", "image": "homeassistant/home-assistant", "labels": {},
                      "networks": {}, "mode": "host", "exposed": ["8123/tcp"]},
  },
  "dnets": {
    "bridge": {"id": "b00000000001", "name": "bridge", "driver": "bridge", "options": {}, "subnet": "172.17.0.0/16", "gateway": "172.17.0.1", "members": {}},
    "host": {"id": "b00000000002", "name": "host", "driver": "host", "options": {}, "subnet": None, "gateway": None, "members": {}},
    "br0.20": {"id": "b00000000003", "name": "br0.20", "driver": "macvlan", "options": {"parent": "br0.20"}, "subnet": "192.168.20.0/24", "gateway": "192.168.20.1", "members": {}},
  },
  "images": [],
  "host_ports": [22, 80, 443, 445, 139, 5900],
}
json.dump(st, open(sys.argv[1], "w"), indent=1)
EOF
# Modèles Unraid (dockerMan) : jellyfin au format actuel, nginx à l'ancien format (Networking/Publish)
mkdir -p "$T/templates"
cat > "$T/templates/my-jellyfin.xml" <<'EOF2'
<?xml version="1.0"?>
<Container version="2">
  <Name>jellyfin</Name>
  <Repository>jellyfin/jellyfin</Repository>
  <Network>bridge</Network>
  <Config Name="WebUI" Target="8096" Default="8096" Mode="tcp" Description="Interface web" Type="Port" Display="always" Required="false" Mask="false">8096</Config>
  <Config Name="Config" Target="/config" Default="" Mode="rw" Description="" Type="Path" Display="always" Required="false" Mask="false">/mnt/user/appdata/jellyfin</Config>
</Container>
EOF2
cat > "$T/templates/my-nginx.xml" <<'EOF2'
<?xml version="1.0"?>
<Container>
  <Name>nginx</Name>
  <Repository>nginx:alpine</Repository>
  <Networking>
    <Mode>bridge</Mode>
    <Publish>
      <Port>
        <HostPort>8088</HostPort>
        <ContainerPort>80</ContainerPort>
        <Protocol>tcp</Protocol>
      </Port>
    </Publish>
  </Networking>
</Container>
EOF2
export VMNET_DOCKERMAN_TEMPLATES="$T/templates" VMNET_RECREATE_CMD="python3 $HERE/mock_recreate.py"
export PATH="$T/bin:$PATH"
export VMNET_CFG_DIR="$T/cfg" VMNET_RUN_DIR="$T/run" VMNET_PLUGIN_DIR="$HERE/../src" \
       VMNET_LIBVIRT_STATUS_DIR="$T/libvirt" VMNET_SYS_NET="$T/sys" VMNET_DOCKER_AUTOSTART="$T/autostart" VMNET_NO_CSRF=1
python3 -c "import sys; sys.argv=['docker']; exec(open('$HERE/mock.py').read().replace('if __name__ == \"__main__\":', 'if False:')); write_proc(load())"
set +e

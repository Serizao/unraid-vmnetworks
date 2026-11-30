#!/usr/bin/env python3
"""Construit vmnetworks.plg (à la racine du dépôt) : un plugin Unraid autonome, tous les fichiers sont intégrés."""
import datetime
import hashlib
import pathlib
import sys

ROOT = pathlib.Path(__file__).resolve().parent
SRC = ROOT / "src"
DIST = ROOT
NAME = "vmnetworks"
VERSION = sys.argv[1] if len(sys.argv) > 1 else datetime.date.today().strftime("%Y.%m.%d")
PLUGIN_URL = "https://raw.githubusercontent.com/Serizao/unraid-vmnetworks/main/vmnetworks.plg"

# fichier source -> chemin d'installation (relatif au dossier du plugin)
FILES = [
    ("VMNetworks.page", "VMNetworks.page"),
    ("VMNetTopology.page", "VMNetTopology.page"),
    ("VMNetManage.page", "VMNetManage.page"),
    ("include/lib.php", "include/lib.php"),
    ("include/api.php", "include/api.php"),
    ("include/page.php", "include/page.php"),
    ("scripts/apply.php", "scripts/apply.php"),
    ("event/started", "event/started"),
    ("assets/vmnet.css", "assets/vmnet.css"),
    ("assets/vmnet.js", "assets/vmnet.js"),
    ("assets/topology.js", "assets/topology.js"),
    ("assets/manage.js", "assets/manage.js"),
    ("router/Dockerfile", "router/Dockerfile"),
    ("router/entrypoint.sh", "router/entrypoint.sh"),
]


def cdata(text: str) -> str:
    if "]]>" in text:
        raise SystemExit("Le contenu contient « ]]> » : impossible de l'intégrer dans un bloc CDATA.")
    return "<![CDATA[" + text + "]]>"


def main() -> None:
    digest = hashlib.sha256()
    blocks = []
    for src, dst in FILES:
        content = (SRC / src).read_text(encoding="utf-8")
        digest.update(dst.encode() + b"\0" + content.encode())
        blocks.append(f'<FILE Name="&plugdir;/{dst}">\n<INLINE>{cdata(content)}</INLINE>\n</FILE>\n')

    plg = f"""<?xml version='1.0' standalone='yes'?>
<!DOCTYPE PLUGIN [
<!ENTITY name      "{NAME}">
<!ENTITY author    "vmnetworks">
<!ENTITY version   "{VERSION}">
<!ENTITY launch    "VMNetworks">
<!ENTITY pluginURL "{PLUGIN_URL}">
<!ENTITY plugdir   "/usr/local/emhttp/plugins/&name;">
<!ENTITY cfgdir    "/boot/config/plugins/&name;">
]>
<PLUGIN name="&name;" author="&author;" version="&version;" launch="&launch;" pluginURL="&pluginURL;" min="7.0.0" icon="sitemap">

<CHANGES>
##&name;
###&version;
- Réseaux virtuels des VM : création, modes isolé / NAT / routé / niveau 2
- DHCP avec IP fixes par adresse MAC, DNS interne
- Ponts et VLAN d'Unraid, liens VM et conteneurs Docker
- Routeur virtuel (DHCP, DNS, NAT, routage entre réseaux)
- Vue graphique avec glisser-relier
</CHANGES>

<!-- Préparation : on repart d'un dossier propre -->
<FILE Run="/bin/bash">
<INLINE>
rm -rf &plugdir;
mkdir -p &plugdir;/include &plugdir;/assets &plugdir;/scripts &plugdir;/event &plugdir;/router &cfgdir;
</INLINE>
</FILE>

{''.join(blocks)}
<!-- Finalisation -->
<FILE Run="/bin/bash">
<INLINE>
chmod 0755 &plugdir;/event/started &plugdir;/router/entrypoint.sh
mkdir -p /var/lib/&name;/routers
# Réapplique la configuration si l'array tourne déjà (installation à chaud)
if [ -S /var/run/libvirt/libvirt-sock ] || [ -S /var/run/docker.sock ]; then
  nohup php &plugdir;/scripts/apply.php 3 >/dev/null 2>&amp;1 &amp;
fi
echo ""
echo "----------------------------------------------------------------"
echo " &name; &version; installé."
echo " Ouvrez l'onglet « Réseaux VM » en haut de l'interface Unraid."
echo "----------------------------------------------------------------"
echo ""
</INLINE>
</FILE>

<!-- Désinstallation : on garde vos réseaux libvirt et la configuration, on retire les routeurs -->
<FILE Run="/bin/bash" Method="remove">
<INLINE>
if command -v docker >/dev/null 2>&amp;1; then
  ids=$(docker ps -aq --filter label=vmnetworks.router 2>/dev/null)
  [ -n "$ids" ] &amp;&amp; docker rm -f $ids >/dev/null 2>&amp;1
fi
rm -rf &plugdir; /var/lib/&name;
echo "&name; désinstallé. Vos réseaux virtuels restent définis dans libvirt ; la configuration est conservée dans &cfgdir;."
</INLINE>
</FILE>

</PLUGIN>
"""
    out = DIST / f"{NAME}.plg"
    out.write_text(plg, encoding="utf-8")
    print(f"{out}  version {VERSION}  ({len(FILES)} fichiers, empreinte {digest.hexdigest()[:12]})")


if __name__ == "__main__":
    main()

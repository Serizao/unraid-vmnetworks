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
    ("VMNetFrontends.page", "VMNetFrontends.page"),
    ("include/lib.php", "include/lib.php"),
    ("include/api.php", "include/api.php"),
    ("include/page.php", "include/page.php"),
    ("include/proxy.php", "include/proxy.php"),
    ("include/ports.php", "include/ports.php"),
    ("include/lan.php", "include/lan.php"),
    ("include/wifi.php", "include/wifi.php"),
    ("scripts/apply.php", "scripts/apply.php"),
    ("scripts/refresh.php", "scripts/refresh.php"),
    ("scripts/recreate.php", "scripts/recreate.php"),
    ("event/started", "event/started"),
    ("assets/vmnet.css", "assets/vmnet.css"),
    ("assets/vmnet.js", "assets/vmnet.js"),
    ("assets/topology.js", "assets/topology.js"),
    ("assets/manage.js", "assets/manage.js"),
    ("assets/frontends.js", "assets/frontends.js"),
    ("router/Dockerfile", "router/Dockerfile"),
    ("router/entrypoint.sh", "router/entrypoint.sh"),
    ("proxy/Dockerfile", "proxy/Dockerfile"),
    ("proxy/entrypoint.sh", "proxy/entrypoint.sh"),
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

###2026.12.01.2
- Ajout de carte réseau : tous les ponts sont proposés, comme dans Unraid, y compris wlan0 en « Wi-Fi direct » (IP fixe, une VM allumée à la fois, IP déclarée automatiquement sur shim-wlan0)
- br0 sans câble choisissable (avec un avertissement) ; nom du pont affiché pour les réseaux libvirt
- Topologie : glisser une VM sur « LAN / Internet » la branche en Wi-Fi direct

###2026.12.01.1
- Nouveau type « Réseau local (Wi-Fi) » : les VM ont leur propre IP sur le réseau local alors qu'Unraid est en Wi-Fi (plage routée + proxy ARP)
- Ajout de carte : réseau local proposé en premier, br0 grisé quand il n'a pas de câble

###2026.12.01
- Cartes réseau des VM : si la VM allumée ne permet pas le branchement à chaud (q35 sans emplacement libre, passthrough…), la carte est enregistrée et active au prochain démarrage au lieu d'échouer
- Nouvelle carte : même modèle que les autres cartes de la VM par défaut (virtio-net, e1000…)
- Changer le réseau d'une carte existante (même MAC)
- Changements en attente affichés (« au prochain démarrage »)

###2026.11.30.3
- Ports Docker : retirer la publication d'un port (proposé à la création d'un frontend, ou à la main) et la remettre (proposé à la suppression du frontend, ou à la main)

###2026.11.30.2
- Frontends : proxy nginx vers les applications des VM et des conteneurs (par port, nom de domaine ou chemin, HTTP/HTTPS/TCP), configuration nginx avancée
- Ports exposés et publiés des conteneurs
- Le routeur et le proxy sont reconstruits automatiquement après une mise à jour

###2026.11.30.1
- Correctif : « Jeton de sécurité invalide » sur Unraid
</CHANGES>

<!-- Préparation : on repart d'un dossier propre -->
<FILE Run="/bin/bash">
<INLINE>
rm -rf &plugdir;
mkdir -p &plugdir;/include &plugdir;/assets &plugdir;/scripts &plugdir;/event &plugdir;/router &plugdir;/proxy &cfgdir;
</INLINE>
</FILE>

{''.join(blocks)}
<!-- Finalisation -->
<FILE Run="/bin/bash">
<INLINE>
chmod 0755 &plugdir;/event/started &plugdir;/router/entrypoint.sh &plugdir;/proxy/entrypoint.sh
mkdir -p /var/lib/&name;/routers /var/lib/&name;/proxy
# Tâche planifiée : la configuration des frontends suit les changements d'adresse (toutes les 2 minutes)
cat > &cfgdir;/&name;.cron &lt;&lt;'CRON'
# vmnetworks : met à jour les adresses des frontends
*/2 * * * * php &plugdir;/scripts/refresh.php &amp;> /dev/null
CRON
[ -x /usr/local/sbin/update_cron ] &amp;&amp; /usr/local/sbin/update_cron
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
  ids=$(docker ps -aq --filter label=vmnetworks.router 2>/dev/null; docker ps -aq --filter label=vmnetworks.proxy 2>/dev/null)
  [ -n "$ids" ] &amp;&amp; docker rm -f $ids >/dev/null 2>&amp;1
fi
rm -f &cfgdir;/&name;.cron
[ -x /usr/local/sbin/update_cron ] &amp;&amp; /usr/local/sbin/update_cron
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

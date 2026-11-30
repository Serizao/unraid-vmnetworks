# Réseaux VM — plugin Unraid

Plugin Unraid (7.0 ou plus) pour créer et relier des réseaux virtuels entre vos VM et vos conteneurs Docker, avec une vue graphique.

Il ajoute un menu **Réseaux VM** avec deux onglets :

- **Topologie** : un schéma de vos VM, conteneurs, réseaux, routeurs et ponts Unraid. Pour relier deux éléments, glissez le **+** d'une VM, d'un conteneur ou d'un routeur jusqu'à un réseau. Cliquez sur un élément ou sur un lien pour voir ses détails et les actions possibles.
- **Réseaux et routeurs** : la même chose sous forme de tableaux.

![Onglet Topologie](docs/topologie.png)

> ⚠️ **Version expérimentale.** Le code a été testé avec des commandes `virsh` et `docker` simulées et dans un navigateur, mais pas encore sur un vrai serveur Unraid. Essayez-le d'abord sur des VM de test. Comme tout plugin Unraid, il s'exécute avec les droits root.

## Fonctions

| Fonction | Détail |
|---|---|
| Réseaux virtuels | Quatre types : **NAT** (accès Internet via Unraid), **Isolé** (les VM se voient entre elles et voient Unraid, sans Internet), **Routé** (pas de NAT, joignable depuis le LAN si votre box connaît la route) et **Niveau 2** (un simple switch, sans adresse côté Unraid). |
| DHCP | Plage DHCP réglable pour chaque réseau. Les baux en cours sont affichés. |
| IP fixes par MAC | Réservations DHCP. Un bouton « Rendre fixe » transforme un bail en cours en réservation. Quand vous reliez une VM, vous pouvez lui donner une IP fixe tout de suite. |
| DNS interne | Domaine local (ex. `lab.lan`) et entrées DNS manuelles. Les machines en DHCP sont enregistrées automatiquement avec leur nom, et les conteneurs reliés reçoivent une entrée à leur nom. |
| VLAN | Les ponts VLAN d'Unraid (`br0.20`…) apparaissent automatiquement et peuvent être reliés aux VM et aux conteneurs. |
| Docker ↔ VM | Un conteneur peut recevoir une interface dans le réseau d'une VM (IP choisie ou automatique dans une plage réservée). |
| Routeur virtuel | Un petit conteneur (Alpine + dnsmasq + iptables) relié à plusieurs réseaux. Il route entre ces réseaux, fournit l'accès Internet (NAT) et, sur les réseaux « Niveau 2 », sert de passerelle, de serveur DHCP et de DNS. |
| Thème | Clair ou sombre, selon le thème d'Unraid. |

## Installation

Il faut que le service **VM** soit activé (Réglages → Gestionnaire de VM). Pour relier des conteneurs ou créer un routeur, **Docker** doit aussi être activé.

### Par l'adresse du plugin (recommandé)

Dans l'interface web d'Unraid, ouvrez **Plugins**, onglet **Install Plugin** (« Installer un plugin » en français). Collez cette adresse, puis cliquez sur **Installer** :

```
https://raw.githubusercontent.com/Serizao/unraid-vmnetworks/main/vmnetworks.plg
```

Ou, dans un terminal Unraid :

```
plugin install https://raw.githubusercontent.com/Serizao/unraid-vmnetworks/main/vmnetworks.plg
```

Le menu **Réseaux VM** apparaît dans la barre du haut. Les mises à jour sont proposées dans **Plugins → Vérifier les mises à jour**.

### Sans Internet sur le serveur

1. Téléchargez [`vmnetworks.plg`](vmnetworks.plg) et copiez-le sur la clé USB d'Unraid, dans `config/plugins/`. Avec le partage `flash` depuis un Mac, c'est `smb://<serveur>/flash/config/plugins/`.
2. Installez-le avec l'adresse locale `/boot/config/plugins/vmnetworks.plg`, dans l'onglet **Install Plugin** ou avec `plugin install`.

Le fichier `.plg` contient tout le plugin : il n'y a rien d'autre à télécharger. Seul le routeur virtuel a besoin d'Internet, la première fois, pour récupérer l'image Alpine.

## Premiers pas (Unraid en Wi-Fi)

Tant qu'Unraid est connecté en Wi-Fi, `br0` n'a pas de câble : les VM ne peuvent pas l'utiliser pour joindre votre box. Le plugin le signale. La solution est un réseau **NAT** :

1. **+ Réseau** → Type « NAT », sous-réseau proposé (ex. `10.10.10.0/24`), domaine `lab.lan` → **Créer**.
2. Dans **Topologie**, glissez le **+** de la VM vers ce réseau. Cochez « IP fixe » si vous voulez une adresse stable.
3. Redémarrez la VM (ou attendez le renouvellement DHCP) : elle obtient une adresse du réseau et sort sur Internet par Unraid.
4. Pour qu'un conteneur (ex. Jellyfin) parle directement à la VM, glissez son **+** vers le même réseau. Il reçoit une IP dans la fin du sous-réseau (ex. `10.10.10.224`). La VM le joint alors par son nom : `jellyfin.lab.lan`.

Depuis votre Mac, les VM d'un réseau NAT ne sont pas joignables directement. Passez par Unraid (VNC dans l'interface) ou utilisez un réseau « Routé » avec une route sur votre box.

## Comment ça marche

- **Réseaux** : chaque réseau est un réseau libvirt (`virsh net-define`), donc il est aussi visible dans le menu VM d'Unraid. Le plugin ne touche ni à `default` ni à `br0`, sauf pour les réservations et le DNS de `default`.
- **Réservations et DNS** : sur les réseaux NAT, Isolé et Routé, c'est le dnsmasq de libvirt qui s'en charge (`virsh net-update`), sans redémarrer le réseau. Sur un réseau « Niveau 2 », c'est le routeur virtuel relié.
- **Conteneurs** : le plugin crée un réseau Docker `macvlan` nommé `vmnet-<réseau>` sur le pont du réseau (`virbrN`), puis y branche le conteneur avec `docker network connect --ip`. Le conteneur garde son réseau habituel pour Internet. La plage Docker (par défaut le dernier bloc du sous-réseau, ex. `.224/27`) est séparée de la plage DHCP pour éviter les conflits.
- **Routeur virtuel** : conteneur `vmnet-router-rN`, construit localement à partir de `alpine:3.20`. Il faut Internet la première fois, pour télécharger l'image de base. Sa configuration est générée dans `/var/lib/vmnetworks/routers/rN/`, et le routeur la recharge tout seul quand elle change.
- **Démarrage du serveur** : 20 secondes après le démarrage de l'array, le plugin redémarre les réseaux en démarrage auto, relance les routeurs et rebranche les conteneurs. Le bouton **Réappliquer** fait la même chose à la demande.

## Limites connues

- **Unraid ↔ conteneur sur un réseau de VM** : c'est la limite classique de `macvlan`. Unraid lui-même ne peut pas joindre l'IP qu'un conteneur a dans un réseau de VM. Les VM et les autres conteneurs, eux, le peuvent. Pour joindre le conteneur depuis Unraid, utilisez son adresse habituelle.
- **Routeur et réseaux NAT / Isolé / Routé** : dans ces réseaux, les VM ont Unraid comme passerelle, pas le routeur.
  - Les machines d'un réseau « Niveau 2 » derrière le routeur joignent bien ces VM.
  - Dans l'autre sens, ajoutez une route dans la VM. Le panneau du lien routeur indique la commande exacte, par exemple :
    - Linux : `ip route add 10.30.0.0/24 via 10.10.0.2`
    - Windows : `route -p add 10.30.0.0 mask 255.255.255.0 10.10.0.2`
- **Conteneurs mis à jour** : quand Unraid recrée un conteneur (mise à jour, modification du modèle), il perd l'interface ajoutée. Le plugin le signale (lien en pointillés rouges). Cliquez sur **Réappliquer** pour la remettre ; c'est aussi fait automatiquement au redémarrage.
- **VLAN** : le plugin ne crée pas de VLAN. Activez-les dans Réglages → Paramètres réseau ; ils apparaissent ensuite tout seuls. Pour y relier des conteneurs, activez aussi le réseau Docker personnalisé correspondant dans Réglages → Docker.
- **Changer le sous-réseau ou le type** d'un réseau oblige à déconnecter d'abord ses conteneurs et routeurs. Les VM allumées sont rebranchées automatiquement après le redémarrage du réseau.
- IPv4 uniquement.

## Désinstallation

Utilisez **Plugins → Désinstaller**, ou cette commande :

```
plugin remove vmnetworks.plg
```

Les routeurs sont supprimés. Les réseaux libvirt et la configuration (`/boot/config/plugins/vmnetworks/`) sont conservés, pour ne pas casser vos VM. Supprimez les réseaux dans l'interface avant de désinstaller si vous n'en voulez plus.

## Dépannage

| Pour… | Commande (terminal Unraid) |
|---|---|
| Voir les réseaux libvirt | `virsh net-list --all` puis `virsh net-dumpxml <nom>` |
| Voir les réseaux Docker du plugin | `docker network ls --filter label=vmnetworks.net` |
| Lire le journal du plugin | `grep vmnetworks /var/log/syslog` |
| Lire le journal d'un routeur | `docker logs vmnet-router-r1` |
| Voir les baux DHCP d'un routeur | `docker exec vmnet-router-r1 cat /tmp/dnsmasq.leases` |
| Tout réappliquer à la main | `php /usr/local/emhttp/plugins/vmnetworks/scripts/apply.php` |

La configuration du plugin est dans `/boot/config/plugins/vmnetworks/config.json`. Elle contient les liens des conteneurs et des routeurs, la disposition du schéma, et le sous-réseau et les services des réseaux « Niveau 2 ».

## Développement

```
vmnetworks.plg       le plugin à installer (généré par build.py, ne pas modifier à la main)
src/                 sources du plugin (pages Unraid, PHP, JS, CSS, routeur)
build.py             génère vmnetworks.plg (tous les fichiers intégrés)
tests/run.sh         scénario de bout en bout de la bibliothèque PHP (virsh/docker/ip simulés)
tests/ui/            test de l'interface dans Chrome sans écran (puppeteer-core)
```

Pour publier une nouvelle version :

1. modifiez `src/` ;
2. lancez `python3 build.py`. La version est la date du jour ; pour une deuxième version le même jour, ajoutez un numéro, par exemple `python3 build.py 2026.11.30.2` (pas de lettre : Unraid la verrait comme plus ancienne) ;
3. lancez `./publier.sh "message"` : il fait le commit et le push.

Sur Unraid, la mise à jour se fait dans **Plugins → Vérifier les mises à jour**, ou dans le terminal avec `plugin update vmnetworks.plg`.

Pour tester :

```
bash tests/run.sh
source tests/setup_env.sh && php tests/ui/seed.php && php -S 127.0.0.1:8765 tests/ui/server.php &
npm install puppeteer-core && node tests/ui/ui_test.js /tmp/captures
```

# Réseaux VM — plugin Unraid

Plugin Unraid (7.0 ou plus) pour créer et relier des réseaux virtuels entre vos VM et vos conteneurs Docker, avec une vue graphique.

Il ajoute un menu **Réseaux VM** avec trois onglets :

- **Topologie** : un schéma de vos VM, conteneurs, réseaux, routeurs, frontends et ponts Unraid. Pour relier deux éléments, glissez le **+** d'une VM, d'un conteneur ou d'un routeur jusqu'à un réseau. Cliquez sur un élément ou sur un lien pour voir ses détails et les actions possibles.
- **Réseaux et routeurs** : la même chose sous forme de tableaux.
- **Frontends** : publier les applications des VM et des conteneurs sur le réseau local, comme avec un nginx, et voir les ports de chaque conteneur.

![Onglet Topologie](docs/topologie.png)

> ⚠️ **Version expérimentale.** Le code a été testé avec des commandes `virsh` et `docker` simulées et dans un navigateur, mais pas encore sur un vrai serveur Unraid. Essayez-le d'abord sur des VM de test. Comme tout plugin Unraid, il s'exécute avec les droits root.

## Fonctions

| Fonction | Détail |
|---|---|
| Réseaux virtuels | Cinq types : **NAT** (accès Internet via Unraid), **Isolé** (les VM se voient entre elles et voient Unraid, sans Internet), **Routé** (pas de NAT, joignable depuis le LAN si votre box connaît la route), **Niveau 2** (un simple switch, sans adresse côté Unraid) et **Réseau local (Wi-Fi)** (les VM ont leur propre IP sur votre réseau local alors qu'Unraid est en Wi-Fi). |
| DHCP | Plage DHCP réglable pour chaque réseau. Les baux en cours sont affichés. |
| IP fixes par MAC | Réservations DHCP. Un bouton « Rendre fixe » transforme un bail en cours en réservation. Quand vous reliez une VM, vous pouvez lui donner une IP fixe tout de suite. |
| DNS interne | Domaine local (ex. `lab.lan`) et entrées DNS manuelles. Les machines en DHCP sont enregistrées automatiquement avec leur nom, et les conteneurs reliés reçoivent une entrée à leur nom. |
| VLAN | Les ponts VLAN d'Unraid (`br0.20`…) apparaissent automatiquement et peuvent être reliés aux VM et aux conteneurs. |
| Docker ↔ VM | Un conteneur peut recevoir une interface dans le réseau d'une VM (IP choisie ou automatique dans une plage réservée). |
| Routeur virtuel | Un petit conteneur (Alpine + dnsmasq + iptables) relié à plusieurs réseaux. Il route entre ces réseaux, fournit l'accès Internet (NAT) et, sur les réseaux « Niveau 2 », sert de passerelle, de serveur DHCP et de DNS. |
| Frontends | Un proxy nginx publie une application d'une VM ou d'un conteneur sur un port d'Unraid. Il gère les noms de domaine, les chemins (`/films`, avec ou sans retrait du préfixe), HTTPS (certificat auto-signé), les cibles en HTTPS et le TCP brut (SSH, RDP…). Une zone permet d'ajouter sa propre configuration nginx. |
| Ports des conteneurs | Ports publiés sur Unraid et ports seulement exposés, dans le schéma et dans les tableaux. Un clic sur un port permet de créer un frontend, ou de retirer et remettre sa publication Docker. |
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

## Une IP sur le réseau local pour les VM

**Avec un câble.** Branchez un câble réseau sur le NUC et reliez la VM à **br0**. Elle reçoit une IP de la box, comme n'importe quel appareil, et la découverte automatique (mDNS, Steam Remote Play…) fonctionne.

**En Wi-Fi.** Un pont ne passe pas par le Wi-Fi : la borne n'accepte qu'une adresse matérielle par appareil, donc br0 ne marche pas. Le plugin propose deux solutions.

### Wi-Fi direct (une VM à la fois)

C'est le `wlan0` de la liste « Source réseau » du formulaire VM d'Unraid (7.1 et plus) : la VM partage le Wi-Fi d'Unraid (interface `shim-wlan0`, même adresse MAC que le Wi-Fi).

1. **+ Carte réseau** sur la VM → Réseau **wlan0 — Wi-Fi direct**, ou dans la Topologie, glissez le **+** de la VM sur **LAN / Internet**.
2. Donnez-lui une **IP fixe** de votre réseau (le plugin en propose une libre, ex. `192.168.3.50`), hors de la plage DHCP de la box si possible.
3. Le plugin affiche ensuite les réglages à faire **dans la VM** : IP, masque, passerelle, DNS (la box ne lui donnera pas d'adresse).

Règles, les mêmes que dans Unraid :

- **Une seule VM allumée à la fois** en Wi-Fi direct. Si une autre est déjà allumée, la carte est ajoutée pour le prochain démarrage.
- Le plugin déclare l'IP de la VM sur Unraid (`ip addr add <IP>/32 dev shim-wlan0`, l'étape qu'Unraid laisse à faire à la main) et la remet après une reconnexion du Wi-Fi ou un redémarrage.
- Une carte Wi-Fi direct ajoutée depuis le formulaire d'Unraid apparaît avec « IP à indiquer » : cliquez dessus pour donner son IP au plugin.

### Réseau local (Wi-Fi) (plusieurs VM)

Le type **Réseau local (Wi-Fi)** donne à plusieurs VM une vraie IP de votre réseau, par DHCP :

1. **+ Réseau local (Wi-Fi)**, ou « Créer le réseau local via Wi-Fi » dans la fenêtre **+ Carte réseau** d'une VM. Le plugin propose une petite plage libre de votre réseau, par exemple `192.168.3.192/27` : il évite l'adresse d'Unraid et celle de la box.
2. **Excluez cette plage du DHCP de votre box.** Si la box distribue `192.168.3.2` à `192.168.3.150`, vous êtes tranquille ; sinon, réduisez sa plage. Sans ça, deux appareils pourraient recevoir la même adresse.
3. Ajoutez une carte sur ce réseau à la VM. Elle reçoit une IP de la plage (par DHCP, ou une IP fixe) et votre Mac, votre téléphone et la box la joignent directement, par exemple `192.168.3.200`.

Comment ça marche :

- Unraid route la plage vers un pont virtuel. C'est un réseau libvirt « routé », limité à l'interface Wi-Fi.
- Unraid répond sur le Wi-Fi aux requêtes ARP pour ces adresses (*proxy ARP*). Pour la borne, tout le trafic vient de la seule adresse matérielle d'Unraid.
- Une tâche planifiée remet ces réponses toutes les 2 minutes, au cas où le Wi-Fi se reconnecte.

Limites :

- La diffusion ne traverse pas (découverte automatique, mDNS, « auto » de Steam Remote Play, Chromecast…). Ajoutez la machine par son IP.
- Les VM reçoivent leur adresse du plugin, pas de la box, donc la box ne les affiche pas dans sa liste DHCP.
- IPv4 seulement.

## Premiers pas (Unraid en Wi-Fi)

Tant qu'Unraid est connecté en Wi-Fi, `br0` n'a pas de câble : les VM ne peuvent pas l'utiliser pour joindre votre box. Le plugin le signale. Pour que la VM ait sa propre IP sur votre réseau local, utilisez un **Réseau local (Wi-Fi)** (section précédente). Pour Internet seulement, un réseau **NAT** suffit :

1. **+ Réseau** → Type « NAT », sous-réseau proposé (ex. `10.10.10.0/24`), domaine `lab.lan` → **Créer**.
2. Dans **Topologie**, glissez le **+** de la VM vers ce réseau. Cochez « IP fixe » si vous voulez une adresse stable.
3. Redémarrez la VM (ou attendez le renouvellement DHCP) : elle obtient une adresse du réseau et sort sur Internet par Unraid.
4. Pour qu'un conteneur (ex. Jellyfin) parle directement à la VM, glissez son **+** vers le même réseau. Il reçoit une IP dans la fin du sous-réseau (ex. `10.10.10.224`). La VM le joint alors par son nom : `jellyfin.lab.lan`.

Depuis votre Mac, les VM d'un réseau NAT ne sont pas joignables directement : utilisez un **Réseau local (Wi-Fi)**, un frontend, ou un réseau « Routé » avec une route sur votre box.

## Cartes réseau des VM

- **Choix du réseau** : comme dans le formulaire d'Unraid, tous les ponts sont proposés. Ce sont les réseaux du plugin avec leur pont (`lab (virbr1)`…), `br0` et ses VLAN (même sans câble, avec un avertissement), et `wlan0` en Wi-Fi direct.
- **Ajouter une carte** : bouton **+ Carte réseau** d'une VM, ou glisser le **+** de la VM sur un réseau dans la Topologie. La carte prend par défaut le même modèle que les autres cartes de la VM (`virtio-net` pour une VM créée par Unraid). Choisissez `e1000` pour un Windows sans pilotes virtio.
- **Changer de réseau** : chaque carte a un bouton « changer de réseau ». Elle garde son adresse MAC et son modèle, et ses anciennes réservations DHCP sont retirées.
- **VM allumée** : le changement est fait à chaud quand la VM le permet. Les machines q35 n'ont souvent plus d'emplacement PCIe libre, surtout avec un GPU en passthrough. Dans ce cas, le changement est enregistré dans la configuration de la VM et appliqué à son prochain démarrage. Il apparaît en attendant avec la mention « au prochain démarrage », et en pointillés dans la Topologie.

## Frontends (proxy nginx)

![Onglet Frontends](docs/frontends.png)

Un frontend rend une application joignable depuis votre réseau local, en passant par Unraid, même si elle tourne dans un réseau virtuel isolé.

1. Onglet **Frontends** → **+ Frontend**. Vous pouvez aussi cliquer sur un port d'un conteneur, ou, dans la Topologie, glisser le **+** d'une VM ou d'un conteneur sur le nœud « Frontends ».
2. Choisissez l'application et son port. Le plugin propose les ports déclarés par le conteneur, ainsi qu'un port libre sur Unraid.
3. Facultatif :
   - un **nom de domaine** (`jellyfin.lan`) : plusieurs applications peuvent alors partager un même port ;
   - un **chemin** (`/films`) : le préfixe est retiré avant d'arriver à l'application, sauf si vous cochez « Transmettre le chemin » (pour les applications réglées avec une « base URL ») ;
   - **HTTPS**.
4. Un aperçu affiche l'adresse finale, par exemple `http://192.168.3.242:8096/`. Cliquez sur **Créer**.

Exemples :

| Adresse sur le réseau local | Vers |
|---|---|
| `http://192.168.3.242:8096/` | Jellyfin (conteneur) |
| `http://ha.lan:8080/` et `http://nas.lan:8080/` | deux applications sur le même port, choisies par leur nom |
| `http://192.168.3.242:8080/films/` | une application sous un chemin |
| `192.168.3.242:2222` (TCP) | SSH d'une VM |

À savoir :

- **Le conteneur du proxy** : `vmnet-proxy`, construit à partir d'Alpine et de nginx. Il publie les ports choisis et rejoint tout seul les réseaux des VM dont il a besoin.
- **Vérification avant application** : chaque modification est testée par `nginx -t`. En cas d'erreur, le message s'affiche dans le formulaire et l'ancienne configuration reste en service. Le bouton **Voir nginx.conf** affiche la configuration générée.
- **Adresses qui changent** : quand une cible change d'adresse (conteneur redémarré, nouveau bail DHCP d'une VM), la configuration est mise à jour dans les 2 minutes par une tâche planifiée. Pour une VM, une IP fixe reste plus sûre.
- **Ports déjà pris** : 80 et 443 sont utilisés par l'interface d'Unraid. Le plugin refuse un port déjà utilisé sur le serveur.
- **Noms de domaine** : ils doivent pointer vers l'adresse d'Unraid, dans le DNS de votre box, d'un Pi-hole ou dans `/etc/hosts` de votre Mac.
- **Certificat HTTPS** : il est auto-signé, donc le navigateur affiche un avertissement la première fois. Il est conservé sur la clé USB.
- **Configuration avancée** (bouton **nginx avancé…**) : vos propres blocs `server` dans `http { }` ou `stream { }` (UDP compris). Déclarez les ports qu'ils utilisent dans « Ports à publier ».

## Retirer la publication Docker d'un port

Quand une application passe par un frontend, son port publié par Docker (`-p 8096:8096`) n'est souvent plus utile. Il est même gênant si le frontend veut reprendre ce numéro. Le plugin le propose sans l'imposer :

- **À la création d'un frontend** : une case « Retirer la publication Docker de ce port » apparaît quand le port de l'application est publié. Elle est décochée par défaut. Cochée, le frontend peut reprendre le même port, et l'adresse ne change pas pour les utilisateurs.
- **À la suppression d'un frontend** : le plugin propose de republier le port comme avant. La case est cochée si plus aucun frontend ne sert l'application, décochée sinon.
- **À la main** : cliquez sur un port (onglet Frontends, ou panneau d'un conteneur dans la Topologie), puis « Retirer la publication Docker » ou « Republier sur … ».

Ce qui se passe :

1. **Le modèle est modifié.** Docker ne sait pas changer les ports d'un conteneur existant. Le plugin retire donc l'entrée du port du modèle Unraid du conteneur (`/boot/config/plugins/dockerMan/templates-user/my-<nom>.xml`). Les formats récent et ancien sont gérés. Le changement reste ainsi en place quand vous modifiez ou mettez à jour le conteneur dans l'onglet Docker.
2. **Une copie est gardée.** Une sauvegarde du modèle est faite à chaque modification, dans `/boot/config/plugins/vmnetworks/template-backups/`. L'entrée retirée est conservée pour être remise à l'identique.
3. **Le conteneur est recréé** à partir du modèle, avec les fonctions d'Unraid, comme le bouton « Appliquer », mais sans télécharger de nouvelle image. Cela entraîne quelques secondes d'interruption. Il est ensuite rebranché sur ses réseaux de VM, et les frontends suivent sa nouvelle adresse.
4. **En cas d'échec**, le modèle d'origine est remis.

Limites :

- Cela ne concerne que les conteneurs créés depuis l'onglet Docker (avec un modèle) et en réseau `bridge` ou personnalisé.
- Un port ajouté par un « paramètre supplémentaire » (`-p` dans Extra Parameters) doit être retiré à la main dans Docker → Modifier.
- Si l'auteur du modèle le met à jour, un port retiré peut revenir. Le plugin le signale par une pastille orange « ⚠ », et vous pouvez le retirer à nouveau.
- Le lien « WebUI » d'Unraid pour ce conteneur peut ne plus fonctionner : passez par le frontend.

## Comment ça marche

- **Réseaux** : chaque réseau est un réseau libvirt (`virsh net-define`), donc il est aussi visible dans le menu VM d'Unraid. Le plugin ne touche ni à `default` ni à `br0`, sauf pour les réservations et le DNS de `default`.
- **Réservations et DNS** : sur les réseaux NAT, Isolé et Routé, c'est le dnsmasq de libvirt qui s'en charge (`virsh net-update`), sans redémarrer le réseau. Sur un réseau « Niveau 2 », c'est le routeur virtuel relié.
- **Conteneurs** : le plugin crée un réseau Docker `macvlan` nommé `vmnet-<réseau>` sur le pont du réseau (`virbrN`), puis y branche le conteneur avec `docker network connect --ip`. Le conteneur garde son réseau habituel pour Internet. La plage Docker (par défaut le dernier bloc du sous-réseau, ex. `.224/27`) est séparée de la plage DHCP pour éviter les conflits.
- **Routeur virtuel** : conteneur `vmnet-router-rN`, construit localement à partir de `alpine:3.20`. Il faut Internet la première fois, pour télécharger l'image de base. Sa configuration est générée dans `/var/lib/vmnetworks/routers/rN/`, et le routeur la recharge tout seul quand elle change.
- **Démarrage du serveur** : 20 secondes après le démarrage de l'array, le plugin redémarre les réseaux en démarrage auto, relance les routeurs et le proxy, puis rebranche les conteneurs. Le bouton **Réappliquer** fait la même chose à la demande.
- **Mises à jour** : les images du routeur et du proxy portent une empreinte de leur contenu. Après une mise à jour du plugin qui les modifie, elles sont reconstruites et les conteneurs recréés automatiquement.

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

Les routeurs et le proxy sont supprimés. Les réseaux libvirt et la configuration (`/boot/config/plugins/vmnetworks/`) sont conservés, pour ne pas casser vos VM. Supprimez les réseaux dans l'interface avant de désinstaller si vous n'en voulez plus.

## Dépannage

| Pour… | Commande (terminal Unraid) |
|---|---|
| Voir les réseaux libvirt | `virsh net-list --all` puis `virsh net-dumpxml <nom>` |
| Voir les adresses annoncées sur le Wi-Fi (réseau local via Wi-Fi) | `ip neigh show proxy dev wlan0` |
| Voir les IP des VM en Wi-Fi direct | `ip -4 addr show dev shim-wlan0` |
| Voir les réseaux Docker du plugin | `docker network ls --filter label=vmnetworks.net` |
| Lire le journal du plugin | `grep vmnetworks /var/log/syslog` |
| Lire le journal d'un routeur | `docker logs vmnet-router-r1` |
| Lire le journal du proxy des frontends | `docker logs vmnet-proxy` |
| Voir la configuration nginx en service | `cat /var/lib/vmnetworks/proxy/nginx.conf` |
| Remettre un modèle de conteneur sauvegardé | `ls /boot/config/plugins/vmnetworks/template-backups/` puis copier le fichier voulu vers `/boot/config/plugins/dockerMan/templates-user/my-<nom>.xml` |
| Voir les baux DHCP d'un routeur | `docker exec vmnet-router-r1 cat /tmp/dnsmasq.leases` |
| Tout réappliquer à la main | `php /usr/local/emhttp/plugins/vmnetworks/scripts/apply.php` |

La configuration du plugin est dans `/boot/config/plugins/vmnetworks/config.json`. Elle contient les liens des conteneurs et des routeurs, la disposition du schéma, et le sous-réseau et les services des réseaux « Niveau 2 ».

## Développement

```
vmnetworks.plg       le plugin à installer (généré par build.py, ne pas modifier à la main)
src/                 sources du plugin (pages Unraid, PHP, JS, CSS, routeur)
build.py             génère vmnetworks.plg (tous les fichiers intégrés)
tests/run.sh         scénarios de bout en bout (réseaux, routeurs, frontends, ports Docker) avec virsh/docker/ip simulés
                     et un vrai « nginx -t » pour valider les configurations (apt install nginx libnginx-mod-stream)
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

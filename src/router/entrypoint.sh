#!/bin/sh
# Routeur virtuel du plugin vmnetworks.
# - /config/router.env    : NAT=0|1, FORWARD=0|1, SUBNETS="a/b c/d", MASQ_SUBNETS="...", UPLINK_GW=a.b.c.d
# - /config/dnsmasq.conf  : DHCP et DNS des réseaux servis par ce routeur
# Le script surveille la configuration et les interfaces, et réapplique dès que ça change.

CONF=${VMNET_CONF:-/config}
DNSMASQ_PID=""

# Choix d'iptables (nft ou legacy selon ce que le noyau accepte)
IPT=iptables
if ! iptables -t nat -L -n >/dev/null 2>&1; then
  if command -v iptables-legacy >/dev/null 2>&1; then IPT=iptables-legacy; fi
fi

# Sortie Internet : réseau Docker « bridge ». Sa passerelle est fournie par le plugin (UPLINK_GW) ;
# à défaut, on garde la route par défaut trouvée au démarrage.
START_GW=$(ip -4 route show default | awk '{print $3; exit}')

uplink_dev() {
  ip -4 route get "$1" 2>/dev/null | awk '{for (i = 1; i < NF; i++) if ($i == "dev") { print $(i + 1); exit }}'
}

apply_rules() {
  NAT=0; FORWARD=1; SUBNETS=""; MASQ_SUBNETS=""; UPLINK_GW=""
  [ -f "$CONF/router.env" ] && . "$CONF/router.env"
  GW=${UPLINK_GW:-$START_GW}
  UPLINK_DEV=""

  # Docker peut déplacer la route par défaut quand on ajoute des réseaux : on la remet sur la sortie Internet.
  if [ -n "$GW" ]; then
    UPLINK_DEV=$(uplink_dev "$GW")
    cur=$(ip -4 route show default | awk '{print $3; exit}')
    if [ -n "$UPLINK_DEV" ] && [ "$cur" != "$GW" ]; then
      ip route replace default via "$GW" dev "$UPLINK_DEV"
    fi
  fi
  echo "[vmnet-router] sortie Internet : ${UPLINK_DEV:-aucune} via ${GW:-?}"

  $IPT -t nat -F VMNET_NAT 2>/dev/null || { $IPT -t nat -N VMNET_NAT; $IPT -t nat -A POSTROUTING -j VMNET_NAT; }
  $IPT -F VMNET_FWD 2>/dev/null || { $IPT -N VMNET_FWD; $IPT -I FORWARD 1 -j VMNET_FWD; }

  for s in $SUBNETS; do
    if [ -n "$UPLINK_DEV" ]; then
      if [ "$NAT" = "1" ]; then
        $IPT -t nat -A VMNET_NAT -s "$s" -o "$UPLINK_DEV" -j MASQUERADE
      else
        $IPT -A VMNET_FWD -s "$s" -o "$UPLINK_DEV" -j DROP
      fi
    fi
    if [ "$FORWARD" != "1" ]; then
      for d in $SUBNETS; do
        [ "$s" != "$d" ] && $IPT -A VMNET_FWD -s "$s" -d "$d" -j DROP
      done
    fi
  done

  # Réseaux dont les machines ont une autre passerelle (réseaux NAT/isolés de libvirt) :
  # on masque l'adresse source pour que les réponses reviennent par le routeur.
  if [ "$FORWARD" = "1" ]; then
    for d in $MASQ_SUBNETS; do
      $IPT -t nat -A VMNET_NAT -d "$d" ! -s "$d" -j MASQUERADE
    done
  fi
  echo "[vmnet-router] règles appliquées (NAT=$NAT, routage entre réseaux=$FORWARD, réseaux: ${SUBNETS:-aucun})"
}

stop_dnsmasq() {
  if [ -n "$DNSMASQ_PID" ]; then
    kill "$DNSMASQ_PID" 2>/dev/null
    wait "$DNSMASQ_PID" 2>/dev/null
    DNSMASQ_PID=""
  fi
}

start_dnsmasq() {
  stop_dnsmasq
  if [ -s "$CONF/dnsmasq.conf" ]; then
    dnsmasq --keep-in-foreground --conf-file="$CONF/dnsmasq.conf" --log-facility=- &
    DNSMASQ_PID=$!
  fi
}

signature() {
  { cat "$CONF"/* 2>/dev/null; ip -4 -o addr show; } | md5sum | cut -d' ' -f1
}

trap 'stop_dnsmasq; exit 0' TERM INT

LAST=""
while true; do
  S=$(signature)
  if [ "$S" != "$LAST" ]; then
    apply_rules
    start_dnsmasq
    LAST="$S"
  elif [ -n "$DNSMASQ_PID" ] && ! kill -0 "$DNSMASQ_PID" 2>/dev/null; then
    echo "[vmnet-router] dnsmasq arrêté, redémarrage"
    start_dnsmasq
  fi
  sleep 5 &
  wait $!
done

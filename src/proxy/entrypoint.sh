#!/bin/sh
# Proxy des frontends du plugin vmnetworks.
# - /config/nginx.conf : générée par le plugin (déjà vérifiée par « nginx -t »)
# - /config/proxy.env  : UPLINK_GW = passerelle du réseau Docker « bridge »
# - /data              : certificat auto-signé (conservé sur la clé USB)
CONF=${VMNET_CONF:-/config}
DATA=${VMNET_DATA:-/data}
mkdir -p "$DATA" /run/nginx

if [ ! -s "$DATA/cert.pem" ] || [ ! -s "$DATA/key.pem" ]; then
  echo "[vmnet-proxy] création du certificat auto-signé"
  openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -subj "/CN=vmnetworks" \
    -keyout "$DATA/key.pem" -out "$DATA/cert.pem" >/dev/null 2>&1
  chmod 600 "$DATA/key.pem"
fi

# Les réponses aux clients du LAN doivent repartir par le réseau « bridge » (ports publiés),
# même si Docker a placé la route par défaut sur un autre réseau rejoint par le proxy.
fix_route() {
  UPLINK_GW=""
  [ -f "$CONF/proxy.env" ] && . "$CONF/proxy.env"
  [ -n "$UPLINK_GW" ] || return 0
  cur=$(ip -4 route show default | awk '{print $3; exit}')
  [ "$cur" = "$UPLINK_GW" ] || ip route replace default via "$UPLINK_GW" 2>/dev/null
}

signature() { cat "$CONF/nginx.conf" 2>/dev/null | md5sum | cut -d' ' -f1; }

while [ ! -s "$CONF/nginx.conf" ]; do sleep 2; done
fix_route

NGINX_PID=""
start_nginx() {
  nginx -c "$CONF/nginx.conf" -g 'daemon off;' &
  NGINX_PID=$!
  echo "[vmnet-proxy] nginx démarré"
}
trap '[ -n "$NGINX_PID" ] && kill "$NGINX_PID" 2>/dev/null; wait; exit 0' TERM INT

start_nginx
LAST=$(signature)
while true; do
  sleep 5 &
  wait $!
  fix_route
  if ! kill -0 "$NGINX_PID" 2>/dev/null; then
    echo "[vmnet-proxy] nginx arrêté, redémarrage"
    start_nginx
    LAST=$(signature)
    continue
  fi
  S=$(signature)
  if [ "$S" != "$LAST" ]; then
    if nginx -t -q -c "$CONF/nginx.conf"; then
      nginx -c "$CONF/nginx.conf" -s reload && echo "[vmnet-proxy] configuration rechargée"
    else
      echo "[vmnet-proxy] configuration refusée, l'ancienne reste en service"
    fi
    LAST="$S"
  fi
done

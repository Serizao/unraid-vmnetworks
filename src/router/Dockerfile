FROM alpine:3.20
RUN apk add --no-cache dnsmasq iptables iproute2
COPY entrypoint.sh /entrypoint.sh
RUN chmod 0755 /entrypoint.sh
LABEL org.opencontainers.image.title="vmnetworks-router" \
      org.opencontainers.image.description="Routeur virtuel du plugin Unraid vmnetworks (DHCP, DNS, NAT, routage)"
ENTRYPOINT ["/entrypoint.sh"]

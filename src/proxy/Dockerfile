FROM alpine:3.20
RUN apk add --no-cache nginx nginx-mod-stream openssl iproute2
COPY entrypoint.sh /entrypoint.sh
RUN chmod 0755 /entrypoint.sh
LABEL org.opencontainers.image.title="vmnetworks-proxy" \
      org.opencontainers.image.description="Proxy des frontends du plugin Unraid vmnetworks (nginx)"
ENTRYPOINT ["/entrypoint.sh"]

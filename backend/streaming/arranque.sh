#!/bin/sh
set -eu
puerta=$(ip -o -4 route show default | awk '{print $3}')
[ -n "$puerta" ] || { echo 'No hay ruta de salida en la red del contenedor.' >&2; exit 1; }
dns=${DNS_PERMITIDO:-1.1.1.1,9.9.9.9}
dns_nft=$(printf '%s' "$dns" | tr -s ',[:space:]' ' ' | tr -s ' ' '\n' | grep -v '^$' | paste -sd ', ')
[ -n "$dns_nft" ] || { echo 'DNS_PERMITIDO no contiene direcciones válidas.' >&2; exit 1; }
for ip in $(printf '%s' "$dns_nft" | tr ',' ' '); do
  case "$ip" in
    *[!0-9.]*) echo 'DNS_PERMITIDO solo admite direcciones IPv4.' >&2; exit 1 ;;
  esac
done
nft -f - <<REGLAS
table inet filtro {
  set bloqueados {
    type ipv4_addr
    flags interval
    elements = { 0.0.0.0/8, 10.0.0.0/8, 100.64.0.0/10, 127.0.0.0/8, 169.254.0.0/16, 172.16.0.0/12, 192.0.0.0/24, 192.0.2.0/24, 192.168.0.0/16, 198.18.0.0/15, 198.51.100.0/24, 203.0.113.0/24, 224.0.0.0/4, 240.0.0.0/4 }
  }
  set dns_permitidos {
    type ipv4_addr
    elements = { $dns_nft }
  }
  chain entrada {
    type filter hook input priority filter; policy drop;
    meta nfproto ipv6 counter drop comment "ipv6"
    iifname "lo" accept
    ct state invalid drop
    ct state established,related accept
    ip saddr $puerta tcp dport 43127 accept
    counter reject with icmpx type port-unreachable comment "entradas_ajenas"
  }
  chain salida {
    type filter hook output priority filter; policy drop;
    meta nfproto ipv6 counter drop comment "ipv6"
    oifname "lo" accept
    ct state invalid drop
    ct state established,related accept
    ip protocol icmp ip daddr != @bloqueados accept
    ip daddr @dns_permitidos udp dport 53 accept
    ip daddr @dns_permitidos tcp dport 53 accept
    ip daddr @bloqueados counter reject with icmpx type port-unreachable comment "salida_bloqueada"
    udp dport 53 counter reject with icmpx type port-unreachable comment "dns_udp_ajeno"
    tcp dport 53 counter reject with icmpx type port-unreachable comment "dns_tcp_ajeno"
    counter accept
  }
}
REGLAS
exec setpriv --reuid=node --regid=node --clear-groups --bounding-set=-all --inh-caps=-all --ambient-caps=-all sh -c 'node pasarela.js & exec node servidor.js'

#!/bin/sh
set -eu
raiz=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
imagen=tflix-motor:local
contenedor=tflix-motor
volumen=tflix-motor-tmp
entorno=${TFLIX_ENTORNO:-$raiz/backend/streaming/.env.motor}

case ${1:-arrancar} in
  arrancar)
    docker info >/dev/null 2>&1 || { echo 'Docker no está disponible.' >&2; exit 1; }
    [ -f "$entorno" ] || { echo "Falta el archivo de entorno: $entorno (copia backend/streaming/env.motor.ejemplo)" >&2; exit 1; }
    secreto=$(sed -n 's/^TFLIX_STREAM_SECRET=//p' "$entorno" | tail -n 1)
    printf '%s' "$secreto" | grep -Eq '^[a-f0-9]{64,128}$' || { echo 'TFLIX_STREAM_SECRET debe tener de 64 a 128 caracteres hexadecimales minúsculas.' >&2; exit 1; }
    trackers=$(sed -n 's/^TFLIX_STREAM_TRACKERS=//p' "$entorno" | tail -n 1)
    if [ -n "$trackers" ]; then
      invalidos=$(printf '%s' "$trackers" | tr ',' '\n' | tr -d ' ' | awk 'NF && (length($0) > 253 || $0 !~ /^[a-z0-9-]+(\.[a-z0-9-]+)+$/) { print; exit }')
      [ -z "$invalidos" ] || { echo 'TFLIX_STREAM_TRACKERS solo admite nombres DNS separados por comas.' >&2; exit 1; }
    fi
    dns=$(sed -n 's/^DNS_PERMITIDO=//p' "$entorno" | tail -n 1)
    [ -n "$dns" ] || dns=1.1.1.1,9.9.9.9
    set --
    for ip in $(printf '%s' "$dns" | tr ',' ' '); do set -- "$@" --dns "$ip"; done
    docker build -q -t "$imagen" "$raiz/backend/streaming" >/dev/null
    docker rm -f "$contenedor" >/dev/null 2>&1 || true
    docker volume rm "$volumen" >/dev/null 2>&1 || true
    docker run -d --name "$contenedor" \
      --restart unless-stopped \
      -p 127.0.0.1:43127:43127 \
      --cap-add NET_ADMIN \
      --security-opt no-new-privileges \
      --read-only \
      -v "$volumen":/tmp \
      --env-file "$entorno" \
      "$@" "$imagen" >/dev/null
    echo 'Motor de streaming aislado en marcha en 127.0.0.1:43127.'
    ;;
  parar)
    docker rm -f "$contenedor" >/dev/null 2>&1 || true
    docker volume rm "$volumen" >/dev/null 2>&1 || true
    echo 'Motor detenido y datos temporales eliminados.'
    ;;
  estado)
    docker ps -a --filter "name=^$contenedor$" --format '{{.Names}}: {{.Status}}'
    ;;
  *)
    echo "Uso: $0 [arrancar|parar|estado]" >&2
    exit 2
    ;;
esac

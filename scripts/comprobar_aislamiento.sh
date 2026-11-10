#!/bin/sh
set -eu
raiz=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
imagen=tflix-motor:local
contenedor=tflix-aislamiento
volumen=tflix-aislamiento-tmp
secreto=$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')
fallos=0

ok() { printf 'PASS %s\n' "$1"; }
mal() { printf 'FAIL %s\n' "$1"; fallos=$((fallos + 1)); }

docker info >/dev/null 2>&1 || { echo 'FAIL Docker no está disponible.' >&2; exit 1; }
if docker ps --format '{{.Names}}' | grep -qx tflix-motor; then
  echo 'FAIL Hay un motor en marcha: ejecuta antes scripts/arrancar_motor.sh parar.' >&2
  exit 1
fi

limpieza() {
  docker rm -f "$contenedor" >/dev/null 2>&1 || true
  docker volume rm "$volumen" >/dev/null 2>&1 || true
}
trap limpieza EXIT INT TERM

docker build -q -t "$imagen" "$raiz/backend/streaming" >/dev/null || { echo 'FAIL No se pudo construir la imagen.' >&2; exit 1; }
docker rm -f "$contenedor" >/dev/null 2>&1 || true
docker volume rm "$volumen" >/dev/null 2>&1 || true
docker run -d --name "$contenedor" \
  -p 127.0.0.1:43127:43127 \
  --cap-add NET_ADMIN \
  --security-opt no-new-privileges \
  --read-only \
  -v "$volumen":/tmp \
  --dns 1.1.1.1 --dns 9.9.9.9 \
  -e TFLIX_STREAM_SECRET="$secreto" \
  -e TFLIX_STREAM_TRACKERS= \
  -e DNS_PERMITIDO=1.1.1.1,9.9.9.9 \
  "$imagen" >/dev/null

puerta=$(docker exec "$contenedor" ip -o -4 route show default | awk '{print $3}')

sonda() {
  docker exec "$contenedor" node --input-type=commonjs -e '
    const n = require("node:net")
    const s = n.connect({ host: process.argv[1], port: Number(process.argv[2]) })
    const t = setTimeout(() => { console.log("timeout"); process.exit(3) }, 4000)
    s.on("connect", () => { clearTimeout(t); console.log("conectado"); process.exit(0) })
    s.on("error", () => { clearTimeout(t); console.log("bloqueado"); process.exit(1) })
  ' "$1" "$2"
}

contador() {
  docker exec "$contenedor" nft list chain inet filtro "$1" 2>/dev/null | grep -F "$2" | sed -n 's/.*counter packets \([0-9]\+\).*/\1/p' | head -n 1 | grep . || echo 0
}

codigo=''
for _ in $(seq 1 30); do
  codigo=$(curl -s -o /dev/null -w '%{http_code}' --max-time 2 -H "Authorization: Bearer $secreto" http://127.0.0.1:43127/sesiones || true)
  [ "$codigo" = 404 ] && break
  sleep 1
done
[ "$codigo" = 404 ] && ok 'el canal con el motor responde con el secreto' || mal 'el canal con el motor no responde'

sin_secreto=$(curl -s -o /dev/null -w '%{http_code}' --max-time 2 http://127.0.0.1:43127/sesiones || true)
[ "$sin_secreto" = 401 ] && ok 'el canal rechaza peticiones sin el secreto' || mal 'el canal acepta peticiones sin el secreto'

antes=$(contador salida 'comment "salida_bloqueada"')
resultado=$(sonda "$puerta" 80 || true)
despues=$(contador salida 'comment "salida_bloqueada"')
[ "$resultado" != conectado ] && [ "$despues" -gt "$antes" ] && ok 'el motor no puede conectar con la pasarela de red interna' || mal 'el motor alcanzó la red interna'

antes=$(contador salida 'comment "salida_bloqueada"')
resultado=$(sonda 169.254.169.254 80 || true)
despues=$(contador salida 'comment "salida_bloqueada"')
[ "$resultado" != conectado ] && [ "$despues" -gt "$antes" ] && ok 'el motor no puede conectar con direcciones de enlace local' || mal 'el motor alcanzó una dirección de enlace local'

antes=$(contador salida 'comment "salida_bloqueada"')
resultado=$(sonda 10.255.255.254 80 || true)
despues=$(contador salida 'comment "salida_bloqueada"')
[ "$resultado" != conectado ] && [ "$despues" -gt "$antes" ] && ok 'el motor no puede conectar con redes privadas' || mal 'el motor alcanzó una red privada'

antes=$(contador salida 'comment "dns_tcp_ajeno"')
resultado=$(sonda 8.8.4.4 53 || true)
despues=$(contador salida 'comment "dns_tcp_ajeno"')
[ "$resultado" != conectado ] && [ "$despues" -gt "$antes" ] && ok 'el DNS solo se permite a los resolutores elegidos' || mal 'el motor consultó un DNS no autorizado'

antes=$(contador salida 'comment "ipv6"')
resultado=$(sonda 2606:4700:4700::1111 443 || true)
despues=$(contador salida 'comment "ipv6"')
[ "$resultado" != conectado ] && ok 'el tráfico IPv6 está bloqueado' || mal 'el motor conectó por IPv6'

resultado=$(sonda 127.0.0.1 43127 || true)
[ "$resultado" = conectado ] && ok 'el motor escucha en su propio bucle local' || mal 'el motor no escucha en su bucle local'

resultado=$(sonda 1.1.1.1 443 || true)
if [ "$resultado" = conectado ]; then
  ok 'la salida hacia direcciones públicas está permitida'
else
  echo 'AVISO no se pudo comprobar la salida a una dirección pública (¿sin red?)'
fi

if docker exec "$contenedor" node --input-type=commonjs -e '
  const d = require("node:dns")
  const intentar = n => d.resolve4("one.one.one.one", (e, a) => { if (!e && a.length) process.exit(0); if (n > 0) return setImmediate(() => intentar(n - 1)); process.exit(1) })
  intentar(3)
'; then
  ok 'la resolución DNS funciona con los resolutores permitidos'
else
  echo 'AVISO no se pudo comprobar la resolución DNS (¿sin red?)'
fi

antes=$(contador entrada 'comment "entradas_ajenas"')
ip_contenedor=$(docker inspect -f '{{(index .NetworkSettings.Networks "bridge").IPAddress}}' "$contenedor")
docker run --rm --network bridge --entrypoint node "$imagen" --input-type=commonjs -e '
  const n = require("node:net")
  const s = n.connect({ host: process.argv[1], port: 43127 })
  const t = setTimeout(() => process.exit(3), 4000)
  s.on("connect", () => { clearTimeout(t); process.exit(0) })
  s.on("error", () => { clearTimeout(t); process.exit(1) })
' "$ip_contenedor" >/dev/null 2>&1 || true
despues=$(contador entrada 'comment "entradas_ajenas"')
[ "$despues" -gt "$antes" ] && ok 'las conexiones entrantes desde otros contenedores se rechazan' || mal 'un contenedor ajeno conectó con el motor'

caps=$(docker exec "$contenedor" grep CapEff /proc/1/status | tr -d '[:space:]')
[ "$caps" = 'CapEff:0000000000000000' ] && ok 'el motor se ejecuta sin privilegios' || mal "el motor conserva privilegios ($caps)"

docker ps -q -f "name=^$contenedor$" | grep -q . && ok 'el motor sigue en marcha tras las pruebas' || mal 'el motor se detuvo durante las pruebas'

[ "$fallos" -eq 0 ] && echo 'Aislamiento verificado.' || { echo "Se detectaron $fallos fallos." >&2; exit 1; }

# Motor de streaming aislado en Docker

**Qué:** el motor WebTorrent se ejecuta dentro de un contenedor Docker con namespace de red propio y reglas nftables: salida denegada por defecto, bloqueo de redes privadas, loopback ajeno, enlace local, multicast, reservadas y todo IPv6; DNS solo a resolutores elegidos; entradas solo desde la pasarela del host; privilegios caídos y sistema de archivos de solo lectura con /tmp en volumen.

**Por qué:** la API de WebTorrent no permite filtrar el destino real de trackers y pares (DNS rebinding, pares internos), así que la frontera debe imponerla el sistema operativo, no la aplicación. El canal con Laravel pasa por una pasarela TCP propia: el motor solo acepta conexiones desde la IP de la pasarela del host, no comparte el loopback con otros procesos.

**Dónde:** `backend/streaming/Dockerfile`, `arranque.sh` (reglas), `pasarela.js`; arranque en `scripts/arrancar_motor.sh` y verificación con 13 pruebas en `scripts/comprobar_aislamiento.sh`.

# Proxy de streaming local

`stream_proxy.py` sirve un único origen HTTP local configurado explícitamente al arrancar. No descarga torrents ni está conectado todavía a un motor torrent; esa integración queda pendiente.

```sh
python3 stream_proxy.py --origen 'http://127.0.0.1:9000/video' --puerto 8765 --espera 10
```

El cliente reproduce `http://127.0.0.1:8765/stream`. El origen admite únicamente una IP literal IPv4 de loopback, sin credenciales ni fragmentos; se permiten ruta y consulta fijas de configuración. No se aceptan destinos ni rutas proporcionados por el cliente. No se siguen redirecciones. Por defecto escucha en `127.0.0.1`; `--host` permite elegir otra dirección, que podría exponer el servicio a terceros. No hay autenticación ni cifrado.

GET y HEAD reenvían un único Range de bytes, incluidos rangos abiertos y sufijos. Rangos malformados o múltiples reciben 400; el origen decide si un rango válido se satisface o devuelve 416. Se transmiten los estados 200, 206 y 416 y las cabeceras Content-Range, Content-Length, Accept-Ranges y Content-Type proporcionadas por el origen. Otros estados, incluidas redirecciones, se traducen a 502. Un fallo de conexión o protocolo antes de las cabeceras produce 502 y un tiempo de espera agotado, 504. Una interrupción posterior cierra la conexión: el cliente puede detectar un cuerpo incompleto si el origen proporcionó Content-Length y reconectar solicitando otro rango.

El cuerpo se copia progresivamente por bloques, sin guardarlo entero. `--espera` limita la inactividad de las operaciones de socket tanto con origen como con cliente, no la duración total de la reproducción. Las conexiones se cierran al finalizar cada respuesta. El proxy no registra solicitudes ni parámetros.

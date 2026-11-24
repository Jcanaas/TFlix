# Arranque rápido de TFlix

Desde la raíz del proyecto:

```sh
# El lanzador prepara de forma privada el secreto compartido y sincroniza trackers.
scripts/arrancar_tflix.sh arrancar
```

La preparación requiere que exista `backend/.env`. No imprime secretos ni
versiona los archivos locales; limita sus permisos al propietario. El lanzador
limpia también la caché de configuración de Laravel antes de iniciar.

El lanzador coordina los servicios de desarrollo:

- Laravel en `http://127.0.0.1:8000` y, por defecto, también en la red local (`http://<IP de este equipo>:8000`; el lanzador muestra la dirección al arrancar).
- Vite en el puerto `5173`, solo cuando la app no está abierta a la red (ver «Red local»).
- PostgreSQL en `127.0.0.1:5432` cuando `DB_CONNECTION=pgsql`.
- Motor de streaming aislado en `127.0.0.1:43127`.

Comandos disponibles:

```sh
scripts/arrancar_tflix.sh estado
scripts/arrancar_tflix.sh reiniciar
scripts/arrancar_tflix.sh parar
```

Requisitos previos:

- `backend/.env` configurado.
- `TFLIX_STREAM_TRACKER_URLS` en `backend/.env` con URLs announce de confianza, separadas por comas y sin passkeys. El lanzador sincroniza los hosts permitidos del motor al arrancar.
- `DB_PASSWORD` configurado si `DB_CONNECTION=pgsql` (se conserva en el volumen Docker `tflix-db-data`).
- Dependencias PHP instaladas en `backend/vendor`.
- Dependencias JavaScript instaladas en `backend/node_modules`.
- El lanzador prepara `backend/streaming/.env.motor` a partir del entorno de Laravel.
- Node.js instalado; el binario puede indicarse con `NODE_BINARY` en `backend/.env`.

Los logs temporales se guardan en `.tflix-run/`, que no se versiona. Se pueden cambiar
los puertos con `TFLIX_LARAVEL_PORT` y `TFLIX_VITE_PORT`.

## Red local

Por defecto la app se abre a la red local (`0.0.0.0`) para verla desde el móvil, la tele u otro equipo: abre
la dirección «(red local)» que muestra `arrancar` o `estado`. Para dejarla solo en este equipo:

```sh
TFLIX_HOST=127.0.0.1 scripts/arrancar_tflix.sh reiniciar
```

Qué cambia al abrirla a la red, y por qué:

- **Recursos compilados, sin Vite:** el servidor de Vite se anuncia como `localhost`, que otros dispositivos no alcanzan.
  El lanzador ejecuta `npm run build` y borra `backend/public/hot`. Tras cambiar el código hay que `reiniciar` (o usar
  `TFLIX_HOST=127.0.0.1`, que sí arranca Vite con recarga en caliente).
- **Depuración apagada:** con `APP_DEBUG=true` cualquiera de la red vería rutas, código y variables en los errores. El
  lanzador arranca el servidor con `APP_DEBUG=false` (sin tocar `backend/.env`) y sin el receptor de registros de Boost.
- **Sigue cerrado hacia fuera:** el motor de streaming (`127.0.0.1:43127`), PostgreSQL y Vite no escuchan en la red; solo Laravel.
- **Sin contraseña:** cualquiera que alcance el puerto puede usar la app, crear cuentas de la Comunidad y abrir reproducciones.
  Úsalo solo en redes de confianza (no en wifi de invitados ni públicas) y no lo expongas a internet.
- **Cortafuegos:** si el equipo tiene uno activo, hay que abrir el puerto a la red local (el lanzador no toca la configuración
  del sistema). Por ejemplo con ufw: `sudo ufw allow from 192.168.1.0/24 to any port 8000 proto tcp` (cambia la red por la tuya).
- Solo HTTP: no pongas contraseñas que uses en otros sitios en las cuentas de la Comunidad.

## Copias de seguridad

```sh
python3 scripts/copia_seguridad.py copiar                 # crea copias/tflix-copia-AAAAMMDD-HHMMSS.tar.gz y conserva las 7 últimas
python3 scripts/copia_seguridad.py verificar copias/<archivo>
python3 scripts/copia_seguridad.py restaurar copias/<archivo> --en /ruta/nueva   # ensayo aislado
```

- Guarda la base de datos (SQLite con la copia segura de SQLite; PostgreSQL con `pg_dump` dentro del contenedor `tflix-db`) y las imágenes de perfil (`backend/storage/app/private/perfiles`), con huellas SHA-256 en un manifiesto.
- Las copias contienen datos personales: se crean solo legibles por tu usuario y `copias/` no se versiona. Guárdalas también fuera de este equipo si te importan.
- `restaurar` nunca toca la instalación en marcha: deja base e imágenes en un directorio nuevo y comprueba que la base se lee (en PostgreSQL, la prueba en una base temporal que borra al terminar). Para recuperar de verdad, para TFlix y copia a mano `base/` e `imagenes/` desde ese directorio a su sitio.
- Programarla es opcional y no se instala sola. Por ejemplo, con `crontab -e`: `0 3 * * * python3 /ruta/a/TFlix/scripts/copia_seguridad.py copiar >> /ruta/a/TFlix/.tflix-run/copia.log 2>&1`.

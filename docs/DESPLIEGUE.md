# Despliegue de TFlix en un servidor

Pensado para un servidor **Debian 12** con dominio propio (por defecto `tflix.es`). El despliegue lo lanzas tú desde tu equipo y se puede repetir para actualizar.

## Antes de empezar

1. **El DNS** del dominio (y, si quieres, `www`) apunta a la IP del servidor. El script lo comprueba y para si no coincide.
2. **Acceso SSH como root** (o un usuario con `sudo`; el instalador necesita ser root). Mejor con clave: ver «Seguridad».
3. **Tu `backend/.env` local** con las claves de servicios (`TMDB_API_KEY`, `OPENSUBTITLES_*`) y `TFLIX_SUPERADMIN_EMAIL`. Viajan por SSH cifrado al servidor, solo rellenan lo que esté vacío allí y no se versionan ni se muestran.

## Lanzarlo

```sh
CERTBOT_EMAIL=tu@correo scripts/desplegar/desplegar.sh root@IP_DEL_SERVIDOR
```

SSH te pedirá la contraseña una sola vez (o usará tu clave). La contraseña **no pasa por los scripts**. Sin certificado (para probar antes de que el DNS esté listo): añade `--sin-certificado`. Otras variables: `TFLIX_DOMINIO`, `TFLIX_DESTINO` (por defecto `/var/www/tflix`), `TFLIX_PHP` (por defecto 8.5; si no existe usa 8.4) y `TFLIX_IP_PUBLICA` si el servidor está detrás de NAT.

## Qué hace

- Sube el código con `rsync` (sin `.env`, base de datos, imágenes, `vendor`, `node_modules` ni historial git).
- Instala nginx, PHP-FPM (repositorio de Ondřej Surý), Node 22 (NodeSource), Composer (con comprobación de firma), Docker, certbot, ufw y fail2ban.
- Crea el `.env` de producción: `APP_ENV=production`, `APP_DEBUG=false`, cookies seguras, SQLite, sesiones y caché en la base de datos, `APP_KEY` y secreto del motor generados una vez.
- Instala dependencias, compila la interfaz, hace **copia de seguridad antes de migrar** y migra.
- Configura PHP-FPM con un pool propio y nginx: HTTP para la validación del certificado, después **HTTPS** (Let's Encrypt, renovación automática con recarga de nginx), HSTS, redirección de `www` y de HTTP, archivos ocultos bloqueados y el vídeo sin búferes.
- Arranca el **motor de streaming** en Docker, aislado y solo accesible desde el propio servidor.
- Cortafuegos (SSH, 80 y 443), fail2ban y **copia diaria** a las 03:00 en `/var/backups/tflix` (7 últimas).

## Después

1. Abre `https://tflix.es`, **regístrate con el correo de `TFLIX_SUPERADMIN_EMAIL`**: esa cuenta es el superadmin.
2. Copia las copias de `/var/backups/tflix` **fuera del servidor** de vez en cuando; si se pierde el servidor se pierden con él.
3. Actualizar: vuelve a lanzar el mismo comando. Restaurar una copia: `python3 scripts/copia_seguridad.py restaurar ARCHIVO --en /ruta/nueva` (ensayo aislado) y copiar `base/` e `imagenes/` a su sitio con la web parada.

## Llevar tus datos al servidor

Tu base local (cuentas, reseñas, listas, avisos…) y las fotos y banners de perfil se pueden pasar al servidor **después de desplegar**:

```sh
scripts/desplegar/migrar_datos.sh root@IP_DEL_SERVIDOR --excluir example@example.com
```

- Prepara en tu equipo un paquete con una copia coherente de la base (sin sesiones, caché ni colas) y solo las imágenes que siguen en uso. `--excluir` quita cuentas (y todo lo suyo) **del paquete**, nunca de tu base local: úsalo para las cuentas de prueba.
- Te enseña qué cuentas viajan y pide confirmación: **reemplaza la base del servidor**, de la que antes se guarda una copia en `/var/backups/tflix`.
- En el servidor verifica las huellas del paquete, pone la web en mantenimiento, sustituye base e imágenes, aplica migraciones pendientes y limpia cachés. Las sesiones se cierran: hay que volver a entrar.
- Contiene datos personales de todas las cuentas (correos, contraseñas cifradas, fotos): viaja solo por SSH y el paquete se borra del servidor al terminar.

## Seguridad

- **Cambia la contraseña de root** si la has compartido en algún sitio, y pasa a clave SSH:
  `ssh-copy-id root@IP`, comprueba que entras sin contraseña y entonces pon `PermitRootLogin prohibit-password` y `PasswordAuthentication no` en `/etc/ssh/sshd_config` y `systemctl reload ssh`.
- Los logs están en `/var/log/nginx/`, `/var/log/php-tflix.log` y `/var/log/tflix-copia.log`; la aplicación, en `backend/storage/logs/`.

## Si algo falla

| Síntoma | Qué mirar |
| --- | --- |
| «resuelve a … y este servidor es …» | El DNS aún no apunta aquí, o el servidor está tras NAT (`TFLIX_IP_PUBLICA`). |
| No hay PHP | El script usa 8.5 o, si no existe, 8.4 (el proyecto necesita 8.4.1 o superior). Si ninguna está en los repositorios del servidor, hay que instalarla a mano. |
| 502 | `systemctl status php8.5-fpm` y `/var/log/php-tflix.log`. |
| No se reproduce vídeo | `docker ps` (debe estar `tflix-motor`) y `docker logs tflix-motor`. |
| El certificado no se emite | Puertos 80 y 443 abiertos y el DNS correcto; límites de Let's Encrypt si se repite mucho. |

## Límites

SQLite sirve a un solo servidor (para varios, PostgreSQL). Las salas y los avisos funcionan con la caché y el sondeo actuales. Restablecer contraseñas sigue pendiente (necesita servicio de correo). Este kit **no se ha podido probar contra un servidor real**: la primera vez, hazlo con calma y con un snapshot del servidor si tu proveedor lo permite.

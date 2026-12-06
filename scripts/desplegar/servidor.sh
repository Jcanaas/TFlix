#!/usr/bin/env bash
# Instala o actualiza TFlix en ESTE servidor (Debian 12, como root). Lo lanza desplegar.sh por SSH; se puede repetir sin miedo.
# Variables: TFLIX_DOMINIO (tflix.es) · TFLIX_DESTINO (/var/www/tflix) · TFLIX_CERTIFICADO (1/0) · CERTBOT_EMAIL (con certificado)
#            TFLIX_PHP (8.5) · TFLIX_FORZAR=1 para continuar en un sistema que no sea Debian 12.
set -euo pipefail

dominio=${TFLIX_DOMINIO:-tflix.es}
ruta=${TFLIX_DESTINO:-/var/www/tflix}
certificado=${TFLIX_CERTIFICADO:-1}
php_ver=${TFLIX_PHP:-8.5}
sock=/run/php/tflix.sock
kit="$ruta/scripts/desplegar"
claves=/root/.tflix-claves.env
export DEBIAN_FRONTEND=noninteractive COMPOSER_ALLOW_SUPERUSER=1

paso() { printf '\n\033[1m==> %s\033[0m\n' "$*"; }
falla() { printf '\n\033[31mERROR: %s\033[0m\n' "$*" >&2; exit 1; }
renderizar() {   # renderizar plantilla destino [dominios]
  sed -e "s|{{DOMINIO}}|$dominio|g" -e "s|{{DOMINIOS}}|${3:-$dominio}|g" -e "s|{{RUTA}}|$ruta|g" -e "s|{{PHP_SOCK}}|$sock|g" "$1" > "$2"
}
env_poner() { python3 "$kit/poner_env.py" "$ruta/backend/.env" "$@"; }

[ "$(id -u)" = 0 ] || falla "Hay que ejecutarlo como root."
[ -d "$ruta/backend" ] || falla "No encuentro $ruta/backend: sube primero el código (scripts/desplegar/desplegar.sh)."
. /etc/os-release
if [ "${ID:-}" != debian ] || [ "${VERSION_ID:-}" != 12 ]; then
  [ "${TFLIX_FORZAR:-0}" = 1 ] || falla "Pensado para Debian 12 (este es ${PRETTY_NAME:-desconocido}). TFLIX_FORZAR=1 para intentarlo igualmente."
fi
if [ "$certificado" = 1 ]; then [ -n "${CERTBOT_EMAIL:-}" ] || falla "Falta CERTBOT_EMAIL (aviso de caducidad de Let's Encrypt)."; fi

# ── 1. Dominio ────────────────────────────────────────────────────────────────
paso "Comprobando que $dominio apunta a este servidor"
ip_servidor=${TFLIX_IP_PUBLICA:-$(ip -4 route get 1.1.1.1 | sed -n 's/.* src \([0-9.]*\).*/\1/p' | head -n 1)}   # TFLIX_IP_PUBLICA si el servidor está detrás de NAT
apt-get update -qq && apt-get install -y -qq dnsutils >/dev/null
resuelve() { dig +short A "$1" @1.1.1.1 | tail -n 1; }
dominios=$dominio
if [ "$(resuelve "$dominio")" != "$ip_servidor" ]; then
  [ "$certificado" = 0 ] || falla "$dominio resuelve a '$(resuelve "$dominio")' y este servidor es $ip_servidor. Corrige el DNS o usa --sin-certificado."
fi
[ "$(resuelve "www.$dominio")" = "$ip_servidor" ] && dominios="$dominio www.$dominio"
echo "Dominios: $dominios"

# ── 2. Paquetes ───────────────────────────────────────────────────────────────
paso "Instalando paquetes del sistema"
apt-get install -y -qq ca-certificates curl gnupg git rsync unzip sqlite3 nginx certbot ufw fail2ban cron docker.io python3 >/dev/null

# Ojo: con «set -o pipefail», una tubería que termina en grep con la opción -q falla a veces aunque encuentre lo buscado (grep cierra la tubería y el otro programa recibe SIGPIPE).
# Por eso aquí se lee toda la salida con awk.
paquete_existe() { local candidato; candidato=$(apt-cache policy "$1" 2>/dev/null | awk '/Candidate:/ {print $2}'); [ -n "$candidato" ] && [ "$candidato" != "(none)" ]; }
tiene_php() { paquete_existe "php$1-fpm"; }
if ! tiene_php "$php_ver" && ! tiene_php 8.4; then
  paso "Añadiendo el repositorio de PHP de Ondřej Surý"
  curl -fsSL https://packages.sury.org/php/apt.gpg -o /usr/share/keyrings/deb.sury.org-php.gpg
  echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ $VERSION_CODENAME main" > /etc/apt/sources.list.d/php-sury.list
  apt-get update -qq
fi
# El proyecto pide PHP 8.4.1 o superior (alguna dependencia lo exige): se usa la versión pedida o, si no existe, la más nueva disponible.
elegida=""
for candidata in "$php_ver" 8.5 8.4; do if tiene_php "$candidata"; then elegida=$candidata; break; fi; done
[ -n "$elegida" ] || falla "No hay PHP 8.4 ni 8.5 en los repositorios de este servidor (el proyecto necesita 8.4.1 o superior)."
[ "$elegida" = "$php_ver" ] || echo "PHP $php_ver no está disponible: se usará PHP $elegida."
php_ver=$elegida
paso "Instalando PHP $php_ver"
paquetes_php=()
for extension in fpm cli sqlite3 mbstring xml curl zip; do
  paquete_existe "php$php_ver-$extension" || falla "Falta el paquete php$php_ver-$extension en los repositorios."
  paquetes_php+=("php$php_ver-$extension")
done
# OPcache es un paquete aparte hasta PHP 8.4; desde la 8.5 viene dentro del núcleo.
if paquete_existe "php$php_ver-opcache"; then paquetes_php+=("php$php_ver-opcache"); else echo "OPcache ya viene incluido en PHP $php_ver."; fi
apt-get install -y -qq "${paquetes_php[@]}" >/dev/null
# El servidor puede traer otro PHP por defecto; composer y artisan deben usar el elegido.
update-alternatives --set php "/usr/bin/php$php_ver" >/dev/null

node_mayor=$(node -p 'process.versions.node.split(".")[0]' 2>/dev/null || echo 0)
if [ "$node_mayor" -lt 20 ]; then
  paso "Instalando Node.js 22 (NodeSource)"
  curl -fsSL https://deb.nodesource.com/setup_22.x | bash - >/dev/null
  apt-get install -y -qq nodejs >/dev/null
fi

if ! command -v composer >/dev/null; then
  paso "Instalando Composer (con comprobación de firma)"
  esperado=$(curl -fsSL https://composer.github.io/installer.sig)
  curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
  [ "$(php -r "echo hash_file('sha384','/tmp/composer-setup.php');")" = "$esperado" ] || falla "La firma del instalador de Composer no coincide."
  php /tmp/composer-setup.php --quiet --install-dir=/usr/local/bin --filename=composer
  rm -f /tmp/composer-setup.php
fi

# ── 3. Configuración de la aplicación (.env) ──────────────────────────────────
cd "$ruta/backend"
mkdir -p storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache database /var/backups/tflix /var/www/certbot
if [ ! -f .env ]; then
  paso "Creando backend/.env de producción"
  cp .env.example .env
fi
env_poner APP_ENV production
env_poner APP_DEBUG false
env_poner APP_URL "https://$dominio"
env_poner LOG_LEVEL warning
env_poner DB_CONNECTION sqlite
env_poner SESSION_DRIVER database
env_poner CACHE_STORE database
env_poner SESSION_SECURE_COOKIE true
env_poner SESSION_SAME_SITE lax
env_poner TFLIX_STREAM_SECRET "$(python3 -c 'import secrets; print(secrets.token_hex(32))')" --solo-si-vacia
if [ -f "$claves" ]; then   # claves de servicios que manda desplegar.sh desde tu .env local (solo rellena las que estén vacías)
  python3 "$kit/poner_env.py" .env --importar "$claves" TMDB_API_KEY OPENSUBTITLES_API_KEY OPENSUBTITLES_USERNAME OPENSUBTITLES_PASSWORD TFLIX_SUPERADMIN_EMAIL TFLIX_STREAM_TRACKER_URLS YOUTUBE_API_KEY NVIDIA_NIM_API_KEY NVIDIA_NIM_MODELO
fi
touch database/database.sqlite

# ── 4. Dependencias y compilación ─────────────────────────────────────────────
paso "Instalando dependencias de PHP"
php artisan config:clear --quiet 2>/dev/null || true   # sin la caché de la versión anterior
composer install --no-dev --optimize-autoloader --no-interaction
grep -q '^APP_KEY=.\+' .env || php artisan key:generate --force --quiet

if [ -s database/database.sqlite ]; then
  paso "Copia de seguridad antes de migrar"
  (cd "$ruta" && python3 scripts/copia_seguridad.py copiar --destino /var/backups/tflix)
fi

paso "Compilando la interfaz"
npm ci --no-audit --no-fund --silent
npm run build --silent
npm prune --omit=dev --no-audit --no-fund --silent  # conserva undici, que usa streaming/search.mjs en tiempo de ejecución

paso "Migrando la base de datos y preparando cachés"
php artisan migrate --force
php artisan config:cache --quiet && php artisan view:cache --quiet && php artisan event:cache --quiet
chown -R www-data:www-data storage bootstrap/cache database /var/backups/tflix
chown root:www-data .env && chmod 640 .env
chmod -R u+rwX,g+rX storage bootstrap/cache

# ── 5. PHP-FPM y nginx ────────────────────────────────────────────────────────
paso "Configurando PHP-FPM"
[ -f "/etc/php/$php_ver/fpm/pool.d/www.conf" ] && mv "/etc/php/$php_ver/fpm/pool.d/www.conf" "/etc/php/$php_ver/fpm/pool.d/www.conf.desactivado"
renderizar "$kit/php-fpm-tflix.conf.plantilla" "/etc/php/$php_ver/fpm/pool.d/tflix.conf"
systemctl enable --now "php$php_ver-fpm" >/dev/null 2>&1
systemctl restart "php$php_ver-fpm"

# Si Caddy ya sirve otras webs en este servidor, no se le quita el 80/443: TFlix va detrás de él.
usa_caddy=$(ss -ltnpH "sport = :443" 2>/dev/null | awk '/"caddy"/{print "si"; exit}')
if [ "${usa_caddy:-}" = si ]; then
  paso "Caddy ya usa el 80/443: TFlix irá detrás de Caddy (HTTPS automático)"
  renderizar "$kit/nginx-aplicacion.conf.plantilla" /etc/nginx/snippets/tflix-aplicacion.conf
  renderizar "$kit/nginx-interno.conf.plantilla" /etc/nginx/sites-available/tflix "$dominios"
  ln -sf /etc/nginx/sites-available/tflix /etc/nginx/sites-enabled/tflix
  rm -f /etc/nginx/sites-enabled/default
  nginx -t
  systemctl enable nginx >/dev/null 2>&1
  systemctl restart nginx
  caddyfile=/etc/caddy/Caddyfile
  cp -n "$caddyfile" "$caddyfile.bak-tflix" || true
  awk '/^# >>> tflix/{salta=1} !salta{print} /^# <<< tflix/{salta=0}' "$caddyfile" > /tmp/Caddyfile.tflix
  printf '\n' >> /tmp/Caddyfile.tflix
  renderizar "$kit/caddy-tflix.plantilla" /tmp/caddy-bloque.tflix
  cat /tmp/caddy-bloque.tflix >> /tmp/Caddyfile.tflix
  caddy validate --config /tmp/Caddyfile.tflix --adapter caddyfile >/dev/null 2>&1 || falla "El Caddyfile resultante no es válido; no se ha tocado el original."
  cat /tmp/Caddyfile.tflix > "$caddyfile"
  rm -f /tmp/Caddyfile.tflix /tmp/caddy-bloque.tflix
  systemctl reload caddy
else
  paso "Comprobando que los puertos 80 y 443 están libres para nginx"
  for puerto in 80 443; do
    ocupa=$(ss -ltnpH "sport = :$puerto" 2>/dev/null | grep -v '"nginx"' || true)
    [ -z "$ocupa" ] || falla "El puerto $puerto lo usa otro programa (apache, otro nginx…):\n$ocupa\nPara o desactiva ese servicio y vuelve a lanzar el despliegue."
  done
  paso "Configurando nginx"
  renderizar "$kit/nginx-aplicacion.conf.plantilla" /etc/nginx/snippets/tflix-aplicacion.conf
  renderizar "$kit/nginx-http.conf.plantilla" /etc/nginx/sites-available/tflix "$dominios"
  ln -sf /etc/nginx/sites-available/tflix /etc/nginx/sites-enabled/tflix
  rm -f /etc/nginx/sites-enabled/default
  nginx -t && systemctl reload nginx

  # ── 6. Certificado HTTPS ──────────────────────────────────────────────────────
  if [ "$certificado" = 1 ]; then
    if [ ! -f "/etc/letsencrypt/live/$dominio/fullchain.pem" ]; then
      paso "Pidiendo el certificado a Let's Encrypt"
      args=(); for d in $dominios; do args+=(-d "$d"); done
      certbot certonly --webroot -w /var/www/certbot "${args[@]}" --non-interactive --agree-tos -m "$CERTBOT_EMAIL" --deploy-hook "systemctl reload nginx"
    fi
    paso "Activando HTTPS"
    renderizar "$kit/nginx-https.conf.plantilla" /etc/nginx/sites-available/tflix "$dominios"
    nginx -t && systemctl reload nginx
    systemctl enable --now certbot.timer >/dev/null 2>&1 || true
  fi
fi

# ── 7. Motor de streaming (Docker, aislado) ───────────────────────────────────
paso "Motor de streaming"
systemctl enable --now docker >/dev/null 2>&1
huella=$(cd "$ruta/backend/streaming" && find . -type f -not -path './node_modules/*' -not -name '.env.motor' -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1)
mkdir -p /var/lib/tflix
if [ ! -f "$ruta/backend/streaming/.env.motor" ] || [ "$(cat /var/lib/tflix/motor.huella 2>/dev/null)" != "$huella" ] || [ -z "$(docker ps -q --filter name='^tflix-motor$')" ]; then
  (cd "$ruta" && python3 scripts/preparar_entorno_motor.py && sh scripts/arrancar_motor.sh arrancar)
  echo "$huella" > /var/lib/tflix/motor.huella
else
  echo "El motor ya está al día."
fi

# ── 8. Cortafuegos, fail2ban y copias ─────────────────────────────────────────
paso "Cortafuegos, fail2ban y copia diaria"
puerto_ssh=$(sshd -T 2>/dev/null | awk '$1=="port"{print $2}' | head -n1 || true); puerto_ssh=${puerto_ssh:-22}
ufw allow "$puerto_ssh/tcp" >/dev/null && ufw allow 80/tcp >/dev/null && ufw allow 443/tcp >/dev/null
ufw default deny incoming >/dev/null && ufw default allow outgoing >/dev/null
ufw --force enable >/dev/null
systemctl enable --now fail2ban >/dev/null 2>&1
renderizar "$kit/tflix-copia.cron.plantilla" /etc/cron.d/tflix-copia
chmod 644 /etc/cron.d/tflix-copia
touch /var/log/tflix-copia.log && chown www-data:www-data /var/log/tflix-copia.log

# ── 9. Comprobación ───────────────────────────────────────────────────────────
paso "Comprobando"
sleep 2
esquema=http; [ "$certificado" = 1 ] && esquema=https
codigo=000
for intento in 1 2 3 4 5 6 7 8; do   # Caddy tarda unos segundos en obtener el certificado
  codigo=$(curl -s -o /dev/null -w '%{http_code}' --resolve "$dominio:443:127.0.0.1" --resolve "$dominio:80:127.0.0.1" -k "$esquema://$dominio/" || true)
  [ "$codigo" = 200 ] && break; sleep 4
done
echo "Respuesta de $esquema://$dominio/ → $codigo"
echo "Motor: $(docker ps --format '{{.Names}} {{.Status}}' | grep tflix-motor || echo 'NO está en marcha')"
[ "$codigo" = 200 ] || falla "La web no responde 200; revisa /var/log/nginx/error.log y /var/log/php-tflix.log."
rm -f "$claves"   # las claves ya están en backend/.env
printf '\n\033[32mTFlix está en marcha en %s://%s\033[0m\n' "$esquema" "$dominio"

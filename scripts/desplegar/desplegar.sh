#!/usr/bin/env bash
# Despliega TFlix en un servidor Debian 12 por SSH. Lo ejecutas TÚ desde tu equipo: SSH te pedirá la contraseña (o usará tu clave);
# la contraseña nunca pasa por este script. Sube el código con rsync y lanza servidor.sh en el servidor. Se puede repetir para actualizar.
#
# Uso:  CERTBOT_EMAIL=tu@correo scripts/desplegar/desplegar.sh usuario@servidor [--sin-certificado]
# Variables: TFLIX_DOMINIO (tflix.es) · TFLIX_DESTINO (/var/www/tflix) · CERTBOT_EMAIL (obligatoria salvo --sin-certificado)
set -euo pipefail

destino_ssh=${1:-}
[ -n "$destino_ssh" ] || { sed -n '2,7p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }
certificado=1; [ "${2:-}" = --sin-certificado ] && certificado=0
dominio=${TFLIX_DOMINIO:-tflix.es}
ruta=${TFLIX_DESTINO:-/var/www/tflix}
[ "$certificado" = 0 ] || [ -n "${CERTBOT_EMAIL:-}" ] || { echo "Falta CERTBOT_EMAIL (aviso de caducidad del certificado)." >&2; exit 2; }
for orden in ssh rsync; do command -v "$orden" >/dev/null || { echo "Falta '$orden' en este equipo." >&2; exit 1; }; done

raiz=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
cd "$raiz"
if [ -n "$(git status --porcelain 2>/dev/null)" ]; then echo "Aviso: hay cambios sin commit; se subirá el árbol de trabajo tal cual."; fi

# Una sola conexión para toda la sesión: la contraseña (si la usas) se escribe una vez.
control=$(mktemp -d)
trap 'ssh -O exit -o ControlPath="$control/c" "$destino_ssh" 2>/dev/null || true; rm -rf "$control"' EXIT
opciones=(-o StrictHostKeyChecking=accept-new -o ControlMaster=auto -o ControlPath="$control/c" -o ControlPersist=10m)
[ -z "${TFLIX_SSH_CLAVE:-}" ] || opciones+=(-i "$TFLIX_SSH_CLAVE" -o IdentitiesOnly=yes)   # clave SSH concreta (sin contraseña)
ejecutar() { ssh "${opciones[@]}" "$destino_ssh" "$@"; }

echo "==> Conectando con $destino_ssh"
ejecutar "mkdir -p '$ruta'"

echo "==> Subiendo el código a $destino_ssh:$ruta"
rsync -az --delete --human-readable -e "ssh ${opciones[*]}" \
  --exclude='/.git/' --exclude='/.claude/' --exclude='/.tflix-run/' --exclude='/copias/' --exclude='/docs/' \
  --exclude='/backend/.env' --exclude='/backend/vendor/' --exclude='/backend/node_modules/' --exclude='/backend/storage/' \
  --exclude='/backend/database/*.sqlite*' --exclude='/backend/public/build/' --exclude='/backend/public/hot' --exclude='/backend/tests/' \
  --exclude='/backend/streaming/node_modules/' --exclude='/backend/streaming/.env.motor' \
  --exclude='__pycache__/' --exclude='*.pyc' \
  ./ "$destino_ssh:$ruta/"

# Claves de servicios (TMDB, OpenSubtitles…) y correo del superadmin: salen de tu backend/.env local por el canal SSH cifrado y
# solo rellenan lo que esté vacío en el servidor. Nada de esto se versiona ni se imprime.
if [ -f backend/.env ]; then
  grep -E '^(TMDB_API_KEY|OPENSUBTITLES_API_KEY|OPENSUBTITLES_USERNAME|OPENSUBTITLES_PASSWORD|TFLIX_SUPERADMIN_EMAIL|TFLIX_STREAM_TRACKER_URLS|YOUTUBE_API_KEY|NVIDIA_NIM_API_KEY|NVIDIA_NIM_MODELO)=.' backend/.env \
    | ejecutar "umask 077; cat > /root/.tflix-claves.env" || true
else
  echo "Aviso: no hay backend/.env local; tendrás que poner TMDB_API_KEY y demás en el .env del servidor."
fi

echo "==> Instalando en el servidor"
variables=$(printf 'TFLIX_DOMINIO=%q TFLIX_DESTINO=%q TFLIX_CERTIFICADO=%q CERTBOT_EMAIL=%q' "$dominio" "$ruta" "$certificado" "${CERTBOT_EMAIL:-}")
ssh -t "${opciones[@]}" "$destino_ssh" "$variables bash '$ruta/scripts/desplegar/servidor.sh'"

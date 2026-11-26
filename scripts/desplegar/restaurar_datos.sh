#!/usr/bin/env bash
# Se ejecuta EN EL SERVIDOR (como root): sustituye la base y las imágenes por las de un paquete de preparar_datos.py.
# Antes guarda una copia de lo que hubiera. Uso: restaurar_datos.sh /ruta/paquete.tar.gz
set -euo pipefail
paquete=${1:?"Uso: $0 paquete.tar.gz"}
ruta=${TFLIX_DESTINO:-/var/www/tflix}
backend="$ruta/backend"
[ "$(id -u)" = 0 ] || { echo "Hay que ejecutarlo como root." >&2; exit 1; }
[ -f "$backend/.env" ] || { echo "Primero hay que desplegar TFlix (no existe $backend/.env)." >&2; exit 1; }
paso() { printf '\n\033[1m==> %s\033[0m\n' "$*"; }

trabajo=$(mktemp -d); trap 'rm -rf "$trabajo"' EXIT
paso "Comprobando el paquete"
tar -xzf "$paquete" -C "$trabajo" --no-same-owner
python3 - "$trabajo/datos" <<'PY'
import hashlib, json, sqlite3, sys
from pathlib import Path
d = Path(sys.argv[1]); m = json.loads((d / "manifiesto.json").read_text())
esperados = set(m["ficheros"]); presentes = {str(p.relative_to(d)) for p in d.rglob("*") if p.is_file() and p.name != "manifiesto.json"}
assert esperados == presentes, "los ficheros del paquete no coinciden con su manifiesto"
for nombre, huella in m["ficheros"].items():
    assert ".." not in Path(nombre).parts, nombre
    assert hashlib.sha256((d / nombre).read_bytes()).hexdigest() == huella, f"{nombre} está alterado"
b = sqlite3.connect(d / "database.sqlite"); assert b.execute("PRAGMA integrity_check").fetchone()[0] == "ok"
print(f"Paquete correcto: {m['usuarios']} cuentas, {m['imagenes']} imágenes.")
PY

if [ -s "$backend/database/database.sqlite" ]; then
  paso "Copia de seguridad de lo que hay ahora en el servidor"
  (cd "$ruta" && python3 scripts/copia_seguridad.py copiar --destino /var/backups/tflix)
fi

paso "Sustituyendo la base de datos y las imágenes"
cd "$backend"
php artisan down --quiet 2>/dev/null || true
trap 'php artisan up --quiet 2>/dev/null || true; rm -rf "$trabajo"' EXIT
install -o www-data -g www-data -m 640 "$trabajo/datos/database.sqlite" database/database.sqlite
rm -f database/database.sqlite-wal database/database.sqlite-shm
mkdir -p storage/app/private/perfiles
find storage/app/private/perfiles -type f -delete
if [ -d "$trabajo/datos/perfiles" ]; then cp -a "$trabajo/datos/perfiles/." storage/app/private/perfiles/; fi
chown -R www-data:www-data storage/app/private/perfiles database

paso "Aplicando migraciones pendientes y limpiando cachés"
php artisan migrate --force
php artisan cache:clear --quiet
php artisan config:cache --quiet
chown -R www-data:www-data storage bootstrap/cache database
php artisan up --quiet
trap 'rm -rf "$trabajo"' EXIT
printf '\n\033[32mDatos restaurados. Las sesiones anteriores se han cerrado: vuelve a iniciar sesión.\033[0m\n'

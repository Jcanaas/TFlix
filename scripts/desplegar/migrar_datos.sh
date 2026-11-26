#!/usr/bin/env bash
# Lleva tus datos locales (cuentas, reseñas, listas, imágenes de perfil…) al servidor. Lo ejecutas TÚ: SSH te pide la contraseña (o usa tu clave).
# REEMPLAZA la base de datos del servidor (guarda antes una copia). Hay que haber desplegado antes con desplegar.sh.
#
# Uso:  scripts/desplegar/migrar_datos.sh usuario@servidor [--excluir correo1,correo2] [--si]
#   --excluir  cuentas que NO deben viajar (p. ej. las de prueba); se borran con todo lo suyo en el paquete, no en tu base local.
#   --si       no pedir confirmación.
set -euo pipefail

destino_ssh=${1:-}
[ -n "$destino_ssh" ] || { sed -n '2,8p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }
shift
excluir=""; confirmar=1
while [ $# -gt 0 ]; do
  case $1 in
    --excluir) excluir=${2:?"--excluir necesita una lista de correos"}; shift 2 ;;
    --si) confirmar=0; shift ;;
    *) echo "Opción desconocida: $1" >&2; exit 2 ;;
  esac
done
ruta=${TFLIX_DESTINO:-/var/www/tflix}
raiz=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
for orden in ssh scp python3; do command -v "$orden" >/dev/null || { echo "Falta '$orden' en este equipo." >&2; exit 1; }; done

trabajo=$(mktemp -d)
trap 'ssh -O exit -o ControlPath="$trabajo/c" "$destino_ssh" 2>/dev/null || true; rm -rf "$trabajo"' EXIT
paquete="$trabajo/tflix-datos.tar.gz"
python3 "$raiz/scripts/desplegar/preparar_datos.py" "$paquete" ${excluir:+--excluir "$excluir"}

if [ "$confirmar" = 1 ]; then
  printf '\nEsto REEMPLAZA la base de datos de %s (se guarda una copia antes). ¿Seguir? [escribe "si"] ' "$destino_ssh"
  read -r respuesta
  [ "$respuesta" = si ] || { echo "Cancelado."; exit 1; }
fi

opciones=(-o StrictHostKeyChecking=accept-new -o ControlMaster=auto -o ControlPath="$trabajo/c" -o ControlPersist=10m)
scp "${opciones[@]}" "$paquete" "$destino_ssh:/root/tflix-datos.tar.gz"
ssh -t "${opciones[@]}" "$destino_ssh" "TFLIX_DESTINO=$(printf %q "$ruta") bash '$ruta/scripts/desplegar/restaurar_datos.sh' /root/tflix-datos.tar.gz; estado=\$?; rm -f /root/tflix-datos.tar.gz; exit \$estado"

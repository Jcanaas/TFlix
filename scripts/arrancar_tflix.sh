#!/bin/sh
set -eu

raiz=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
backend=$raiz/backend
run_dir=${TFLIX_RUN_DIR:-$raiz/.tflix-run}
laravel_pid=$run_dir/laravel.pid
vite_pid=$run_dir/vite.pid

puerto_laravel=${TFLIX_LARAVEL_PORT:-8000}
puerto_vite=${TFLIX_VITE_PORT:-5173}

pid_en_marcha() {
  [ -s "$1" ] || return 1
  pid=$(cat "$1")
  kill -0 "$pid" 2>/dev/null
}

limpiar_pid() {
  [ -f "$1" ] && rm -f "$1"
}

parar_proceso() {
  archivo=$1
  if pid_en_marcha "$archivo"; then
    pid=$(cat "$archivo")
    kill "$pid" 2>/dev/null || true
    i=0
    while kill -0 "$pid" 2>/dev/null && [ "$i" -lt 20 ]; do
      sleep 0.1
      i=$((i + 1))
    done
    kill -9 "$pid" 2>/dev/null || true
  fi
  limpiar_pid "$archivo"
}

estado() {
  if pid_en_marcha "$laravel_pid"; then
    echo "Laravel: en marcha (http://127.0.0.1:$puerto_laravel)"
  else
    echo 'Laravel: detenido'
  fi
  if pid_en_marcha "$vite_pid"; then
    echo "Vite: en marcha (http://127.0.0.1:$puerto_vite)"
  else
    echo 'Vite: detenido'
  fi
  "$raiz/scripts/arrancar_motor.sh" estado
}

arrancar() {
  [ -x "$raiz/scripts/arrancar_motor.sh" ] || chmod +x "$raiz/scripts/arrancar_motor.sh"
  [ -d "$backend/vendor" ] || { echo 'Falta backend/vendor: ejecuta composer install en backend.' >&2; exit 1; }
  [ -d "$backend/node_modules" ] || { echo 'Falta backend/node_modules: ejecuta npm install en backend.' >&2; exit 1; }
  [ -f "$backend/.env" ] || { echo 'Falta backend/.env: copia backend/.env.example y configura el entorno.' >&2; exit 1; }

  if pid_en_marcha "$laravel_pid" || pid_en_marcha "$vite_pid"; then
    echo 'TFlix ya está parcialmente en marcha; consulta el estado antes de arrancar.' >&2
    estado
    exit 1
  fi

  mkdir -p "$run_dir"
  "$raiz/scripts/arrancar_motor.sh" arrancar

  (
    cd "$backend"
    exec php artisan serve --host=127.0.0.1 --port="$puerto_laravel"
  ) >"$run_dir/laravel.log" 2>&1 &
  echo $! >"$laravel_pid"

  (
    cd "$backend"
    exec npm run dev -- --host=127.0.0.1 --port="$puerto_vite"
  ) >"$run_dir/vite.log" 2>&1 &
  echo $! >"$vite_pid"

  sleep 1
  if ! pid_en_marcha "$laravel_pid" || ! pid_en_marcha "$vite_pid"; then
    echo 'No se pudieron arrancar todos los servicios. Revisa los logs en .tflix-run/.' >&2
    parar_proceso "$laravel_pid"
    parar_proceso "$vite_pid"
    "$raiz/scripts/arrancar_motor.sh" parar >/dev/null 2>&1 || true
    exit 1
  fi

  echo "TFlix en marcha: http://127.0.0.1:$puerto_laravel"
  echo "Logs: $run_dir/laravel.log y $run_dir/vite.log"
}

parar() {
  parar_proceso "$laravel_pid"
  parar_proceso "$vite_pid"
  "$raiz/scripts/arrancar_motor.sh" parar
  rmdir "$run_dir" 2>/dev/null || true
  echo 'Servicios de TFlix detenidos.'
}

case ${1:-arrancar} in
  arrancar) arrancar ;;
  parar) parar ;;
  reiniciar) parar; arrancar ;;
  estado) estado ;;
  *)
    echo "Uso: $0 [arrancar|parar|reiniciar|estado]" >&2
    exit 2
    ;;
esac

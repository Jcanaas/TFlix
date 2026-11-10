#!/bin/sh
set -eu

raiz=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
backend=$raiz/backend
run_dir=${TFLIX_RUN_DIR:-$raiz/.tflix-run}
laravel_pid=$run_dir/laravel.pid
vite_pid=$run_dir/vite.pid

puerto_laravel=${TFLIX_LARAVEL_PORT:-8000}
puerto_vite=${TFLIX_VITE_PORT:-5173}
puerto_db=${TFLIX_DB_PORT:-5432}
db_contenedor=tflix-db
db_volumen=tflix-db-data

valor_entorno() {
  clave=$1
  sed -n "s/^$clave=//p" "$backend/.env" | tail -n 1
}

db_configurada() {
  [ "$(valor_entorno DB_CONNECTION)" = 'pgsql' ]
}

db_en_marcha() {
  docker ps --format '{{.Names}}' | grep -Fxq "$db_contenedor"
}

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
  if db_configurada; then
    if db_en_marcha; then
      echo "PostgreSQL: en marcha (127.0.0.1:$puerto_db)"
    else
      echo 'PostgreSQL: detenido'
    fi
  else
    echo 'Base de datos: SQLite local'
  fi
  "$raiz/scripts/arrancar_motor.sh" estado
}

arrancar() {
  [ -x "$raiz/scripts/arrancar_motor.sh" ] || chmod +x "$raiz/scripts/arrancar_motor.sh"
  [ -d "$backend/vendor" ] || { echo 'Falta backend/vendor: ejecuta composer install en backend.' >&2; exit 1; }
  [ -d "$backend/node_modules" ] || { echo 'Falta backend/node_modules: ejecuta npm install en backend.' >&2; exit 1; }
  [ -f "$backend/.env" ] || { echo 'Falta backend/.env: copia backend/.env.example y configura el entorno.' >&2; exit 1; }
  docker info >/dev/null 2>&1 || { echo 'Docker no está disponible.' >&2; exit 1; }

  if pid_en_marcha "$laravel_pid" || pid_en_marcha "$vite_pid"; then
    echo 'TFlix ya está parcialmente en marcha; consulta el estado antes de arrancar.' >&2
    estado
    exit 1
  fi

  mkdir -p "$run_dir"
  if db_configurada; then
    db_nombre=${TFLIX_DB_DATABASE:-$(valor_entorno DB_DATABASE)}
    db_usuario=${TFLIX_DB_USERNAME:-$(valor_entorno DB_USERNAME)}
    db_password=${TFLIX_DB_PASSWORD:-$(valor_entorno DB_PASSWORD)}
    db_nombre=${db_nombre:-tflix}
    db_usuario=${db_usuario:-tflix}
    [ -n "$db_password" ] || { echo 'Falta DB_PASSWORD en backend/.env o TFLIX_DB_PASSWORD.' >&2; exit 1; }
    docker rm -f "$db_contenedor" >/dev/null 2>&1 || true
    docker run -d --name "$db_contenedor" \
      --restart unless-stopped \
      -p "127.0.0.1:$puerto_db:5432" \
      -e POSTGRES_DB="$db_nombre" \
      -e POSTGRES_USER="$db_usuario" \
      -e POSTGRES_PASSWORD="$db_password" \
      -v "$db_volumen:/var/lib/postgresql/data" \
      postgres:16-alpine >/dev/null
    i=0
    until docker exec "$db_contenedor" pg_isready -U "$db_usuario" -d "$db_nombre" >/dev/null 2>&1; do
      i=$((i + 1))
      [ "$i" -lt 60 ] || { echo 'PostgreSQL no estuvo listo a tiempo.' >&2; exit 1; }
      sleep 1
    done
    (
      cd "$backend"
      php artisan migrate --force
    ) >"$run_dir/migraciones.log" 2>&1
  fi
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
    docker rm -f "$db_contenedor" >/dev/null 2>&1 || true
    "$raiz/scripts/arrancar_motor.sh" parar >/dev/null 2>&1 || true
    exit 1
  fi

  echo "TFlix en marcha: http://127.0.0.1:$puerto_laravel"
  echo "Logs: $run_dir/laravel.log y $run_dir/vite.log"
}

parar() {
  parar_proceso "$laravel_pid"
  parar_proceso "$vite_pid"
  docker rm -f "$db_contenedor" >/dev/null 2>&1 || true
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

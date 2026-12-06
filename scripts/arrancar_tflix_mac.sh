#!/bin/sh
set -eu

raiz=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
backend=$raiz/backend
run_dir=${TFLIX_RUN_DIR:-$raiz/.tflix-run}
laravel_pid=$run_dir/laravel.pid
vite_pid=$run_dir/vite.pid

puerto_laravel=${TFLIX_LARAVEL_PORT:-8000}
# Por defecto la app se abre a la red local (0.0.0.0). Con TFLIX_HOST=127.0.0.1 solo se ve desde este equipo y se usa Vite en caliente.
host=${TFLIX_HOST:-0.0.0.0}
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

en_red_local() {
  [ "$host" != '127.0.0.1' ] && [ "$host" != 'localhost' ]
}

# IP de este equipo en la red local (la de la ruta por defecto), para enseñar la dirección que deben abrir los demás dispositivos.
ip_local() {
  ip -4 route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p' | head -n 1
}

direcciones() {
  echo "http://127.0.0.1:$puerto_laravel"
  if en_red_local; then
    ip=$(ip_local)
    [ -n "$ip" ] && echo "http://$ip:$puerto_laravel (red local)"
  fi
}

pid_en_marcha() {
  [ -s "$1" ] || return 1
  pid=$(cat "$1")
  kill -0 "$pid" 2>/dev/null
}

limpiar_pid() {
  if [ -f "$1" ]; then
    rm -f "$1"
  fi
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
    echo "Laravel: en marcha ($(direcciones | tr '\n' ' ' | sed 's/ *$//'))"
  else
    echo 'Laravel: detenido'
  fi
  if pid_en_marcha "$vite_pid"; then
    echo "Vite: en marcha (http://127.0.0.1:$puerto_vite)"
  elif en_red_local; then
    echo 'Vite: no se usa en red local (recursos compilados)'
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
  python3 "$raiz/scripts/preparar_entorno_motor.py"
  (cd "$backend" && php artisan config:clear >/dev/null)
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
  fi
  (
    cd "$backend"
    php artisan migrate --force
  ) >"$run_dir/migraciones.log" 2>&1 || {
    echo "No se pudieron aplicar las migraciones. Revisa $run_dir/migraciones.log." >&2
    exit 1
  }
  "$raiz/scripts/arrancar_motor.sh" arrancar

  # En red local los demás dispositivos no pueden cargar el servidor de Vite (su archivo «hot» apunta a localhost): se sirven los
  # recursos compilados y se borra «hot». Con la app abierta a la red también se apaga lo que solo es para desarrollo:
  # la depuración (mostraría rutas, código y variables a cualquiera de la red) y el receptor de registros del navegador de Boost.
  # Fotos y banners de perfil (hasta 10 MB, GIF incluidos): el php.ini por defecto corta las subidas a 2 MB. PHP_INI_SCAN_DIR con
  # «:» delante añade este directorio a los del sistema, y artisan serve lo pasa a sus procesos hijos.
  mkdir -p "$run_dir/php"
  printf 'upload_max_filesize = 12M\npost_max_size = 24M\n' >"$run_dir/php/tflix.ini"
  env_laravel="PHP_CLI_SERVER_WORKERS=${TFLIX_LARAVEL_WORKERS:-12} PHP_INI_SCAN_DIR=:$run_dir/php"
  if en_red_local; then
    (cd "$backend" && unset CI && npm run build >"$run_dir/build.log" 2>&1) || {
      echo "No se pudieron compilar los recursos. Revisa $run_dir/build.log." >&2
      docker rm -f "$db_contenedor" >/dev/null 2>&1 || true
      "$raiz/scripts/arrancar_motor.sh" parar >/dev/null 2>&1 || true
      exit 1
    }
    rm -f "$backend/public/hot"
    env_laravel="$env_laravel APP_DEBUG=false BOOST_BROWSER_LOGS_WATCHER=false"
  fi

  (
    cd "$backend"
    # --no-reload es obligatorio: sin él artisan ignora PHP_CLI_SERVER_WORKERS y atiende UNA petición a la vez, de modo que
    # un vídeo en streaming bloquea toda la web. Los cambios en .env requieren reiniciar.
    # shellcheck disable=SC2086
    exec env $env_laravel php artisan serve --no-reload --host="$host" --port="$puerto_laravel"
  ) >"$run_dir/laravel.log" 2>&1 &
  echo $! >"$laravel_pid"

  if ! en_red_local; then
    (
      cd "$backend"
      # Este lanzador es local: el IDE puede heredar CI incluso con valor vacío.
      # No usar el bypass del plugin: conserva las protecciones de despliegue.
      unset CI
      exec npm run dev -- --host=127.0.0.1 --port="$puerto_vite"
    ) >"$run_dir/vite.log" 2>&1 &
    echo $! >"$vite_pid"
  fi

  sleep 1
  if ! pid_en_marcha "$laravel_pid" || { ! en_red_local && ! pid_en_marcha "$vite_pid"; }; then
    echo "No se pudieron arrancar todos los servicios. Revisa $run_dir/laravel.log y $run_dir/vite.log." >&2
    parar_proceso "$laravel_pid"
    parar_proceso "$vite_pid"
    docker rm -f "$db_contenedor" >/dev/null 2>&1 || true
    "$raiz/scripts/arrancar_motor.sh" parar >/dev/null 2>&1 || true
    exit 1
  fi

  echo 'TFlix en marcha:'
  direcciones | sed 's/^/  /'
  if en_red_local; then
    echo '  Abierto a la red local sin contraseña: cualquiera que la alcance puede usar la app. TFLIX_HOST=127.0.0.1 la cierra.'
  fi
  echo "Logs: $run_dir/laravel.log y $run_dir/vite.log"
}

parar() {
  parar_proceso "$laravel_pid"
  parar_proceso "$vite_pid"
  docker rm -f "$db_contenedor" >/dev/null 2>&1 || true
  "$raiz/scripts/arrancar_motor.sh" parar
  rm -rf "$run_dir/php"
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

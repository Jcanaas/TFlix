# Arranque rápido de TFlix

Desde la raíz del proyecto:

```sh
# Primera ejecución: crea el entorno privado del motor y configura el mismo
# secreto en backend/.env. Conserva secretos válidos y rechaza discrepancias.
python3 scripts/preparar_entorno_motor.py
scripts/arrancar_tflix.sh arrancar
```

La preparación requiere que exista `backend/.env`. No imprime el secreto ni
versiona los archivos locales; limita sus permisos al propietario. Si Laravel
tiene la configuración cacheada, ejecuta `php artisan config:clear` desde
`backend` después de preparar el entorno.

El lanzador coordina los servicios de desarrollo:

- Laravel en `http://127.0.0.1:8000`.
- Vite en el puerto `5173`.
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
- `DB_PASSWORD` configurado si `DB_CONNECTION=pgsql` (se conserva en el volumen Docker `tflix-db-data`).
- Dependencias PHP instaladas en `backend/vendor`.
- Dependencias JavaScript instaladas en `backend/node_modules`.
- `backend/streaming/.env.motor` configurado para arrancar el motor aislado.

Los logs temporales se guardan en `.tflix-run/`, que no se versiona. Se pueden cambiar
los puertos con `TFLIX_LARAVEL_PORT` y `TFLIX_VITE_PORT`.

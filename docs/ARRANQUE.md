# Arranque rápido de TFlix

Desde la raíz del proyecto:

```sh
scripts/arrancar_tflix.sh arrancar
```

El lanzador coordina los servicios de desarrollo:

- Laravel en `http://127.0.0.1:8000`.
- Vite en el puerto `5173`.
- Motor de streaming aislado en `127.0.0.1:43127`.

Comandos disponibles:

```sh
scripts/arrancar_tflix.sh estado
scripts/arrancar_tflix.sh reiniciar
scripts/arrancar_tflix.sh parar
```

Requisitos previos:

- `backend/.env` configurado.
- Dependencias PHP instaladas en `backend/vendor`.
- Dependencias JavaScript instaladas en `backend/node_modules`.
- `backend/streaming/.env.motor` configurado para arrancar el motor aislado.

Los logs temporales se guardan en `.tflix-run/`, que no se versiona. Se pueden cambiar
los puertos con `TFLIX_LARAVEL_PORT` y `TFLIX_VITE_PORT`.

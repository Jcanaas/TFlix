#!/bin/sh
# Lanzador para macOS: arrancar_tflix.sh ya funciona con el sh de macOS, así que este nombre solo delega en él
# (una única copia que mantener). Admite los mismos comandos: arrancar, estado, reiniciar y parar.
exec "$(dirname "$0")/arrancar_tflix.sh" "$@"

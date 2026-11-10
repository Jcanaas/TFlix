# TFlix · MVP

## Objetivo
Es un buscador y reproductor de torrents  para usuarios neofitos en la informatica(user friendly)

## Fuera de alcance
- Cosas no importante

## Criterios de aceptación
- Cuando todas estas funciones tienen sus test y yo considero que funcioan correctamente con la presentacion correcta

## Diseño
laravel ultima disponible · framework react native, react, react electron · Postgres · ejecución servidor propio

## Tareas
- [x] 1. Crear el esqueleto del proyecto con laravel ultima disponible (gestor: npm php y los que haga falta), con un test mínimo y las herramientas de lint y formato, y dejar el comando «Comprobar todo» definido en AGENTS.md   (cabe en una sesión y deja la verificación en verde)
- [x] 2. Construir la primera pantalla usando solo los tokens de design/tokens.css y registrar sus componentes en ui_inventory.json   (cabe en una sesión y deja la verificación en verde)
- [x] 3. Tener un usuario, poner reseñas a las pelis compartir con otros usuairos, tener favoritos.   (cabe en una sesión y deja la verificación en verde)
- [x] 4. Ver un catalogo de pelis con una api de TMBD.   (cabe en una sesión y deja la verificación en verde)
- [x] 5. Los proveedores de torrents específicos en español.   (cabe en una sesión y deja la verificación en verde)
- [x] 6. stream_proxy.py (proxy con Range).   (cabe en una sesión y deja la verificación en verde)
- [x] 7. Descubrir contenido. Ver qué hay en tendencia y buscar un título por nombre. Es lo mínimo para empezar a usarla, y vale para películas y series.   (cabe en una sesión y deja la verificación en verde)
- [x] 8. Ver el detalle de un título. Ver el póster, la sinopsis y el año. Para una serie, elegir además temporada y episodio.   (cabe en una sesión y deja la verificación en verde)
- [x] 9. Encontrar fuentes para verlo. Que el usuario obtenga una lista de opciones de reproducción para el título (o episodio) elegido, ordenada por calidad, con las fuentes en castellano primero.   (cabe en una sesión y deja la verificación en verde)
- [x] 10. Reproducir en streaming. Pulsar una fuente y ver el vídeo sin esperar a descargarlo entero. Aquí se necesita feedback de progreso, porque la espera inicial puede pasar de un minuto.   (cabe en una sesión y deja la verificación en verde)
- [x] 11. Controlar la reproducción. Poder parar y cerrar sin dejar la descarga corriendo en segundo plano.   (cabe en una sesión y deja la verificación en verde)
- [x] 12. Manejar errores de forma comprensible. Avisar si falta la clave del catálogo, si no hay fuentes o si el streaming no arranca.   (cabe en una sesión y deja la verificación en verde)

## Notas / decisiones tomadas durante la implementación

- Tarea 10: el motor WebTorrent se ejecuta aislado en un contenedor Docker con política nftables (salida denegada por defecto, sin IPv6, DNS restringido, entradas solo desde la pasarela); `scripts/comprobar_aislamiento.sh` lo verifica con 13 pruebas. La reproducción se verificó reensamblando por rangos un mp4 real servido por el motor (bytes idénticos al original) y reproduciéndolo en Chromium headless. No se ha probado con proveedores ni trackers externos reales por no haber cuentas. Véase `docs/decisiones/motor-aislado-docker.md`.
- Tarea 11: el botón «Parar la reproducción» detiene vídeo y descarga (DELETE a `/reproducciones/{id}`); al cerrar la pestaña se envía el DELETE con `pagehide` + `keepalive`. Si el navegador pierde el id durante el arranque, el hueco de sesión caduca solo a los 6 minutos y limpia la sesión olvidada en el motor. Verificado en Chromium headless: un DELETE y ningún vídeo montado tras parar y tras simular el cierre de pestaña.
- Tarea 12: mensajes comprensibles por causa en el catálogo (falta la clave de TMDB, ocultando «Volver a intentar»), en las fuentes (sin fuentes con proveedores disponibles vs proveedores no disponibles o sin configurar) y al arrancar la reproducción (streaming detenido o sin configurar, fuente desaparecida, reproducción ya en marcha, torrent demasiado grande, solicitud no válida, sin conexión). Verificado en Chromium headless con los cuatro casos y con `php artisan test` (208 pruebas, 702 aserciones) y el resto de `scripts/comprobar.py` en verde.

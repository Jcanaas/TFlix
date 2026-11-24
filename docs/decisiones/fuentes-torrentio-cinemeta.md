# Fuentes Torrentio, buscador Node y motor aislado

## Decisión

Se retiran los adaptadores privados Lat-Team/Torrenteros. Películas y series consultan Torrentio mediante el IMDb obtenido de Cinemeta por título; la búsqueda de anime usa Kitsu y Torrentio con un ID `kitsu:<id>:<episodio>` sin el filtro `providers=`. El buscador complementario `backend/streaming/search.mjs` integra YTS, TPB, 1337x, Nyaa y SubsPlease según el tipo de contenido.

Los infoHash y los índices de archivo se guardan en la sesión del servidor bajo una referencia aleatoria; no se envían magnets al navegador. `TFLIX_STREAM_TRACKER_URLS` se configura en `backend/.env`; el preparador deriva los hosts permitidos al archivo privado del motor. El motor sigue aislado en Docker: una sola instancia de cliente WebTorrent administra los torrents y Laravel expone eventos SSE `progress` y `ready` y el vídeo local con soporte Range.

## Adaptación de proceso

En lugar de lanzar el daemon de red directamente desde PHP en el host, se conserva `servidor.js` dentro del contenedor aislado y se controla mediante su API HTTP privada autenticada. Así el proceso de búsqueda de fuentes es de usar y tirar (invocado por PHP con `proc_open`), mientras el cliente WebTorrent permanece dentro del namespace con nftables. Laravel traduce su estado a SSE para la interfaz. Esto evita sacar WebTorrent de la frontera de aislamiento existente.

## Límites

Todas las fuentes dependen de terceros y pueden fallar, estar bloqueadas por IP o cambiar su formato. Los trackers públicos caducan; usar solo contenido autorizado y no guardar passkeys en la configuración. El motor convierte con ffmpeg el audio (y el vídeo si hace falta) de las fuentes que el navegador no reproduce; ver `docs/decisiones/conversion-audio-ffmpeg.md`. El funcionamiento con trackers y pares reales no se garantiza por las pruebas HTTP simuladas.

## Corrección 2026-11-17: ID de IMDb desde TMDB
Torrentio devolvía «sin ID de IMDb» en todos los títulos: el ID se buscaba en Cinemeta por el título en español y exigía coincidencia exacta, pero Cinemeta da el título original («Origen» → «Inception»). Ahora se pide a TMDB (`/{movie|tv}/{id}/external_ids`) con el ID que ya tenemos y Cinemeta queda solo de respaldo. Además, en series se añade `:temporada:episodio` al ID, que Torrentio necesita. Verificado con «Origen», «El mentalista» 1x01 y «El club de la lucha»: 15 fuentes cada uno con Torrentio en `ok`.

## Anime de nicho (2026-11-17)
- Kitsu cambió y exige `Accept: application/vnd.api+json`; con `application/json` el detalle y los episodios daban 406.
- Con títulos cortos o genéricos («Monster») Nyaa y las webs devuelven otros títulos (Pocket Monsters, un episodio de JoJo). En anime las fuentes se ordenan por afinidad con el título: primero las que empiezan por él (tras quitar `[Grupo]`), luego las que lo contienen como palabras completas, luego el resto. No se descarta nada porque los lanzamientos usan otros nombres («Shingeki no Kyojin»).
- Para títulos con homónimos, la pestaña de TMDB (serie «Monster» 2004) da un ID de IMDb exacto y suele dar fuentes más limpias que Kitsu.

## Castellano primero (2026-11-17)
- Torrentio se consulta con `language=spanish` (`/providers=…%7Clanguage=spanish/…`), que pone primero los lanzamientos con audio en español.
- Detección: «castellano seguro» si el nombre lo dice o viene de una web de España (MejorTorrent, Wolfmax4k, EliteTorrent); «probable» si solo trae la bandera 🇪🇸 (puede ser un multiaudio). Cinecalidad y los nombres «Dual-Lat»/«Latino» cuentan como latino.
- Orden: sin packs, con semillas, y entre las vivas castellano seguro → probable → latino → resto; luego semillas y calidad.
- Interfaz: etiqueta «🇪🇸 Castellano» en cada fuente, casilla «Solo en castellano» (activa por defecto si hay alguna; si no hay, aviso y se muestran todas) y «Ver ahora» elige entre las de castellano.

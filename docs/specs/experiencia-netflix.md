# Experiencia Netflix
## Objetivo
Que TFlix se use como Netflix: fondos reales y tráiler en portada y detalle, más filas, «Ver ahora» con la mejor fuente, «Mi lista», «Seguir viendo», buscador con sugerencias y un reproductor con atajos y «Siguiente episodio».

## Fuera de alcance
- Cuentas, sincronización entre dispositivos y cambios en el esquema de datos: «Mi lista» y «Seguir viendo» viven en el navegador (localStorage).
- Nuevas dependencias.
- Cambios en el motor de streaming y en los proveedores de fuentes.

## Criterios de aceptación
- Dado un título con `backdrop_path`, cuando se pide su detalle, entonces la respuesta incluye `fondo`, y `trailer` si TMDB trae un tráiler de YouTube.
- Dada la portada, cuando se pide `/catalogo/filas/{clave}` con una clave conocida, entonces devuelve la misma forma de lista que el resto de catálogos; con una clave desconocida devuelve 404.
- Dado el inicio, cuando se desplaza hasta una fila, entonces se carga esa fila; si falla, la fila se oculta sin romper la página.
- Dado un título (o episodio) con fuentes, cuando se pulsa «Ver ahora», entonces se reproduce la primera fuente de la lista ordenada (la mejor).
- Dado un título, cuando se pulsa «Mi lista», entonces aparece en la fila «Mi lista» y en la pestaña Mi lista, y se puede quitar.
- Dado un vídeo en marcha, cuando se cierra y se vuelve al título, entonces aparece en «Seguir viendo» y «Reanudar» continúa por el mismo minuto.
- Dado el buscador, cuando se escriben 2 o más letras, entonces salen sugerencias y se abre el detalle al elegir una.
- Dado el reproductor, cuando se pulsan espacio, F, M o las flechas, entonces pausa, pantalla completa, silencio y salto de 10 s; y al terminar un episodio ofrece el siguiente con cuenta atrás cancelable.

## Diseño
- Backend: `DetalleCatalogoController` (fondo y tráiler en la misma petición con `append_to_response=videos`), `FilasController` nuevo (series populares y géneros de TMDB), `CatalogoAnimeController::tendencia` (Kitsu), rutas en `routes/catalogo.php`.
- Frontend: `resources/js/catalogo.jsx` (UI) y `resources/js/almacen.js` (lógica pura y localStorage, con test en `backend/streaming/almacen.test.mjs`); estilos solo con tokens en `app.css`.

## Tareas
- [x] 1. Backend: fondo y tráiler en el detalle, endpoint de filas y anime en tendencia, con sus tests.   (cabe en una sesión y deja la verificación en verde)
- [x] 2. Lógica pura `almacen.js` (Mi lista, progreso, mejor fuente, siguiente episodio) con test.   (cabe en una sesión y deja la verificación en verde)
- [x] 3. Inicio: fondo real, tráiler, filas perezosas, Seguir viendo y Mi lista.   (cabe en una sesión y deja la verificación en verde)
- [x] 4. Detalle: fondo y tráiler, «Ver ahora»/«Reanudar», Mi lista, episodio automático.   (cabe en una sesión y deja la verificación en verde)
- [x] 5. Reproductor: atajos, progreso, pantalla completa y siguiente episodio.   (cabe en una sesión y deja la verificación en verde)
- [x] 6. Buscador con sugerencias y pestaña Mi lista.   (cabe en una sesión y deja la verificación en verde)

## Notas
- Mi lista y Seguir viendo usan localStorage (sin cambio de esquema): no se sincronizan entre dispositivos. Si se quiere, la Comunidad (favoritos con cuenta) es el sitio natural para migrarlos.
- «Ver ahora» reproduce la primera fuente de la lista, que el backend ya ordena por calidad con el castellano primero.
- El tráiler se incrusta con youtube-nocookie; solo se acepta una clave de YouTube validada por el backend y por `almacen.js`.
- Verificado en Chromium: fondo real, filas perezosas (incluido anime), serie con temporada y episodio automáticos y 15 fuentes, «Ver ahora» arranca el reproductor. El vídeo de esa fuente no se decodificó en el navegador (formato de la fuente, no de la interfaz). No se probó la cuenta atrás de siguiente episodio con vídeo real; lo cubre la lógica pura.
- Tráiler: solo se muestra cuando la API de mensajes de YouTube (`enablejsapi`) avisa de que está sonando; mientras, se ve el fondo. Se amplía un 30 % para recortar la barra de título y el logotipo, y el sonido se activa con `unMute` sin recargar (verificado: YouTube devuelve `muted: false`).
- Sonido de las películas: no hay transcodificación y los navegadores no decodifican audio AC3/E-AC3/DTS/TrueHD, muy habitual en torrents. «Ver ahora» prefiere fuentes con audio compatible (por el nombre), la lista marca las dudosas y el reproductor detecta un vídeo sin audio decodificado a los 4 s y ofrece «Probar otra fuente». Ampliado (con permiso del usuario): el motor convierte con ffmpeg; ver `docs/decisiones/conversion-audio-ffmpeg.md`. Verificado: tests del motor con ffmpeg real (MKV H.264+AC3 y AVI XviD+AC3 → H.264+AAC), el ffmpeg del contenedor con los mismos parámetros y Chromium reproduciendo con audio el MP4 convertido. Verificado después con un torrent real (El mentalista 1x01, fuente con AC3): el vídeo arrancó directo, a los 4 s se detectó que no había audio y pasó sola a la versión convertida, con audio decodificado, barra de 45 min y salto con la flecha. «Ver ahora» prefiere además H.264 sin 4K (HEVC y 4K obligan a recodificar).
- Subtítulos y sincronía: ver «Subtítulos y sincronía» en `docs/decisiones/conversion-audio-ffmpeg.md`. Verificado con ffmpeg real (MKV con SRT incrustado, ventanas, tiempos), Chromium (origen medido y cues rebasados) y un torrent real (inicio-real, conversión, salto). No se vio un torrent real con subtítulos incrustados: en la prueba de interfaz la lista y el WebVTT estaban simulados.

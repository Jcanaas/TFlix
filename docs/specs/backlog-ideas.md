# Backlog de ideas

Lista de tareas con lo que propuse, dónde iría y cómo lo implementaría. Pendientes, sin orden de ejecución fijado; el orden lo decide el usuario.

Convención: **Dónde** indica las capas que se tocan (BD = migración, API = controlador/ruta, UI = React, Motor = `backend/streaming`). **Prueba** indica qué test cubriría la lógica nueva.

---

## Ver mejor

### 1. Marcar como visto al terminar el vídeo
- **Qué:** cuando el vídeo llega al final (o al 90 %), se marca como visto y sale de "Seguir viendo".
- **Dónde:** UI (`Reproduccion`, evento `onEnded` y `alAvanzar`), reutiliza `esVistoEn` / `alternarVisto` de `comunidad.jsx`.
- **Cómo:** en `alAvanzar`, si `tiempo / duracion >= 0.9` y no está marcado, llamar a `alternarVisto(clave, marca)`. Quitar de `seguirViendo` el progreso marcado como visto (`quitarProgreso`). Sin sesión, solo local.
- **Prueba:** función pura `debeMarcarseVisto(tiempo, duracion)` en `almacen.js`.

### 2. Saltar intro y créditos
- **Qué:** botón "Saltar intro" durante los primeros ~90 s de cada episodio, y "Saltar créditos" al final.
- **Dónde:** UI (`Reproduccion`) + datos. TMDB no da marcas de intro; hay que usar una fuente externa o marcas manuales.
- **Cómo:** primera versión sin fuente: salto fijo de 85 s con tecla `I` y botón visible solo en series. Segunda versión: tabla `marcas_capitulo` (clave de serie, temporada, episodio, inicio, fin) que el usuario rellena o que se importa.
- **Prueba:** cálculo de la ventana visible (`ventanaSaltar(tiempo, marcas)`).

### 3. Velocidad de reproducción y miniaturas en la barra
- **Qué:** selector de velocidad 0,75x–2x; al pasar el ratón por la barra, miniatura del fotograma.
- **Dónde:** UI (controles propios). Las miniaturas requieren motor.
- **Cómo:** velocidad: `video.playbackRate` con un `<select>` en `controles-propios`. Miniaturas: el motor extrae un fotograma cada 10 s con ffmpeg (`-vf fps=1/10,scale=160:-2`) y lo sirve como sprite; el cliente lee la posición del ratón y muestra el recorte.
- **Prueba:** velocidad solo en UI (manual); sprite en `motor.test.js` con un vídeo de prueba.

### 4. Recordar ajustes por serie
- **Qué:** idioma de audio, subtítulos y sincronía elegidos se recuerdan por serie y se aplican al siguiente episodio.
- **Dónde:** UI + `localStorage` (sin sesión) o tabla `preferencias_serie` (con sesión).
- **Cómo:** clave `claveItem` de la serie; guardar `{audio, subtitulo, desfase}` cuando el usuario cambia algo en el panel. Al abrir un episodio, buscar esas preferencias y aplicarlas si existen las pistas.
- **Prueba:** `preferenciasSerie` (lectura/escritura) en `almacen.js`.

### 5. Modo cine: ver con amigos y chat
- **Qué:** una sala donde varias personas ven lo mismo a la vez, con chat y control compartido.
- **Dónde:** BD (`salas`, `sala_miembros`, `sala_mensajes`), API (crear, unirse, mensajes), UI, y sincronización en tiempo real.
- **Cómo:** WebSockets (Laravel Reverb) o sondeo cada 2 s para empezar. El anfitrión emite `play/pause/seek` y los demás se ajustan si difieren más de 1,5 s. Cada participante reproduce su propia fuente: la sala solo sincroniza la posición.
- **Prueba:** lógica de sincronía como función pura; API con tests PHP.
- **Nota:** requiere dependencia nueva (Reverb) → pedir permiso antes.

---

## Descubrir

### 6. Filtros en el catálogo
- **Qué:** filtrar por género, año, nota mínima y "solo con castellano".
- **Dónde:** API (`CatalogoController`, usa `discover/movie` de TMDB con `with_genres`, `primary_release_year`, `vote_average.gte`) y UI (barra de filtros en `catalogo-vista`).
- **Cómo:** parámetros en la URL del catálogo; el castellano no lo filtra TMDB, así que se marca como "disponible en castellano" solo en la ficha.
- **Prueba:** validación de parámetros y petición a TMDB con `Http::fake` (patrón de `DetalleCatalogoTest`).

### 7. Búsqueda por persona
- **Qué:** buscar "Nolan" y ver su ficha con su filmografía.
- **Dónde:** API (`search/person` de TMDB) y UI (resultados de búsqueda con una pestaña "Personas").
- **Cómo:** la búsqueda general hoy pide películas y series; añadir `search/person` en paralelo y mostrar las personas como tarjetas redondas que enlazan a `/persona/ID`.
- **Prueba:** `Http::fake` con `search/person`, y que la respuesta mezcla tipos sin romper el formato.

### 8. "Porque viste X"
- **Qué:** filas personalizadas: "Porque viste Origen", con recomendaciones de TMDB de lo que el usuario ha marcado como visto o puntuado alto.
- **Dónde:** API (`FilasController`, nueva fila basada en vistos) y UI (`Inicio`).
- **Cómo:** tomar las 3 últimas películas vistas con nota ≥ 4, pedir sus `recommendations` (ya se piden en la ficha), deduplicar y quitar lo ya visto. Cachear 6 h.
- **Prueba:** función pura de selección y deduplicación.

### 9. Próximos estrenos y "sale esta semana"
- **Qué:** fila con películas que se estrenan pronto y episodios de tus series que salen esta semana.
- **Dónde:** API (`movie/upcoming`, y `next_episode_to_air` de las series seguidas) y UI (fila en `Inicio`).
- **Cómo:** los episodios salen de las series con "Seguir viendo" o marcadas como favoritas; hace falta una lista de "series que sigo" → tabla `seguimientos_series` (necesita permiso).
- **Prueba:** filtro de fechas en el servidor con `Carbon::setTestNow`.

---

## Para neófitos

### 10. Primer arranque guiado
- **Qué:** tres pantallas la primera vez: qué es TFlix, cómo buscar, qué significa cada fuente. Se puede saltar y no vuelve a salir.
- **Dónde:** UI (componente nuevo `Bienvenida`, se muestra si no hay `localStorage.tflix.bienvenida`).
- **Cómo:** modal con tres pasos, botones "Siguiente" y "Empezar", y una casilla "No volver a mostrar" que guarda la marca. Texto en castellano sencillo; sin imágenes pesadas.
- **Prueba:** función `debeMostrarBienvenida(almacen)` en `almacen.js`.

### 11. Fuentes en lenguaje llano
- **Qué:** en lugar de "1080p HEVC AC3", una etiqueta como "Buena calidad, puede tardar" o "Rápida, calidad media".
- **Dónde:** `almacen.js` (función pura nueva) y UI del selector de fuentes.
- **Cómo:** `etiquetaLlana(fuente)` combina calidad (1080p/4K → "buena calidad"), audio (AC3/DTS → "puede no sonar en el navegador", ya se convierte), y semillas si el proveedor las da. Se muestra como segunda línea; el nombre técnico queda detrás de "Detalles".
- **Prueba:** casos en `almacen.test.mjs` (1080p, 4K, AC3, sin datos).

### 12. Aviso de velocidad de una fuente
- **Qué:** "pocas personas la comparten, puede tardar", según semillas.
- **Dónde:** API (`FuentesController`, si Torrentio o el motor dan semillas) y UI (etiqueta en la fuente).
- **Cómo:** Torrentio ya devuelve `seeders` en el título de la fuente: parsearlo y umbrales (menos de 5 → "puede tardar"). Si no hay dato, no mostrar nada.
- **Prueba:** parser de la línea de Torrentio con ejemplos reales guardados como fixture.

### 13. Errores con instrucción
- **Qué:** en lugar de "No se pudo cargar", decir qué hacer: "Espera un minuto y reintenta" o "Prueba otra fuente".
- **Dónde:** UI (`mensajeError`, `falloCatalogo`) y textos centralizados.
- **Cómo:** tabla de códigos HTTP → texto + acción sugerida; reutilizar el mapa `falloCatalogo` ya existente.
- **Prueba:** test de la tabla para 404, 429, 502, 503.

---

## Cuenta y comunidad

### 14. Notificaciones
- **Qué:** avisos de "X te ha empezado a seguir" y "tu amigo ha reseñado algo".
- **Dónde:** BD (tabla `notificaciones`), API (`GET /comunidad/notificaciones`, marcar leídas) y UI (campana en la cabecera con contador).
- **Cómo:** crear la fila en el controlador al seguir o reseñar; sin push, solo en la app. Sondeo al abrir la página.
- **Prueba:** tests PHP de creación al seguir y de marcar leídas.

### 15. Comentarios y "me gusta" en reseñas
- **Qué:** responder a una reseña y dar "me gusta".
- **Dónde:** BD (`comentarios`, `me_gusta`), API y UI (`Resenas`).
- **Cómo:** tablas con `user_id`, `resena_id`, `texto ≤ 500`; contador en la reseña. Moderación mínima: borrar lo propio.
- **Prueba:** tests de permisos (solo el autor borra) y límite de longitud.
- **Nota:** cambia el esquema → pedir permiso antes.

### 16. Listas compartidas con varios editores
- **Qué:** una lista con colaboradores, por ejemplo "Para ver en pareja".
- **Dónde:** BD (`lista_colaboradores`), API (invitar, quitar, editar) y UI (`perfil.jsx`, sección de la lista).
- **Cómo:** los colaboradores pueden añadir y quitar elementos pero no borrar la lista. Invitación por nombre de usuario que acepta.
- **Prueba:** tests de permisos por rol.
- **Nota:** cambia el esquema → pedir permiso antes.

### 17. Recomendar a un amigo
- **Qué:** botón en la ficha que manda el título a un amigo.
- **Dónde:** API (`POST /comunidad/recomendaciones`) y UI (botón + elección de amigo).
- **Cómo:** reutiliza la tabla de notificaciones (ítem 14): tipo `recomendacion`. Sin correo.
- **Prueba:** que solo se puede recomendar a un amigo mutuo.

### 18. Listas de recomendaciones de actores y directores
- **Qué:** que las personas tengan listas propias de recomendaciones.
- **Dónde:** BD (las personas no son usuarios: hará falta una identidad propia para ellas, o una tabla `personas_listas` ligada a `person_id` de TMDB), API y UI (`persona.jsx`).
- **Cómo:** pendiente de que el usuario indique de quién y cómo se gestionan (quién escribe las listas). **No empezar sin esa aclaración.**
- **Prueba:** a definir.
- **Nota:** cambia el esquema → pedir permiso antes.

---

## Técnico y cuidado

### 19. Sentry
- **Qué:** registro de errores de la app (PHP y React), exigido por `AGENTS.md`.
- **Dónde:** dependencias (`sentry/sentry-laravel`, `@sentry/react`) y configuración (`.env`).
- **Cómo:** añadir DSN en `.env` (documentado en `.env.example`), inicializar en `bootstrap/app.php` y en `app.js`.
- **Prueba:** test que comprueba que sin DSN no se envía nada.
- **Nota:** añade dependencias → pedir permiso antes.

### 20. Copia de seguridad
- **Qué:** copia diaria de la base de datos y de las imágenes de perfil.
- **Dónde:** script en `scripts/` y, si hace falta, tarea programada.
- **Cómo:** `pg_dump` (o copia del fichero SQLite) más `tar` de `storage/app/private/perfiles`, rotando las últimas 7.
- **Prueba:** el script se ejecuta contra una base de prueba y restaura en otra.

### 21. App instalable (PWA)
- **Qué:** instalar TFlix en el móvil o el escritorio con icono y pantalla completa.
- **Dónde:** `public/manifest.webmanifest`, icono y un service worker mínimo.
- **Cómo:** manifiesto con nombre, iconos y colores de `tokens.css`; service worker que solo cachea la cáscara, nunca el vídeo ni la API.
- **Prueba:** Lighthouse o comprobación manual de "instalable".
- **Nota:** no necesita dependencias nuevas.

### 22. Control de espacio del motor
- **Qué:** mostrar cuánto ocupan los torrents y borrar lo antiguo.
- **Dónde:** Motor (`backend/streaming`) y una vista de ajustes.
- **Cómo:** el motor ya tiene las sesiones; sumar el tamaño de cada carpeta de descarga, mostrarlo y permitir borrar las que llevan más de N días sin verse.
- **Prueba:** cálculo de tamaños y borrado con carpetas de prueba en `motor.test.js`.

---

## Orden sugerido (no vinculante)

1. Ítems 1, 10 y 11: mejoran el día a día y son baratos.
2. Ítems 6 y 7: descubrir mejor.
3. Ítems 13 y 12: fiabilidad y claridad de las fuentes.
4. Ítem 19 (Sentry) y 20 (copia): antes de que haya más gente.
5. Ítems que cambian el esquema o añaden dependencias (5, 9, 14, 15, 16, 17, 18): cada uno, tras pedir permiso.

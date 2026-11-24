# Interfaz estilo cine: negro y verde
**Decisión:** la interfaz imita la UX de Netflix (barra superior fija con pestañas y buscador, portada destacada, filas con carrusel, tarjetas que se amplían, detalle en página propia con URL: /pelicula/ID, /serie/ID, /anime/TIPO/ID) con acento verde en lugar de rojo y solo tema oscuro.
**Por qué:** la paleta anterior (generada por JARVIS con estilo «Netflix clone negro verde») salía clara y verdosa, porque el generador no entendía el estilo. Se corrigió `actions/ide_design.py` de JARVIS (estilo «cine» = oscuro neutro) y se regeneraron `design/tokens.css` y `DESIGN.md`.
**Alcance:** `catalogo.jsx` (UI), `app.css`, `inicio.blade.php`. La lógica de catálogo, fuentes y reproducción no cambia; El detalle busca las fuentes solo (películas, o series al elegir episodio) y el reproductor aparece sobre la lista al pulsar Reproducir.

## Experiencia Netflix completa (ver `docs/specs/experiencia-netflix.md`)
Fondo real y tráiler (TMDB `backdrop_path` y `append_to_response=videos`, sin peticiones extra), filas por género (`/catalogo/filas/{clave}`) y anime en tendencia (Kitsu), «Ver ahora», «Mi lista», «Seguir viendo», sugerencias y reproductor con atajos. La lógica sin interfaz vive en `resources/js/almacen.js` con test en `backend/streaming/almacen.test.mjs`; el estado de usuario se guarda en el navegador para no tocar el esquema.

## Iconos, cuenta, reseñas y fuentes (2026-11-23)
- **Iconos SVG** (`resources/js/iconos.jsx`) en lugar de emojis y símbolos Unicode: trazos de 24×24 en `currentColor`, iguales en todos los equipos y con el color de los tokens. El idioma de la fuente se marca con el texto «ES · Castellano», no con una bandera.
- **Tráiler sin controles de YouTube:** YouTube pinta su título, logo y botones al arrancar, en pausa y al final aunque se pida `controls=0`. El tráiler solo se muestra sonando, a partir del segundo 3 y hasta 4 s antes del final (`trailerVisible`, con el tiempo que manda la API de YouTube); fuera de eso se ve el fondo.
- **Cuenta:** desaparece la sección «Comunidad» con formularios sueltos. Arriba a la derecha hay «Iniciar sesión» (abre una ventana de acceso/registro) o, con sesión, un avatar con las iniciales y un menú (Mi lista, Cerrar sesión). Foto de perfil: requiere cambio de esquema (pendiente de autorización).
- **Reseñas** al pie de cada detalle, identificadas por `claveItem` (p. ej. `tmdb-pelicula-27205`, ya válido para la columna `pelicula_id`): media, lista, escribir/editar/borrar la propia con estrellas; sin sesión, una llamada a iniciar sesión.
- **Fuentes compactas:** filtros de idioma (castellano por defecto si lo hay) y calidad, un desplegable con la recomendada preseleccionada y un botón «Reproducir»; proveedores y avisos legales plegados en «Proveedores y avisos».

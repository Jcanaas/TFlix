# Changelog

Todos los cambios relevantes de TFlix. Formato basado en [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/); versionado semántico.

## [1.1.0] — 2026-11-30

### Añadido

- **BSO:** pestaña para buscar la banda sonora de una película y escuchar todas sus pistas (fragmentos de 30 s de Apple Music), con botón «Banda sonora» en la ficha de cada título con **cada pista entera** reproducida con su audio oficial de YouTube (solo vídeos cuyo título y duración coinciden con la pista; sin versiones ni remixes) y fragmento de 30 s de Apple Music como respaldo. Se busca primero la obra (película o serie con su año) y sus bandas sonoras salen **verificadas** (nombran la obra, las firma su compositor y son del año del estreno) o como **posibles coincidencias**. Interfaz renovada: cabecera con la portada difuminada, reproductor lateral con posición, anterior y siguiente, lista de pistas con ecualizador, resultados con portadas grandes e ideas de búsqueda. Requiere `YOUTUBE_API_KEY` en el servidor.
- **Social → Personas:** directorio de todas las cuentas con búsqueda, paginación y botón de seguir.

- **Minuto de cada pista en la película**, propuesto por los usuarios y confirmado con votos (nuevas tablas `bso_minutos` y `bso_minuto_votos`).

### Cambiado

- **Móvil:** cabecera compacta en dos filas, botón de entrar con icono, ventana de acceso a pie de pantalla y listas con al menos dos pósters por fila.

### Corregido

- Una prueba de trabajo sin terminar que rompía `npm test` en `main`.

## [1.0.0] — 2026-11-30

Primera versión completa y **desplegada** en <https://tflix.es>.

### Añadido

- **Backlog completo** (22 ideas, `docs/specs/plan-backlog.md`):
  - Reproducción: marcado automático de «visto» al 90 %, velocidad 0,75×–2×, miniaturas en la barra, recuerdo de idioma/subtítulos/sincronía por serie y errores con instrucción útil.
  - Descubrimiento: filtros por género/año/nota en la URL, búsqueda y ficha de personas con filmografía, filas «Porque viste…» y «Sale esta semana», catálogo de anime (Kitsu).
  - Primer uso: guía de bienvenida de tres pasos y etiquetas de calidad en lenguaje llano.
  - Comunidad: perfiles con foto y banner, listas (también compartidas con colaboradores), seguidores y amigos, avisos con contador, comentarios y «me gusta» en reseñas, recomendaciones a amigos, pestaña **Social**.
  - **Salas para ver con amigos** con anfitrión, sincronización y chat lateral.
  - **Avisos instantáneos** (*toasts*) además de la campana.
  - **Roles** de administrador y superadmin: spoilers, borrado de reseñas/comentarios/cuentas, designación de administradores y película destacada elegida con buscador.
  - Ajustes de la cuenta: elección de las listas que salen en el inicio; cruz con animación para quitar títulos de «Seguir viendo».
  - Subtítulos online (OpenSubtitles y *addons* de Stremio) y conversión de audio con FFmpeg.
  - Gestión del espacio del motor (ver y limpiar descargas antiguas).
  - Instalable como aplicación (PWA), Sentry opcional y copias de seguridad diarias con rotación.
- **Despliegue** en servidor Debian 12 (`scripts/desplegar/`): nginx + PHP-FPM, HTTPS con Let's Encrypt o detrás de Caddy, motor en Docker, cortafuegos, fail2ban, copia diaria y migración de datos locales.
- Documentación de la entrega: `README`, `docs/01`–`06`, registro de IA y este *changelog*.

### Cambiado

- Fuentes de torrents: se sustituyen los proveedores privados por **Torrentio** y un buscador propio (`search.mjs`).
- Interfaz rehecha con el estilo «cine negro y verde» y *design tokens*.
- Los tráilers se piden con el marco ampliado y se elige el de mayor resolución según TMDB.
- El motor de streaming ya **no limita** a 4 las reproducciones simultáneas (configurable con `TFLIX_STREAM_MAX_SESIONES`).

### Corregido

- «Copiar enlace» de las salas sin acceso al portapapeles.
- Botón de quitar de las listas del perfil tapado por la tarjeta al hacer *hover*.
- Error 415 al reproducir tras cambiar el formato de las sesiones.
- Inicio de sesión que fallaba por usar otro puerto al reiniciar el servidor local.
- Varios fallos del despliegue (versión de PHP, `pipefail`, dependencias de Node en producción, convivencia con Caddy).

## [0.1.0] — 2026-11-10

**MVP** (`docs/specs/mvp.md`), construido en 12 fases integradas en `main` mediante una rama y una fusión por fase.

### Añadido

1. Esqueleto Laravel con prueba mínima, lint y el comando `python3 scripts/comprobar.py`.
2. Primera pantalla con *design tokens* y registro de componentes (`ui_inventory.json`).
3. Comunidad: cuenta con sesión, reseñas y favoritos.
4. Catálogo de películas con la API de TMDB.
5. Proveedores de torrents con fuentes en español.
6. Proxy de streaming con soporte de `Range`.
7. Descubrir contenido: tendencias y búsqueda por nombre.
8. Detalle de un título, con temporadas y episodios en series.
9. Búsqueda de fuentes de reproducción ordenadas por calidad, con el castellano primero.
10. Reproducción en *streaming* con progreso, motor aislado en Docker y reglas de aislamiento de red.
11. Control de la reproducción: parar, liberar sesiones y caducar las olvidadas.
12. Errores comprensibles (sin clave, sin fuentes, proveedores caídos, motor parado).

### Nota sobre el historial

El historial de ramas y fusiones del 10-11-2026 es una **reorganización por fases** de un trabajo ya realizado: se partió de un *snapshot* inicial (conservado en la rama `respaldo/snapshot-inicial`) y se dividió en ramas y commits por funcionalidad. Las fechas de esos commits reflejan la fecha de la reorganización, no el orden real de escritura.

# TFlix

**TFlix** es una aplicación web para buscar películas, series y anime y verlos en *streaming* mientras se descargan, pensada para personas **sin conocimientos de informática**: todo se explica con mensajes claros y sin tecnicismos. Incluye una parte social (reseñas, listas, amigos, salas para ver juntos) y un panel de administración.

- **URL de la aplicación desplegada:** <https://tflix.es>
- **Repositorio:** <https://github.com/Jcanaas/TFlix>
- **Actividad:** M0617 · Vibe Coding I (DAW) — curso 2026-27.

![Inicio de TFlix](docs/capturas/01-inicio-escritorio.png)

| Detalle de un título | Búsqueda | Perfil |
| --- | --- | --- |
| ![Detalle](docs/capturas/03-detalle-escritorio.png) | ![Búsqueda](docs/capturas/04-busqueda-escritorio.png) | ![Perfil](docs/capturas/05-perfil-escritorio.png) |

## Qué hace

- Catálogo de películas, series y anime (TMDB y Kitsu) con tendencias, filtros por género/año/nota y búsqueda de títulos y personas.
- Ficha de cada título con póster, sinopsis, reparto, tráiler, temporadas y episodios.
- Fuentes de reproducción ordenadas por calidad, con las de castellano primero y etiquetas en lenguaje llano (Torrentio + buscador propio).
- Reproducción en *streaming* con progreso, subtítulos (OpenSubtitles), conversión de audio, velocidad, miniaturas en la barra y «Seguir viendo».
- Comunidad: cuenta, reseñas con «me gusta» y comentarios, favoritos, listas (también compartidas), seguidores y amigos, avisos instantáneos y salas para ver con amigos con chat.
- Roles: usuario, administrador y superadmin (moderación de reseñas, gestión de cuentas y película destacada del inicio).
- **BSO:** busca la banda sonora de una película y escucha las pistas (cada pista entera con su audio oficial de YouTube; si no lo hay, fragmento de 30 s de Apple Music).
- **Minuto de cada pista en la película**, propuesto por los usuarios y confirmado con votos.
- Directorio de personas dentro de **Social**, con búsqueda y botón de seguir.
- Instalable como aplicación (PWA) y adaptada al móvil.

## Tecnologías

| Capa | Tecnología |
| --- | --- |
| Backend | **Laravel 13** (PHP 8.5), API JSON + sesión, tests con PHPUnit |
| Frontend | React 19 + Vite, estilos propios con *design tokens* (`design/tokens.css`, `DESIGN.md`) |
| Base de datos | **SQLite** (por defecto; Laravel admite también MySQL/PostgreSQL) |
| Motor de streaming | Node.js + WebTorrent + FFmpeg en un contenedor **Docker aislado** (`backend/streaming/`) |
| Servidor | Debian 12, nginx + PHP-FPM detrás de Caddy (HTTPS automático) |
| Calidad | `scripts/comprobar.py`: PHPUnit, tests de Node y Python, Pint, comprobación de tokens y *build* |
| Errores | Sentry opcional (sin datos sensibles) |
| APIs externas | TMDB, Kitsu/Cinemeta, Torrentio, OpenSubtitles, YouTube (tráilers y canciones enteras de la BSO), iTunes Search (bandas sonoras) |

## Herramientas de IA utilizadas

Este proyecto se ha desarrollado con asistentes de IA. El detalle completo, con prompts y resultados, está en [`docs/registre-ia.md`](docs/registre-ia.md).

| Herramienta | Para qué se ha usado |
| --- | --- |
| **Jarvis** (agente del IDE) | Esqueleto Laravel, catálogo TMDB, motor de streaming, fuentes (Torrentio), reproducción, subtítulos, plan del backlog y sus primeras tareas. |
| **Claude Code** (Claude Sonnet 5.5) | Resto del backlog (comunidad, roles, salas, avisos), despliegue en servidor con HTTPS, correcciones, pruebas y esta documentación. |

Usos concretos: generar código, depurar, escribir pruebas, diseñar la interfaz, escribir *scripts* de despliegue y documentar. No se han enviado a la IA datos personales reales ni claves de API (las claves viven en `backend/.env`, que no se versiona; ver `backend/.env.example`).

## Autores

- **Jcanaas** — <https://github.com/Jcanaas>
- **[COMPLETAR: nombre y usuario de GitHub del compañero/a de la pareja]**

## Instalación rápida (local)

```bash
git clone https://github.com/Jcanaas/TFlix.git && cd TFlix/backend
composer install && npm install
cp .env.example .env && php artisan key:generate
# Rellena TMDB_API_KEY en backend/.env
php artisan migrate
cd .. && scripts/arrancar_tflix.sh arrancar     # http://127.0.0.1:8000
```

Guía completa en [`docs/04-installacio.md`](docs/04-installacio.md). Comprobar que todo está bien: `python3 scripts/comprobar.py`.

## Documentación

| Documento | Contenido |
| --- | --- |
| [`docs/01-proposta.md`](docs/01-proposta.md) | Propuesta inicial |
| [`docs/02-requisits.md`](docs/02-requisits.md) | Requisitos, historias de usuario y criterios de aceptación |
| [`docs/03-disseny.md`](docs/03-disseny.md) | Diagrama E-R, arquitectura y API |
| [`docs/04-installacio.md`](docs/04-installacio.md) | Instalación en local paso a paso |
| [`docs/05-manual-usuari.md`](docs/05-manual-usuari.md) | Manual de usuario con capturas por rol |
| [`docs/06-proves.md`](docs/06-proves.md) | Pruebas: *golden test*, cómo ejecutarlas y resultados |
| [`docs/registre-ia.md`](docs/registre-ia.md) | Registro de prompts de IA |
| [`CHANGELOG.md`](CHANGELOG.md) | Versiones v0.1 y v1.0 |
| [`docs/DESPLIEGUE.md`](docs/DESPLIEGUE.md) | Despliegue en servidor con HTTPS y migración de datos |
| [`docs/07-proceso-ia-y-despliegue.md`](docs/07-proceso-ia-y-despliegue.md) | Cómo se trabajó con la IA y cómo llega el código al servidor |

## Aviso legal

El contenido que se reproduce procede de redes P2P públicas y puede estar protegido por derechos de autor. TFlix es un proyecto académico; cada persona es responsable del uso que haga de él.

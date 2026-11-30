# 01 · Propuesta inicial

> Documento de propuesta que se presenta al profesorado antes de empezar. Se basa en la entrevista de definición del proyecto guardada en [`specs/proyecto.md`](specs/proyecto.md) y en el alcance del MVP ([`specs/mvp.md`](specs/mvp.md)).
>
> **Estado:** propuesta presentada al profesorado y **aprobada** antes de empezar el desarrollo.

## 1. Idea

**TFlix** es un buscador y reproductor de torrents pensado para usuarios **neófitos en informática**: se elige un título, se obtiene una lista de fuentes ordenadas y se ve en *streaming* sin esperar a descargarlo entero, sin tener que entender qué es un torrent, un *magnet* o un tracker.

## 2. Problema que resuelve

Ver contenido por redes P2P exige instalar clientes, entender términos técnicos y decidir entre decenas de fuentes poco claras. TFlix lo reduce a tres pasos: **buscar → elegir fuente → ver**, con explicaciones en lenguaje llano y errores comprensibles.

## 3. Usuarios

- Personas sin conocimientos técnicos que no quieren complicarse (decenas de usuarios).
- Uso en ordenador y móvil; interfaz en español (con posibilidad de ampliar a portugués, francés e inglés).

## 4. Alcance del MVP (por prioridad)

1. Cuenta de usuario, reseñas, favoritos y compartir con otros usuarios.
2. Catálogo de películas y series con la API de TMDB.
3. Descubrir contenido: tendencias y búsqueda por nombre.
4. Detalle de un título (póster, sinopsis, año; temporada y episodio en series).
5. Fuentes de reproducción ordenadas por calidad y con las de castellano primero.
6. Reproducción en *streaming* con indicador de progreso (la espera inicial puede superar el minuto).
7. Control de la reproducción: parar y cerrar sin dejar descargas en segundo plano.
8. Errores comprensibles: falta la clave del catálogo, no hay fuentes, el streaming no arranca.

**Fuera de alcance del MVP:** funcionalidades secundarias que se recogen más tarde en el *backlog* ([`specs/backlog-ideas.md`](specs/backlog-ideas.md)).

**El MVP está terminado cuando** todas las funciones tienen sus pruebas y funcionan correctamente con una presentación cuidada.

## 5. Datos y seguridad

- Se guardan: usuarios, reseñas, favoritos, amigos y lo que se ha visto. **No** se guardan datos personales sensibles.
- Autenticación por correo y contraseña; roles **Administrador** y **Usuario** (ampliado después con **superadmin**).
- APIs externas: TMDB (catálogo). Sin pagos.

## 6. Stack previsto

| Elemento | Decisión |
| --- | --- |
| Backend | **Laravel** (última versión disponible, obligatorio en la actividad) |
| Frontend | React + Vite (el frontend es libre) |
| Base de datos | Relacional: se preveía PostgreSQL; en la práctica se usa **SQLite** (admitida por la actividad) por sencillez de despliegue |
| Streaming | Motor Node/WebTorrent aislado en Docker |
| Pruebas | PHPUnit + Node + Python; Sentry para errores |
| Interfaz | Sistema de diseño propio; estilo «cine negro y verde» (referencia: Netflix), accesibilidad AA, adaptable a pantallas pequeñas |
| Despliegue | Servidor propio con dominio y HTTPS |

## 7. Planificación

El trabajo se organizó en **12 fases del MVP** (esqueleto, interfaz, comunidad, catálogo, proveedores, proxy de streaming, descubrimiento, detalle, fuentes, reproducción, control de la reproducción y errores comprensibles) y, después, en un *backlog* de 22 ideas con su plan de entrega ([`specs/plan-backlog.md`](specs/plan-backlog.md)). Cada fase se integró en `main` mediante una rama propia y una fusión.

## 8. Riesgos

- Dependencia de servicios de terceros (TMDB, Torrentio, trackers): se gestiona su caída sin romper la aplicación.
- Aspectos legales del contenido P2P: aviso legal visible en la aplicación.
- Reproducción de formatos no compatibles con el navegador: conversión de audio con FFmpeg.

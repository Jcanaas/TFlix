# 03 · Diseño

## 1. Arquitectura

```mermaid
flowchart LR
    N[Navegador<br/>React + Vite build] -->|HTTPS| C[Caddy<br/>TLS automático]
    C -->|127.0.0.1:8081| X[nginx]
    X -->|FastCGI socket| P[PHP-FPM · Laravel 13]
    P --> DB[(SQLite)]
    P -->|HTTP + secreto compartido<br/>127.0.0.1:43127| M[Motor de streaming<br/>Docker aislado<br/>Node · WebTorrent · FFmpeg]
    P -->|HTTPS| T[TMDB · Kitsu · Torrentio<br/>OpenSubtitles · iTunes Search · YouTube Data API]
    P -->|proceso Node de usar y tirar| S[search.mjs<br/>YTS · TPB · 1337x · Nyaa]
    M -->|BitTorrent| W[(Red P2P)]
```

- **Laravel** es la única puerta de entrada: sirve la SPA, expone la API JSON, autentica por sesión y *proxea* el vídeo (con soporte de cabeceras `Range`) desde el motor.
- **El motor de streaming** vive en un contenedor sin acceso desde la red; solo Laravel puede hablarle (secreto `TFLIX_STREAM_SECRET`, escucha en `127.0.0.1`). Gestiona las sesiones de torrent, la conversión de audio, las miniaturas y la limpieza de restos.
- **Despliegue:** si el servidor ya tiene Caddy en el 80/443, TFlix va detrás de él; si no, nginx publica directamente con certificado de Let's Encrypt (`docs/DESPLIEGUE.md`).

### Estructura del repositorio

| Ruta | Contenido |
| --- | --- |
| `backend/app` | Controladores, modelos y servicios (`BuscadorTorrents`, `Avisos`…) |
| `backend/routes` | `web.php`, `catalogo.php`, `comunidad.php` |
| `backend/resources/js` | SPA React (`catalogo.jsx`, `comunidad.jsx`, `perfil.jsx`, `social.jsx`, `sala.jsx`, `ajustes.jsx`…) y `almacen.js` (estado local) |
| `backend/streaming` | Motor de streaming (Node), `search.mjs`, `Dockerfile` |
| `backend/database/migrations` | Esquema |
| `design`, `DESIGN.md` | *Design tokens* y guía de diseño |
| `scripts` | `comprobar.py`, lanzador local, kit de despliegue (`scripts/desplegar`) |
| `docs` | Esta documentación, decisiones de diseño (`docs/decisiones`) y especificaciones (`docs/specs`) |

## 2. Modelo de datos (diagrama E-R)

```mermaid
erDiagram
    USERS ||--o{ RESENAS : escribe
    USERS ||--o{ FAVORITOS : guarda
    USERS ||--o{ LISTAS : posee
    USERS ||--o{ VISTOS : marca
    USERS ||--o{ COMENTARIOS : escribe
    USERS ||--o{ ME_GUSTA : da
    USERS ||--o{ NOTIFICACIONES : recibe
    USERS ||--o{ BSO_MINUTOS : propone
    BSO_MINUTOS ||--o{ BSO_MINUTO_VOTOS : recibe
    USERS ||--o{ SEGUIMIENTOS : "sigue / es seguido"
    USERS ||--o{ LISTA_COLABORADORES : "es invitado"
    LISTAS ||--o{ LISTA_ELEMENTOS : contiene
    LISTAS ||--o{ LISTA_COLABORADORES : comparte
    RESENAS ||--o{ COMENTARIOS : tiene
    RESENAS ||--o{ ME_GUSTA : recibe

    USERS {
        bigint id PK
        string name
        string email UK
        string password
        string rol "usuario | admin"
        string avatar
        string banner
        string estado
        tinyint banner_alto
    }
    RESENAS {
        bigint id PK
        bigint user_id FK
        string pelicula_id
        tinyint puntuacion
        text texto
        bool spoiler
        string pelicula_titulo
        string pelicula_poster
    }
    FAVORITOS {
        bigint id PK
        bigint user_id FK
        string pelicula_id
        string titulo
    }
    LISTAS {
        bigint id PK
        bigint user_id FK
        string nombre
        string descripcion
        bool principal "Mi lista"
    }
    LISTA_ELEMENTOS {
        bigint id PK
        bigint lista_id FK
        string clave "catalogo-tipo-id"
        string titulo
        string poster
        string fecha_estreno
    }
    LISTA_COLABORADORES {
        bigint id PK
        bigint lista_id FK
        bigint user_id FK
        string estado "pendiente | aceptada"
    }
    SEGUIMIENTOS {
        bigint seguidor_id PK,FK
        bigint seguido_id PK,FK
    }
    VISTOS {
        bigint id PK
        bigint user_id FK
        string clave
        string marca "vacío o T1E3"
    }
    VISITAS {
        string clave PK
        bigint total
    }
    COMENTARIOS {
        bigint id PK
        bigint resena_id FK
        bigint user_id FK
        string texto
    }
    ME_GUSTA {
        bigint resena_id PK,FK
        bigint user_id PK,FK
    }
    NOTIFICACIONES {
        bigint id PK
        bigint user_id FK "quien recibe"
        bigint actor_id FK "quien lo provoca"
        string tipo
        string clave
        timestamp leida_at
    }
    BSO_MINUTOS {
        bigint id PK
        bigint user_id FK
        string obra "tmdb-pelicula-ID"
        bigint album_id "Apple Music"
        string pista
        int segundos
    }
    BSO_MINUTO_VOTOS {
        bigint minuto_id PK,FK
        bigint user_id PK,FK
        tinyint valor "1 o -1"
    }
    AJUSTES_SITIO {
        string clave PK
        text valor "JSON: película destacada"
    }
```

Tablas del framework: `sessions` (sesión en base de datos), `cache`/`cache_locks` (caché y bloqueos, usados por las salas), `jobs`, `failed_jobs`, `job_batches` y `password_reset_tokens`.

**Decisiones de datos relevantes**

- Los títulos del catálogo no se copian a la base de datos: se identifican por una **clave** `catálogo-tipo-id` (p. ej. `tmdb-pelicula-693134`).
- Las **salas** para ver con amigos viven en la caché (con bloqueos), no en tablas: son efímeras.
- Los roles `admin` se guardan en `users.rol`; el **superadmin** se reconoce por el correo de `TFLIX_SUPERADMIN_EMAIL`, de modo que nadie puede quitarse ni quitarle ese rol desde la aplicación.

## 3. API

La API es JSON y comparte la sesión de Laravel (cookie + token CSRF: `GET /comunidad/csrf`). Las rutas «autenticadas» exigen sesión iniciada; las «moderación» exigen rol administrador y las «superadmin», rol superadmin. Todas llevan *throttle* (límite de peticiones).

### Catálogo (`routes/catalogo.php`) — públicas

| Método y ruta | Descripción |
| --- | --- |
| `GET /catalogo/peliculas` | Películas populares con filtros (`genero`, `anio`, `nota`) |
| `GET /catalogo/tendencias` | Tendencias |
| `GET /catalogo/buscar?q=` / `/catalogo/buscar/personas` | Búsqueda de títulos / personas |
| `GET /catalogo/anime`, `/catalogo/anime-tendencia`, `/catalogo/anime/detalle/{id}` | Anime (Kitsu) |
| `GET /catalogo/filas/{clave}` | Filas fijas del inicio |
| `GET /catalogo/estrenos-semana` | Estrenos y episodios de la semana (usa «Mi lista» y «Seguir viendo») |
| `GET /catalogo/detalle/{tipo}/{id}` · `/serie/{id}/temporadas/{n}` | Ficha, temporadas y episodios |
| `GET /catalogo/persona/{id}` · `/catalogo/coleccion/{id}` | Filmografía y sagas |
| `GET /catalogo/fuentes` | Fuentes de reproducción de un título/episodio |
| `GET /catalogo/subtitulos` · `/{id}` | Búsqueda y descarga de subtítulos |
| `POST /comunidad/asistente` (con sesión) | Asistente flotante: reenvía hasta 12 mensajes a NVIDIA NIM (API compatible con OpenAI). La clave viaja solo en el servidor. Límite de 20 peticiones/minuto. Incluye como contexto la lista, las reseñas, la actividad de amigos mutuos (sin correos ni datos de desconocidos) y los estrenos de cine de TMDB de los próximos 12 meses con su ID (caché 6 h). Puede proponer abrir una ficha o Películas con botones dentro de la conversación (sin recargar la página) |
| `GET /catalogo/bso/obra/{tipo}/{id}` | Obra de TMDB (película o serie) con sus álbumes: `verificada` si nombra la obra, lo firma un compositor acreditado y es del año del estreno (±1); si no, «posible coincidencia». Distingue música original de recopilaciones de canciones. Caché 6 h |
| `GET /catalogo/bso?q=` | Álbumes de bandas sonoras por texto, sin verificar (iTunes Search; caché 6 h) |
| `GET /catalogo/bso/pista?nombre=&artista=&album=&duracion_ms=` | Audio oficial de YouTube de **una** pista: solo se acepta un vídeo incrustable cuyo título nombra la pista y cuya duración coincide (±3 s), sin remixes ni versiones. Clave en el servidor; caché 30 días (1 día si no hay) |
| `GET /comunidad/bso/minutos?obra=&album=` | Propuestas de minuto de un álbum, por pista y ordenadas por puntos (pública) |
| `POST /comunidad/bso/minutos` · `PUT/DELETE …/{id}/voto` · `DELETE …/{id}` (con sesión) | Proponer o corregir un minuto, votarlo (+1/-1) y quitarlo (autor o administrador) |
| `GET /catalogo/bso/{id}` | Pistas de un álbum con duración y fragmento de 30 s |

### Reproducción (`routes/web.php`)

| Método y ruta | Descripción |
| --- | --- |
| `POST /reproducciones` | Crea una sesión de reproducción (límite de 10/min) |
| `GET /reproducciones/{id}` · `/eventos` | Estado y progreso (SSE) |
| `GET /reproducciones/{id}/video/{n}` | Vídeo con soporte `Range` |
| `GET …/video/{n}/compatible` · `/subtitulos` · `/pistas` · `/duracion` · `/miniaturas` | Audio convertido, subtítulos, pistas, duración y tira de miniaturas |
| `DELETE /reproducciones/{id}` | Libera la sesión |

### Comunidad (`routes/comunidad.php`, prefijo `/comunidad`)

| Grupo | Rutas |
| --- | --- |
| Cuenta | `POST registro`, `POST inicio`, `POST cierre`, `GET usuario`, `POST perfil` |
| Reseñas y favoritos | `GET peliculas/{id}/resenas`, `PUT/DELETE peliculas/{id}/resena`, `GET/PUT/DELETE favoritos…` |
| Interacciones | `GET/POST resenas/{id}/comentarios`, `DELETE comentarios/{id}`, `PUT/DELETE resenas/{id}/me-gusta` |
| Perfiles y amigos | `GET directorio?q=&pagina=` (todas las cuentas, autenticada), `GET usuarios`, `GET usuarios/{id}`, `PUT/DELETE usuarios/{id}/seguir`, `GET amigos`, `GET actividad` |
| Listas | `GET/POST listas`, `PATCH/DELETE listas/{id}`, `PUT/DELETE listas/{id}/elementos…`, `POST listas/{id}/colaboradores`, `GET invitaciones`, `POST/DELETE invitaciones/{id}…` |
| Vistos y visitas | `GET vistos`, `PUT/DELETE vistos/{clave}`, `POST vistos/importar`, `POST titulos/{clave}/visita`, `GET titulos/{clave}/resumen` |
| Avisos | `GET notificaciones`, `GET notificaciones/nuevas?despues=ID` (sondeo de los *toasts*), `PATCH notificaciones/{id}/leida`, `POST notificaciones/leidas`, `POST recomendaciones` |
| Salas | `POST salas`, `GET salas/{codigo}`, `POST salas/{codigo}/unirse·mensajes·invitar`, `PUT salas/{codigo}/estado`, `DELETE salas/{codigo}/miembros/yo` |
| Inicio | `GET porque-viste`, `GET destacada` |
| Almacenamiento | `GET ajustes/almacenamiento`, `POST ajustes/almacenamiento/limpiar` |
| Moderación | `PUT/DELETE resenas/{id}/spoiler`, `DELETE resenas/{id}`, `GET admin/usuarios`, `DELETE admin/usuarios/{id}` |
| Superadmin | `PUT/DELETE admin/usuarios/{id}/admin`, `PUT/DELETE admin/destacada` |

Ejemplo — iniciar sesión:

```http
GET  /comunidad/csrf                → {"csrf_token":"…"}
POST /comunidad/inicio              X-CSRF-TOKEN: …   {"email":"…","password":"…"}
200 → {"usuario":{"id":6,"name":"…","rol":"usuario", …}}
422 → {"message":"Credenciales incorrectas."}
```

### Motor de streaming (interno, solo `127.0.0.1:43127`, autenticado con secreto compartido)

`POST /sesiones` (magnet JSON o fichero `.torrent`) · `GET /sesiones/{id}` · `GET /sesiones/{id}/video/{n}` · `…/compatible` · `…/miniaturas` · `…/subtitulos` · `GET /almacenamiento` · `POST /almacenamiento/limpiar`.

## 4. Diseño de la interfaz

Estilo «cine negro y verde», con un único sistema de *design tokens* (`design/tokens.css`) que documenta `DESIGN.md`. Regla del proyecto: en CSS y JSX **solo** se usan `var(--…)`, nunca colores ni medidas literales; `scripts/check_tokens.py` lo comprueba. Los componentes reutilizables se registran en `ui_inventory.json`. Las decisiones de diseño y arquitectura están en `docs/decisiones/`.

## 5. Flujo de la BSO

```mermaid
flowchart LR
    B[Búsqueda] -->|TMDB| O[Elegir la obra<br/>película o serie + año]
    B -->|iTunes, sin verificar| AL
    O -->|compositores + iTunes| R[Bandas sonoras<br/>verificadas / posibles]
    R --> AL[Álbum con sus pistas]
    AL -->|por pista: título + duración| Y[Audio oficial de YouTube]
    AL -.->|si no hay| P[Fragmento de 30 s<br/>Apple Music]
```

La obra se identifica con su ID de TMDB y el lanzamiento con el ID del álbum de Apple Music; no se guarda nada en la base de datos (todo se calcula y se cachea). Mantener un catálogo propio con relaciones obra-lanzamiento confirmadas a mano exigiría tablas nuevas y queda como mejora futura.

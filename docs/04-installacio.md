# 04 · Instalación en local, paso a paso

Probado en Linux (Arch/Debian). En macOS y Windows (WSL) los pasos son equivalentes.

## 1. Requisitos previos

| Herramienta | Versión | Para qué |
| --- | --- | --- |
| PHP | 8.4.1 o superior (se usa 8.5) con las extensiones `sqlite3`, `mbstring`, `xml`, `curl`, `zip` | Laravel |
| Composer | 2.x | Dependencias PHP |
| Node.js y npm | 22 o superior | Compilar la interfaz y buscador de torrents |
| Docker | cualquiera reciente | Motor de streaming aislado |
| Git | — | Clonar el repositorio |
| Python 3 | 3.x | Scripts de comprobación y arranque |
| Una clave de TMDB | gratuita | Catálogo de películas — <https://www.themoviedb.org/settings/api> |

## 2. Clonar e instalar dependencias

```bash
git clone https://github.com/Jcanaas/TFlix.git
cd TFlix/backend
composer install
npm install
```

## 3. Configurar el entorno

```bash
cp .env.example .env
php artisan key:generate
```

Edita `backend/.env` y rellena, como mínimo:

```dotenv
TMDB_API_KEY=tu_clave_de_tmdb
# Opcional: tu correo, para ser superadmin al registrarte con él
TFLIX_SUPERADMIN_EMAIL=tu@correo.com
```

Opcionales (la aplicación funciona sin ellos, con menos funciones):

| Variable | Para qué |
| --- | --- |
| `OPENSUBTITLES_API_KEY`, `OPENSUBTITLES_USERNAME`, `OPENSUBTITLES_PASSWORD` | Subtítulos online |
| `NVIDIA_NIM_API_KEY` | Clave de NVIDIA NIM para el asistente flotante (sin ella, el asistente muestra que no está configurado). `NVIDIA_NIM_MODELO` elige el modelo |
| `YOUTUBE_API_KEY` | Clave gratuita de la YouTube Data API v3 para oír las pistas enteras de la BSO (sin ella, solo los fragmentos de 30 s). Cada pista nueva consume ~101 unidades de la cuota diaria de 10 000 |
| `TFLIX_STREAM_TRACKER_URLS` | Trackers de confianza (URLs *announce* separadas por comas, sin *passkeys*) |
| `SENTRY_LARAVEL_DSN` | Informes de errores con Sentry |
| `TFLIX_STREAM_MAX_SESIONES` (en `backend/streaming/.env.motor`) | Tope de reproducciones simultáneas (sin tope por defecto) |

> **Nunca subas `backend/.env` ni `backend/streaming/.env.motor` al repositorio**: están en `.gitignore` y contienen secretos.

## 4. Base de datos

El proyecto usa **SQLite**, que no necesita servidor. Si no existe el fichero, se crea:

```bash
touch database/database.sqlite
php artisan migrate
```

(Para usar MySQL o PostgreSQL, cambia `DB_CONNECTION` y las variables `DB_*` en `.env`.)

## 5. Arrancar todo

Desde la raíz del repositorio:

```bash
cd ..
scripts/arrancar_tflix.sh arrancar
```

El lanzador prepara en privado el secreto compartido con el motor, compila la interfaz y arranca:

- Laravel en <http://127.0.0.1:8000> (cambia el puerto con `TFLIX_LARAVEL_PORT`)
- Vite en `5173` (recarga en caliente, solo si la app no se abre a la red)
- El motor de streaming en Docker, accesible solo desde `127.0.0.1:43127`

Otros comandos: `scripts/arrancar_tflix.sh estado | reiniciar | parar`. Más detalle en [`ARRANQUE.md`](ARRANQUE.md).

## 6. Crear tu primera cuenta

Abre la dirección que muestra el lanzador, pulsa **Entrar → Crea una cuenta** y regístrate. Si usas el correo de `TFLIX_SUPERADMIN_EMAIL`, tendrás el rol superadmin.

## 7. Comprobar que todo está bien

```bash
python3 scripts/comprobar.py
```

Ejecuta las pruebas de PHP, Node y Python, el formateador (Pint), la comprobación de *design tokens* y la compilación. Ver [`06-proves.md`](06-proves.md).

## Problemas frecuentes

| Síntoma | Causa y solución |
| --- | --- |
| «Falta la clave del catálogo» | `TMDB_API_KEY` vacía en `backend/.env`. Rellénala y ejecuta `scripts/arrancar_tflix.sh reiniciar`. |
| «Streaming no disponible» | El contenedor del motor está parado: `scripts/arrancar_tflix.sh estado`; comprueba que Docker está en marcha. |
| La interfaz no refleja un cambio | `npm run build` (o arranca con `TFLIX_HOST=127.0.0.1` para usar Vite). |
| «Class … not found» tras actualizar | `composer install` y `php artisan config:clear`. |

## Despliegue en un servidor

Para publicarlo en un servidor propio con dominio y HTTPS (Debian 12), ver [`DESPLIEGUE.md`](DESPLIEGUE.md).

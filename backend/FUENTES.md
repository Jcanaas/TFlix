# Fuentes de reproducción

`GET /catalogo/fuentes?tipo=pelicula|serie|anime&id=<id>&nombre=<titulo>&temporada=<n>&episodio=<n>` busca fuentes con Torrentio y limita el endpoint a 10 peticiones por minuto por cliente. Películas y series usan el título de TMDB para encontrar un IMDb `tt…` exacto en Cinemeta. Anime usa un ID de Kitsu y consulta Torrentio con `kitsu:{id}:{episodio}`, sin el filtro `providers=` para no excluir Nyaa. Serie y anime requieren temporada y episodio; película no los admite.

Para películas y series se filtran estos proveedores:

- En español: `mejortorrent`, `wolfmax4k`, `cinecalidad`, `elitetorrent`.
- Internacionales: `yts`, `eztv`, `thepiratebay`, `1337x`, `torrentgalaxy`, `magnetdl`, `besttorrents`.
- Anime: consulta sin `providers=`; admite las fuentes disponibles en Torrentio, incluidas Nyaa, EZTV y 1337x.

El buscador complementario `streaming/search.mjs` consulta YTS, TPB por categorías, 1337x, Nyaa (dos categorías) y SubsPlease según película, serie o anime. Sus consultas externas van en paralelo, filtran resultados inválidos y se combinan con Torrentio por `infoHash`.

La búsqueda de anime está disponible en `GET /catalogo/anime?consulta=<texto>` y usa la API pública de Kitsu sin clave. Los episodios se presentan como una temporada usando el recuento disponible de Kitsu. TMDB sigue siendo el catálogo normal de películas y series y requiere `TMDB_API_KEY`.

La respuesta de fuentes normaliza títulos, proveedor inferido, idioma y calidad aproximados, tamaño, semillas y una referencia aleatoria ligada a la sesión. Se ordena primero por al menos 3 semillas, después por castellano y luego por semillas descendentes; se devuelven como máximo 15. No se envían al navegador magnet, infoHash, trackers ni URLs del proveedor.

Para iniciar una fuente, Laravel construye un magnet con el infoHash y trackers de `TFLIX_STREAM_TRACKER_URLS` (lista de URLs announce completa, separadas por comas). `scripts/preparar_entorno_motor.py` copia los hosts permitidos al entorno local del motor. No incluyas passkeys ni credenciales en esos URLs. El daemon valida el hash, el índice `fileIdx` y cada tracker antes de añadir el magnet a WebTorrent; la descarga selecciona ese archivo y el proxy sirve sus rangos localmente.

Las pruebas simulan TMDB, Kitsu, Cinemeta y Torrentio con `Http::fake`; las pruebas del CLI usan `MockAgent`. No requieren cuentas de proveedores privados ni exponen el magnet al cliente. Las fuentes P2P dependen de servicios y trackers externos y pueden estar bloqueadas por IP; usa solo contenido para el que tengas autorización legal.

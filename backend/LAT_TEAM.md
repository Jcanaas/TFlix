# Adaptador Lat-Team

Lat-Team es un tracker privado: se necesita una cuenta y un token API generado en sus ajustes. Configura `LAT_TEAM_TOKEN` únicamente en el entorno del servidor; nunca lo incluyas en código, repositorios, registros ni variables `VITE_`. Si usas caché de configuración de Laravel, actualízala tras cambiarlo.

`App\Servicios\LatTeam::buscar($nombre, $tmdbId, $temporada, $episodio, $pagina)` consulta por nombre y, opcionalmente, por ID TMDB, temporada y episodio. El nombre es obligatorio (máximo 200 caracteres), el ID positivo, la temporada de 0 a 999 y el episodio de 0 a 999 requiere temporada. La página va de 1 a 10; se solicitan hasta 100 resultados por página, sin paginación automática. La búsqueda envía el token en la cabecera Bearer a la URL fija HTTPS `lat-team.com`, con tiempo límite de conexión de 5 segundos y total de 10, sin seguir redirecciones.

Devuelve `estado` y `resultados`. Los estados son `ok`, `sin_configurar`, `credenciales_invalidas`, `limite_excedido`, `no_disponible` y `respuesta_invalida`; los parámetros inválidos lanzan `InvalidArgumentException` sin incluir sus valores. Los resultados contienen ID, nombre, tamaño en bytes, semillas, pares e idioma `desconocido`: el idioma no está verificado. Las cifras opcionales no válidas son null. Una respuesta estructuralmente inválida se rechaza íntegra.

**Privacidad:** `enlace_descarga_privado` puede incluir una passkey. Se conserva exclusivamente para uso posterior en el backend: no serializarlo hacia clientes, mostrarlo, registrarlo ni enviarlo a terceros. No se devuelven trackers, descripción ni otros campos arbitrarios. El adaptador no descarga archivos torrent. No existe integración con rutas, interfaz o reproducción.

El protocolo se ha contrastado con la [definición de Prowlarr](https://raw.githubusercontent.com/Prowlarr/Indexers/master/definitions/v11/lat-team-api.yml) y la [documentación UNIT3D](https://github.com/HDInnovations/UNIT3D/blob/master/book/src/torrent_api.md). Las pruebas utilizan `Http::fake`; no se ha verificado el acceso real ni la compatibilidad con una cuenta de Lat-Team.

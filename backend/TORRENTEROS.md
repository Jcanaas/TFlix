# Adaptador Torrenteros

Torrenteros es un tracker privado. Configura `TORRENTEROS_TOKEN` solo en el entorno del servidor; no lo incluyas en código, registros ni variables `VITE_`. Si utilizas caché de configuración de Laravel, actualízala al cambiarlo.

`App\Servicios\Torrenteros::buscar($nombre, $tmdbId, $temporada, $episodio, $pagina)` comparte el contrato y las validaciones documentadas en [Lat-Team](LAT_TEAM.md). Consulta exclusivamente `https://torrenteros.org/api/torrents/filter` con autenticación Bearer, sin seguir redirecciones. Los enlaces de descarga deben pertenecer exactamente a `torrenteros.org`; el idioma se devuelve como `desconocido`.

`enlace_descarga_privado` puede contener una passkey y es exclusivo del backend: no debe enviarse al cliente, registrarse ni compartirse. El adaptador no descarga torrents ni está conectado a rutas o reproducción.

El contrato se ha contrastado con la [definición de Prowlarr](https://raw.githubusercontent.com/Prowlarr/Indexers/master/definitions/v11/torrenteros-api.yml). Las pruebas simulan HTTP; no se ha probado el acceso real ni verificado permisos o compatibilidad con una cuenta de Torrenteros.

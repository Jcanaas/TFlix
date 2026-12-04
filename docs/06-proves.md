# 06 · Pruebas

## 1. Cómo se ejecutan

Un único comando, desde la raíz del repositorio, lanza **todas** las comprobaciones. Es obligatorio que pase antes de dar algo por terminado:

```bash
python3 scripts/comprobar.py
```

| Paso | Qué comprueba | Herramienta |
| --- | --- | --- |
| 1 | Lanzador local, preparación del entorno del motor, copias de seguridad y kit de despliegue | `unittest` (Python) |
| 2 | Que CSS y JSX usan solo *design tokens* (`var(--…)`) | `scripts/check_tokens.py` |
| 3 | Proxy HTTP de streaming con `Range` | `unittest` (Python) |
| 4 | Motor de streaming, buscador de torrents, estado del navegador (`almacen.js`) y *service worker* | `node --test` |
| 5 | Backend Laravel: API, permisos, catálogo, comunidad, salas… | **PHPUnit** (`php artisan test`) |
| 6 | Estilo del código PHP | **Pint** |
| 7 | Que la interfaz compila | `npm run build` (Vite) |
| 8 | Aislamiento de red del motor (si Docker está disponible y el motor parado) | `scripts/comprobar_aislamiento.sh` |

Se pueden ejecutar por separado:

```bash
cd backend
php artisan test --compact                       # todo el backend
php artisan test --filter=SalasTest              # un solo grupo
cd streaming && npm test                         # motor + buscador + almacén
cd .. && python3 -m unittest scripts.test_desplegar   # desde la raíz
```

Las pruebas de PHP usan `Http::fake()` (sin red real) y una base de datos temporal; no necesitan claves de API.

## 2. Qué cubren las pruebas

| Área | Pruebas (backend) |
| --- | --- |
| Cuenta y comunidad | `ComunidadTest`, `PerfilesTest`, `TitulosComunidadTest`, `InteraccionesResenasTest`, `ListasColaborativasTest`, `NotificacionesTest`, `SalasTest`, `AdministracionTest` |
| Catálogo y descubrimiento | `CatalogoTest`, `CatalogoAnimeTest`, `DescubrirCatalogoTest`, `DetalleCatalogoTest`, `FilasCatalogoTest`, `EstrenosSemanaTest`, `PorqueVisteTest`, `RecomendacionesTest`, `RecomendacionesPersonasTest` |
| Fuentes y reproducción | `FuentesTest`, `BuscadorTorrentsTest`, `ReproduccionesTest`, `SubtitulosTest`, `SubtitulosStremioTest`, `AlmacenamientoTest`, `BsoMinutosTest` (minuto de cada pista: lectura pública, permisos, una propuesta por persona, votos y borrado), `BsoTest` (bandas sonoras: obra → álbumes verificados o posibles (secuelas, sencillos y recopilaciones), validación, caché, filtrado, errores del servicio, enlaces de audio solo de Apple y búsqueda del audio oficial de cada pista en YouTube: duración, versiones, canal «- Topic», caché y clave sin exponer) |
| Plataforma | `InicioTest`, `InstalableTest` (PWA), `SentryTest`, `ProxyConfiableTest`, `CacheConcurrenteTest`, `PaginaNoEncontradaTest` |

Además de los tests automáticos hay páginas de **verificación visual** (`backend/tests/visual-*.html`) que se abren en Chromium con datos simulados para revisar estados difíciles de provocar (vacío, error, carga lenta, móvil y escritorio).

## 3. Resultados

Última ejecución completa de `python3 scripts/comprobar.py` (2026-11-30, con la BSO y el directorio de personas):

| Suite | Resultado |
| --- | --- |
| PHPUnit | **347 pruebas, 3193 aserciones — todas correctas** |
| Node (`node --test`) | **95 pruebas — todas correctas** |
| Python (`unittest`) | Todos los módulos correctos |
| Pint | Correcto |
| Tokens de diseño | 0 violaciones |
| Compilación (Vite) | Correcta |
| Aislamiento del motor | Omitido: el motor estaba en marcha (se comprueba con el motor parado) |

## 4. *Golden test* (recorrido principal de punta a punta)

Es el recorrido que debe funcionar siempre antes de entregar. Se ejecuta a mano sobre <https://tflix.es> o sobre la instalación local; las partes de API están además cubiertas por las pruebas automáticas indicadas.

| # | Paso | Resultado esperado | Cubierto por |
| --- | --- | --- | --- |
| 1 | Abrir el Inicio | Portada con película destacada y filas de contenido | `InicioTest`, `FilasCatalogoTest` |
| 2 | Buscar «nolan» | Pestañas *Títulos* y *Personas* con resultados | `CatalogoTest`, `DescubrirCatalogoTest` |
| 3 | Abrir una película | Ficha con póster, sinopsis, reparto y tráiler | `DetalleCatalogoTest` |
| 4 | Ver las fuentes | Lista ordenada por calidad, castellano primero | `FuentesTest`, `BuscadorTorrentsTest` |
| 5 | Pulsar «Reproducir» | Indicador de progreso y, después, el vídeo | `ReproduccionesTest`, `motor.test.js` |
| 6 | Saltar en la barra y cambiar velocidad | El vídeo responde; se ven miniaturas | `motor.test.js`, `almacen.test.mjs` |
| 7 | Salir con «Volver» | Se libera la sesión del motor | `ReproduccionesTest` |
| 8 | Registrarse e iniciar sesión | Sesión iniciada; el menú muestra el nombre | `ComunidadTest` |
| 9 | Escribir una reseña y añadir a «Mi lista» | Reseña visible; título en la lista | `ComunidadTest`, `PerfilesTest` |
| 10 | Seguir a otra cuenta | Aviso instantáneo (*toast*) en la otra cuenta | `NotificacionesTest` |
| 11 | Crear una sala y entrar con un amigo | Ambos aparecen y el chat funciona | `SalasTest` |
| 12 | Con el superadmin: fijar película destacada | El Inicio muestra la elegida | `AdministracionTest` |
| 12b | **BSO**: buscar «Dune», elegir la película de 2021, abrir su banda sonora verificada y pulsar una pista | La secuela aparece solo como «posible coincidencia»; la pista suena entera y avanza la barra | `BsoTest` + comprobación en navegador |
| 12c | **Social → Personas**: buscar y seguir a alguien | La persona aparece como «Siguiendo» | `PerfilesTest` (directorio) |
| 13 | Provocar errores (sin fuentes, motor parado) | Mensaje distinto y comprensible en cada caso | verificación visual de errores |

**Resultado del último recorrido manual:** la aplicación desplegada en <https://tflix.es> responde 200 con HTTPS válido y el motor está activo (comprobación del despliegue del 2026-11-30). La reproducción de torrents reales depende de la red y de las fuentes de terceros, por lo que no se automatiza.

## 5. Limitaciones conocidas

- Las integraciones con servicios externos (TMDB, Torrentio, trackers) se prueban con respuestas simuladas; su disponibilidad real depende de terceros.
- La sincronización de las salas se ha verificado con vídeo simulado, no con un torrent real.
- La calidad de los tráilers la decide YouTube (la aplicación solo la solicita y elige el tráiler de mayor resolución que indica TMDB).

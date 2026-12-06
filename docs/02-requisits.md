# 02 · Requisitos

Los requisitos se expresan como historias de usuario con criterios de aceptación comprobables, agrupadas por prioridad con el método **MoSCoW** (*Must / Should / Could / Won't*).

## Roles

| Rol | Cómo se obtiene | Qué puede hacer |
| --- | --- | --- |
| **Visitante** | Sin iniciar sesión | Explorar el catálogo, ver fichas, buscar y reproducir |
| **Usuario** | Registrándose | Todo lo anterior + reseñas, favoritos, listas, amigos, avisos, salas |
| **Administrador** | Lo designa el superadmin | Todo lo de usuario + marcar spoilers, borrar reseñas/comentarios y cuentas (de rango inferior) |
| **Superadmin** | Su correo figura en `TFLIX_SUPERADMIN_EMAIL` | Todo lo anterior + designar administradores y elegir la película destacada del inicio |

## Historias de usuario

### Must (imprescindibles)

| ID | Historia | Criterios de aceptación |
| --- | --- | --- |
| U1 | Como **visitante** quiero ver qué hay en tendencia y buscar un título para empezar a usar la aplicación. | • El inicio muestra filas de tendencias y populares.<br>• Buscar por nombre devuelve títulos y, en otra pestaña, personas.<br>• Sin clave de TMDB se muestra un mensaje que explica qué falta. |
| U2 | Como **visitante** quiero ver el detalle de un título (póster, sinopsis, año; temporada y episodio en series). | • La ficha muestra póster, sinopsis, año, reparto y tráiler.<br>• En una serie se pueden elegir temporada y episodio. |
| U3 | Como **visitante** quiero una lista de fuentes ordenadas por calidad, con las de castellano primero. | • Las fuentes con ≥3 personas compartiendo van antes y, dentro, las de castellano.<br>• Cada fuente tiene una etiqueta de calidad en lenguaje llano.<br>• Se avisa si una fuente tiene pocas personas compartiendo. |
| U4 | Como **visitante** quiero ver el vídeo sin esperar a que se descargue entero. | • Al pulsar «Reproducir» se muestra el progreso de preparación.<br>• El vídeo se reproduce y permite saltar a otro punto. |
| U5 | Como **visitante** quiero poder parar y cerrar sin dejar descargas en segundo plano. | • Al cerrar o salir se libera la sesión.<br>• Las sesiones olvidadas caducan solas (5 min sin actividad). |
| U6 | Como **visitante** quiero errores comprensibles. | • Cada error (sin clave, sin fuentes, proveedores caídos, motor parado) tiene un mensaje distinto que indica qué hacer. |
| U7 | Como **usuario** quiero crear una cuenta e iniciar sesión. | • El registro valida correo y contraseña.<br>• Tras 5 intentos de acceso por minuto se bloquea temporalmente.<br>• La sesión se cierra desde el menú de cuenta. |
| U8 | Como **usuario** quiero escribir reseñas y guardar favoritos. | • Una reseña por título y usuario, con puntuación 1–5 y texto.<br>• Se puede editar y borrar la propia reseña.<br>• Los favoritos se guardan y se quitan. |

### Should (importantes)

| ID | Historia | Criterios de aceptación |
| --- | --- | --- |
| U9 | Como **usuario** quiero listas propias («Mi lista» y las que cree) y elegir cuáles salen en el inicio. | • «Mi lista» existe siempre y no se puede borrar.<br>• Ajustes → Inicio permite activar/desactivar listas.<br>• Una lista vacía no aparece en el inicio. |
| U10 | Como **usuario** quiero «Seguir viendo» y que lo visto se marque solo. | • Al llegar al 90 % se marca visto y sale de «Seguir viendo».<br>• Cada tarjeta tiene una cruz para quitarla con animación. |
| U11 | Como **usuario** quiero seguir a otras personas y ver su actividad. | • Seguir/dejar de seguir desde el perfil.<br>• La pestaña **Social** muestra reseñas y listas de a quien sigo.<br>• Los seguidores mutuos son «amigos». |
| U12 | Como **usuario** quiero comentar y dar «me gusta» a reseñas. | • Un «me gusta» por persona y reseña.<br>• Comentarios de hasta 500 caracteres; solo su autor o un moderador los borra. |
| U13 | Como **usuario** quiero avisos de seguidores, reseñas, invitaciones y recomendaciones. | • La campana muestra el contador y permite marcar como leído.<br>• Llega además un *toast* instantáneo (≤ 4 s). |
| U14 | Como **usuario** quiero ver películas con amigos en una sala con chat. | • Crear sala, copiar enlace e invitar amigos mutuos.<br>• El anfitrión controla la reproducción y los demás se sincronizan.<br>• Chat lateral estilo Twitch. |
| U15 | Como **usuario** quiero subtítulos y ajustes de reproducción. | • Subtítulos online (OpenSubtitles) y de la propia fuente.<br>• Velocidad 0,75×–2× y miniaturas en la barra.<br>• Se recuerdan idioma, subtítulo y sincronía por serie. |
| U16 | Como **administrador** quiero moderar contenido. | • Puede marcar reseñas como spoiler, borrar reseñas y comentarios, y eliminar cuentas de rango inferior.<br>• No puede actuar sobre otro administrador ni sobre el superadmin. |
| U17 | Como **superadmin** quiero designar administradores y elegir la película destacada. | • Buscador de usuarios en Ajustes para dar/quitar el rol.<br>• Buscador de películas para fijar la destacada; «Volver a la automática» la libera. |

### Could (deseables)

| ID | Historia | Criterios de aceptación |
| --- | --- | --- |
| U22 | Como **visitante** quiero encontrar la banda sonora de una película o serie y escuchar sus pistas enteras. | • La pestaña **BSO** busca primero la **obra** (película o serie, con su año) y, aparte, álbumes por texto.<br>• Al elegir una obra se muestran sus bandas sonoras **verificadas** (nombran la obra, las firma su compositor y se publicaron junto al estreno) separadas de las **posibles coincidencias**; las secuelas y las recopilaciones de canciones nunca salen como verificadas.<br>• Desde la ficha de un título, «Banda sonora» abre directamente esa obra.<br>• Al abrir un álbum se ven todas sus pistas y, al pulsar una, suena **entera** con su audio oficial de YouTube (título y duración coinciden con la pista: nunca versiones, ediciones ni remixes). Si no hay audio oficial, suena el fragmento de 30 s de Apple Music y se avisa.<br>• Si una fuente no responde, se avisa en vez de mostrar «sin resultados». |
| U24 | Como **usuario** quiero saber en qué minuto de la película suena cada pista de su banda sonora. | • En la vista de una banda sonora abierta desde su película, cada pista muestra el minuto más votado («En la película: 52:05»).<br>• Cualquier persona con sesión puede proponer o corregir su minuto (formato 52:05, 1:02:05 o solo minutos).<br>• Las demás pueden confirmarlo (▲) o rechazarlo (▼); no se puede votar la propia propuesta.<br>• Su autor y los administradores pueden quitarla. |
| U23 | Como **usuario** quiero ver a todas las personas de TFlix y seguirlas. | • En **Social → Personas** se listan todas las cuentas (24 por página), con búsqueda por nombre.<br>• Cada persona tiene botón Seguir/Siguiendo; la propia cuenta aparece como «Tú».<br>• No se expone el correo de nadie. |
| U18 | Como **usuario** quiero listas compartidas con colaboradores. | • Invitación con aceptar/rechazar; ambos editan la lista. |
| U19 | Como **usuario** quiero recomendar un título a un amigo. | • Solo a amigos mutuos; llega como aviso. |
| U20 | Como **usuario** quiero instalar TFlix como aplicación. | • Manifiesto PWA y caché mínima de recursos estáticos (nunca vídeo ni API). |
| U21 | Como **usuario** quiero filtros por género, año y nota y recomendaciones «Porque viste…». | • Los filtros se reflejan en la URL.<br>• Las recomendaciones excluyen lo ya visto. |

### Won't (por ahora)

- Restablecer contraseña por correo (requiere servicio de correo).
- Guardar en la cuenta (y no en el navegador) las listas que se muestran en el inicio.
- Idiomas de interfaz distintos del español.
- Alojar o descargar audios completos: no se puede sin licencia; las pistas enteras las reproduce el propio reproductor de YouTube.

## Requisitos no funcionales

| Área | Requisito |
| --- | --- |
| Seguridad | Sin contraseñas ni claves en el repositorio (`.env`, ver `backend/.env.example`); motor de streaming aislado en Docker y accesible solo desde `127.0.0.1`; cabeceras seguras y HTTPS con HSTS. |
| Rendimiento | Las respuestas de TMDB se cachean (horas); el vídeo pasa por Laravel sin búferes (`fastcgi_buffering off`). |
| Accesibilidad | Nivel AA mínimo: foco visible, navegación por teclado, contraste de los *tokens*. |
| Adaptación | Interfaz usable desde 390 px de ancho. |
| Mantenibilidad | Solo *design tokens* en CSS/JSX (`scripts/check_tokens.py`); `python3 scripts/comprobar.py` debe pasar antes de dar nada por terminado. |
| Privacidad | No se guardan datos personales sensibles; los datos de visionado están ligados a la cuenta. |

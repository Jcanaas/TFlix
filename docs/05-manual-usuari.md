# 05 · Manual de usuario

Guía de uso de TFlix, organizada por **rol**. Cada rol incluye lo del anterior.

| Rol | Qué necesita |
| --- | --- |
| [Visitante](#1-visitante-sin-cuenta) | Nada: basta con abrir <https://tflix.es> |
| [Usuario](#2-usuario-con-cuenta) | Crear una cuenta |
| [Administrador](#3-administrador) | Que el superadmin lo designe |
| [Superadmin](#4-superadmin) | Su correo figura en la configuración del servidor |

---

## 1. Visitante (sin cuenta)

### Explorar y buscar

El **Inicio** muestra la película destacada y filas de contenido (tendencias, populares, estrenos de la semana…). El menú superior da acceso a **Películas**, **Tendencias**, **Anime**, **Mi lista** y **Social**.

![Inicio](capturas/01-inicio-escritorio.png)

En **Películas** puedes filtrar por **género, año y nota mínima**; los filtros se guardan en la dirección, así que puedes compartirla.

![Catálogo de películas con filtros](capturas/02-peliculas-escritorio.png)

Escribe en la caja de búsqueda y pulsa **Buscar**. Los resultados se separan en **Títulos** y **Personas** (actores y directores, con su filmografía).

![Resultados de búsqueda](capturas/04-busqueda-escritorio.png)

### Ver un título

Pulsa una tarjeta para abrir la ficha: póster, sinopsis, reparto, sagas y tráiler. En series elige **temporada y episodio**.

Bajo la ficha aparece **Fuentes**: una lista ordenada, con las de **castellano primero** y una etiqueta de calidad en lenguaje sencillo (p. ej. «Buena calidad de imagen»). Elige una y pulsa **Reproducir**.

![Ficha con fuentes](capturas/03-detalle-escritorio.png)

> **Si tarda:** al principio TFlix prepara el vídeo y muestra un indicador de progreso; puede tardar más de un minuto. Si la fuente tiene pocas personas compartiendo, la aplicación te lo avisa: prueba con otra.

### Bandas sonoras (BSO)

La pestaña **BSO** del menú encuentra la banda sonora de una película o serie en tres pasos (o pulsa **Banda sonora** en la ficha de cualquier título, que salta directamente al paso 2):

1. **Busca y elige la obra.** Escribe el título (o elige una de las ideas). Verás las películas y series con su **año**, para distinguir, por ejemplo, «Dune» (2021) de «Dune: Parte dos» (2024), y, debajo, álbumes con ese nombre **sin verificar**.

   ![Resultados de la búsqueda de bandas sonoras](capturas/11-bso-resultados-escritorio.png)

2. **Elige la banda sonora.** La obra muestra su compositor y sus álbumes: arriba las **verificadas** (nombran la obra, las firma su compositor y se publicaron junto al estreno) y debajo las **posibles coincidencias**, con su insignia. Las recopilaciones de canciones llevan la etiqueta «Canciones de la película».

   ![Obra con sus bandas sonoras verificadas](capturas/13-bso-obra-escritorio.png)

3. **Escucha las pistas.** El álbum se abre con su portada, y a un lado queda el **reproductor** (vídeo del audio, barra para saltar dentro de la pista, anterior, pausa y siguiente). En la lista, la pista que suena lleva un ecualizador animado. Al pulsar una pista suena **entera** con su audio oficial de YouTube: TFlix solo acepta un vídeo cuyo título y duración coinciden con los de la pista del álbum, así que no salen versiones ni remixes. Al terminar pasa sola a la siguiente. También hay un enlace para abrir el álbum en Apple Music.

   ![Álbum de una banda sonora](capturas/12-bso-album-escritorio.png)

**Minuto de la película.** Cuando abres un álbum desde su película, cada pista muestra debajo en qué minuto suena («En la película: 52:05»). Si nadie lo ha indicado, pone «Aún no se sabe». Con sesión iniciada puedes **proponer** o **corregir** tu minuto (escríbelo como 52:05, 1:02:05 o solo los minutos), **confirmar** (▲) o **rechazar** (▼) el de otra persona, y **quitar** el tuyo. Se muestra el minuto con más votos.

Si una pista no tiene audio oficial en YouTube, suena solo el **fragmento de 30 s** de Apple Music y la propia pista lo indica. Si una fuente no responde, TFlix te avisa en lugar de decir que no hay resultados.

> **Límites:** la primera vez que suena una pista tarda un momento en buscar su audio oficial; la verificación es automática (no una lista revisada a mano), y el minuto de cada pista depende de lo que hayan propuesto otros usuarios.

### Controles del reproductor

Pausa, saltar, volumen, pantalla completa, **velocidad (0,75×–2×)**, **subtítulos** (online o de la propia fuente), ajuste de sincronía de subtítulos y **miniaturas** al pasar el ratón por la barra. Para cerrar, usa **Volver**: se libera la descarga. TFlix recuerda el idioma, los subtítulos y la sincronía de cada serie.

### Primera vez

Al entrar por primera vez aparece una **guía de bienvenida de tres pasos**; puedes saltarla y marcar «No volver a mostrar».

---

## 2. Usuario (con cuenta)

### Crear cuenta e iniciar sesión

Pulsa el botón **Entrar** (arriba a la derecha) → **Crea una cuenta**, o inicia sesión con tu correo y contraseña. Tras 5 intentos fallidos en un minuto, espera un momento antes de volver a probar.

### Menú de cuenta

Pulsa tu inicial (arriba a la derecha): **Mi perfil**, **Mi lista**, **Ajustes** y **Cerrar sesión**.

![Menú de cuenta](capturas/08-menu-cuenta-escritorio.png)

### Perfil, listas y reseñas

En tu **perfil** puedes editar foto, banner y estado, y ver tus **listas**, **amigos**, **seguidores**, **seguidos** y **reseñas**.

![Perfil](capturas/05-perfil-escritorio.png)

- **Mi lista** existe siempre; crea más listas con su nombre y descripción. Añade títulos desde la ficha («+ Mi lista») y quítalos con la **cruz** que aparece al pasar el ratón por la tarjeta.
- En la ficha de una película, escribe tu **reseña** (puntuación de 1 a 5 y texto). Solo hay una por título; puedes editarla o borrarla.
- **Marcar como vista** registra lo que ya has visto; al llegar al 90 % de un vídeo se marca solo y desaparece de **Seguir viendo**.
- **Seguir viendo**: en el Inicio, cada tarjeta tiene una cruz para quitarla de la fila.
- **Listas compartidas**: invita a un amigo desde la lista; cuando acepte, ambos podéis editarla.

### Social y amigos

Busca personas por nombre y pulsa **Seguir**. Si os seguís mutuamente sois **amigos**. La pestaña **Social** reúne las reseñas y listas de quienes sigues; también puedes **recomendar** un título a un amigo.

![Social](capturas/06-social-escritorio.png)

La pestaña **Personas** de Social lista a **todas las cuentas** de TFlix, de 24 en 24. Escribe en la caja para buscar por nombre y usa **Seguir / Siguiendo** en cada una; tu propia cuenta aparece como «Tú».

### Avisos

La **campana** muestra un contador con tus avisos (nuevos seguidores, reseñas, comentarios, invitaciones, recomendaciones). Además, cuando llega uno nuevo aparece al instante un aviso emergente en una esquina. Puedes marcarlos como leídos.

![Avisos](capturas/07-avisos-escritorio.png)

### Salas para ver con amigos

En la ficha de un título pulsa **Ver con amigos**: se crea una sala con un enlace que puedes copiar o enviar a tus amigos (solo amigos mutuos). El **anfitrión** controla la reproducción y los demás se sincronizan; a la derecha hay un **chat**. Cada persona abre su propia fuente de vídeo. Importante: pega el enlace completo (con `?sala=…`); si pulsas «Ver con amigos» desde el segundo navegador, crearías otra sala.

### Ajustes

En **Ajustes → Inicio** eliges qué listas quieres ver como filas debajo de la portada.

![Ajustes](capturas/09-ajustes-escritorio.png)

### Instalar como aplicación

En el navegador, usa «Instalar TFlix» (o «Añadir a pantalla de inicio» en el móvil). La versión móvil se adapta a pantallas pequeñas:

<img src="capturas/01-inicio-movil.png" alt="Inicio en el móvil" width="260">

---

## 3. Administrador

Además de todo lo anterior, en **Ajustes** aparece la pestaña **Administración** y, sobre reseñas y comentarios, aparecen acciones de moderación:

- **Marcar una reseña como spoiler** (queda oculta tras un aviso) o quitar la marca.
- **Borrar reseñas y comentarios** de otras personas.
- **Eliminar cuentas** de usuarios (buscándolas por nombre o correo).

Un administrador **no puede** actuar sobre otro administrador ni sobre el superadmin.

---

## 4. Superadmin

Además de lo del administrador, en **Ajustes → Administración**:

- **Designar o quitar administradores**: busca a la persona por nombre o correo y cambia su rol.
- **Película destacada del inicio**: busca una película y pulsa para fijarla como portada; **Volver a la automática** devuelve el modo por defecto (la primera película popular con póster).
- **Restablecer contraseñas**: próximamente (hará falta configurar un servicio de correo).

![Administración como superadmin](capturas/10-ajustes-superadmin-escritorio.png)

El rol de superadmin lo da el correo configurado en `TFLIX_SUPERADMIN_EMAIL`; no se puede quitar desde la aplicación.

---

## Preguntas frecuentes

| Pregunta | Respuesta |
| --- | --- |
| No salen fuentes | Prueba con otro título o episodio; si ningún proveedor responde, se avisa de que hay que esperar a que vuelvan. |
| El vídeo se ve pero no suena | El audio de esa fuente usa un formato que el navegador no soporta; TFlix lo convierte automáticamente, puede tardar unos segundos. |
| No puedo entrar | Revisa el correo y la contraseña y espera un minuto si has fallado varias veces. |
| ¿Es legal? | El contenido procede de redes P2P públicas y puede estar protegido por derechos de autor; consulta el aviso legal del `README`. |

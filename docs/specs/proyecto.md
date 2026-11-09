# TFlix

Es un buscador y reproductor de torrents  para usuarios neofitos en la informatica(user friendly)

## Identidad
- **Ubicación**: /home/jcanas/Documentos/GitHub/TFlix

## Problema
- **Problema que resuelve**: Ver torent sin complicaciones
- **Quiénes lo usarán**: Usuarios que no quieren complicarse mucho para buscar torrents
- **Cuántos usuarios**: decenas
- **Idiomas de la interfaz**: Basicos (Español, portugues, frances, ingles)
- **Dónde se usa**: ambos

## Alcance
- **Funcionalidades del MVP (por prioridad)**: Tener un usuario, poner reseñas a las pelis compartir con otros usuairos, tener favoritos., Ver un catalogo de pelis con una api de TMBD., Los proveedores de torrents específicos en español., stream_proxy.py (proxy con Range)., Descubrir contenido. Ver qué hay en tendencia y buscar un título por nombre. Es lo mínimo para empezar a usarla, y vale para películas y series., Ver el detalle de un título. Ver el póster, la sinopsis y el año. Para una serie, elegir además temporada y episodio., Encontrar fuentes para verlo. Que el usuario obtenga una lista de opciones de reproducción para el título (o episodio) elegido, ordenada por calidad, con las fuentes en castellano primero., Reproducir en streaming. Pulsar una fuente y ver el vídeo sin esperar a descargarlo entero. Aquí se necesita feedback de progreso, porque la espera inicial puede pasar de un minuto., Controlar la reproducción. Poder parar y cerrar sin dejar la descarga corriendo en segundo plano., Manejar errores de forma comprensible. Avisar si falta la clave del catálogo, si no hay fuentes o si el streaming no arranca.
- **Qué queda fuera (puede estar vacío, pero se pregunta)**: Cosas no importante
- **Cuándo está hecho el MVP (criterios comprobables)**: Cuando todas estas funciones tienen sus test y yo considero que funcioan correctamente con la presentacion correcta

## Plataforma
- **Tipo de proyecto**: web
- **Dónde se ejecuta**: servidor propio

## Datos
- **Qué datos guarda**: Los usuarios, las reseñas los favoritos, los amigos,  los torrents que has visto
- **Dónde los guarda**: Postgres
- **¿Guarda datos personales? (si sí, cuáles)**: no

## Seguridad
- **Autenticación**: usuario/contraseña
- **Roles de usuario**: Administrador, Usuario
- **APIs externas y para qué (puede ser «ninguna»)**: TMDB
- **Pagos**: no

## Stack
- **Lenguaje (el que quieras: Kotlin, Java, C#, Swift, Dart, Ruby, TypeScript…)**: laravel
- **Versión del lenguaje**: ultima disponible
- **Framework (o «ninguno»)**: react native, react, react electron
- **Gestor de paquetes**: npm php y los que haga falta
- **Herramienta de tests**: A elecion para dev pero isntalar Sentry
- **Linter**: A eleccion
- **Formateador**: No se que es

## Interfaz
- **¿Tiene interfaz?**: sí
- **Sistema de diseño**: crear propio
- **Estilo: tres adjetivos y referencias opcionales**: Netflix clone negro verde
- **Tema**: ambos
- **Accesibilidad**: AA mínimo
- **¿Se adapta a pantallas pequeñas?**: sí

## Calidad
- **Nivel de tests**: amplio
- **Integración continua**: GitHub Actions
- **Cómo y dónde se despliega**: VPS
- **Licencia**: privada
- **Presupuesto para APIs y hosting**: gratis

## Trabajo con IA
- **Cuánto debe preguntar la IA**: equilibrado
- **Idioma de los símbolos y de los comentarios**: Castellano

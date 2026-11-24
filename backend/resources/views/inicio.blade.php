<!DOCTYPE html>
<html lang="es" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="TFlix, un lugar para descubrir y disfrutar de películas y series sin complicaciones.">
    <meta name="theme-color" content="#141514">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" type="image/png" sizes="192x192" href="/iconos/icono-192.png">
    <link rel="apple-touch-icon" href="/iconos/apple-touch-icon.png">
    <title>TFlix · Tu próxima historia empieza aquí</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <main>
        <div id="aplicacion-catalogo"><p>Activa JavaScript para consultar el catálogo de TFlix: películas y series, con sus fuentes y reproducción en streaming.</p></div>
        <section class="seccion creditos" aria-labelledby="titulo-creditos">
            <h2 id="titulo-creditos">Créditos</h2>
            <a href="https://www.themoviedb.org"><img class="logo-tmdb" src="https://files.readme.io/29c6fee-blue_short.svg" alt="The Movie Database (TMDB)"></a>
            <p lang="en">This product uses the TMDB API but is not endorsed or certified by TMDB.</p>
            <p>Datos e imágenes proporcionados por <a href="https://www.themoviedb.org">TMDB</a>.</p>
        </section>
    </main>
    <footer class="pie"><span class="marca">TFLIX</span><span>Tu próxima historia empieza aquí.</span></footer>
</body>
</html>

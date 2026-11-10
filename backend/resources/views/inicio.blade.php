<!DOCTYPE html>
<html lang="es" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="TFlix, un lugar para descubrir y disfrutar de películas y series sin complicaciones.">
    <title>TFlix · Tu próxima historia empieza aquí</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <header class="cabecera">
        <a class="marca" href="/" aria-label="TFlix, inicio"><span class="marca-icono" aria-hidden="true">▶</span> TFlix<span class="marca-punto" aria-hidden="true">.</span></a>
        <a class="enlace-cabecera" href="#como-funciona">Conoce TFlix <span aria-hidden="true">↗</span></a>
        <a class="enlace-cabecera" href="#catalogo">Catálogo <span aria-hidden="true">↗</span></a>
        <a class="enlace-cabecera" href="#comunidad">Comunidad <span aria-hidden="true">↗</span></a>
    </header>

    <main>
        <section class="portada" aria-labelledby="titulo-principal">
            <div class="portada-texto">
                <p class="etiqueta"><span class="indicador" aria-hidden="true">●</span> TU ESPACIO DE ENTRETENIMIENTO</p>
                <h1 id="titulo-principal">Buenas historias.<br><span>Sin complicaciones.</span></h1>
                <p class="descripcion">Películas y series, más cerca de ti. TFlix está creando un espacio sencillo para descubrir lo que te apetece ver.</p>
                <a class="boton" href="#como-funciona">Descubre TFlix <span aria-hidden="true">↓</span></a>
                <p class="nota">Una nueva forma de encontrar tu próxima historia.</p>
            </div>
            <div class="composicion" aria-hidden="true">
                <div class="cartel cartel-fondo"><span>PARA CADA<br>ESTADO DE ÁNIMO</span><strong>Historias<br>que conectan.</strong><span>TFLIX · SERIES Y PELÍCULAS</span></div>
                <div class="cartel cartel-frontal"><span>UNA HISTORIA A LA VEZ</span><div class="simbolo-reproducir">▶</div><strong>Tu próxima<br>gran historia.</strong><span>DESCUBRE ALGO NUEVO &nbsp; ↗</span></div>
                <div class="sello"><span>✦</span> HECHO PARA<br>DISFRUTAR</div>
            </div>
        </section>

        <section class="seccion" id="como-funciona" aria-labelledby="titulo-como">
            <div class="seccion-cabecera"><div><p class="etiqueta">TODO EN UN SOLO LUGAR</p><h2 id="titulo-como">Tu tiempo, tus historias.</h2></div><p>Menos vueltas, más momentos para disfrutar.</p></div>
            <div class="ventajas">
                <article class="ventaja"><span class="numero">01 / DESCUBRE</span><span class="icono" aria-hidden="true">✳</span><h3>Encuentra inspiración</h3><p>Un espacio pensado para descubrir películas y series que van contigo.</p></article>
                <article class="ventaja"><span class="numero">02 / ELIGE</span><span class="icono" aria-hidden="true">◇</span><h3>Todo más sencillo</h3><p>La información que necesitas, presentada de forma clara y sin complicaciones.</p></article>
                <article class="ventaja"><span class="numero">03 / DISFRUTA</span><span class="icono" aria-hidden="true">▷</span><h3>Hazlo a tu manera</h3><p>Dedica menos tiempo a buscar y más tiempo a disfrutar de cada historia.</p></article>
            </div>
            <p class="aviso"><span aria-hidden="true">✦</span> Estamos preparando TFlix. La reproducción estará disponible más adelante.</p>
        </section>
        <section class="seccion" id="catalogo" aria-labelledby="titulo-catalogo">
            <div class="seccion-cabecera"><div><p class="etiqueta">DESCUBRE TU PRÓXIMA HISTORIA</p><h2 id="titulo-catalogo">Películas y series</h2></div></div>
            <div id="aplicacion-catalogo"><p>Activa JavaScript para consultar el catálogo.</p></div>
        </section>
        <section class="seccion" id="comunidad" aria-labelledby="titulo-comunidad">
            <div class="seccion-cabecera"><div><p class="etiqueta">COMPARTE TUS HISTORIAS</p><h2 id="titulo-comunidad">Comunidad</h2></div></div>
            <div id="aplicacion-comunidad"><p>Activa JavaScript para utilizar la comunidad.</p></div>
        </section>
        <section class="seccion creditos" aria-labelledby="titulo-creditos">
            <h2 id="titulo-creditos">Créditos</h2>
            <a href="https://www.themoviedb.org"><img class="logo-tmdb" src="https://files.readme.io/29c6fee-blue_short.svg" alt="The Movie Database (TMDB)"></a>
            <p lang="en">This product uses the TMDB API but is not endorsed or certified by TMDB.</p>
            <p>Datos e imágenes proporcionados por <a href="https://www.themoviedb.org">TMDB</a>.</p>
        </section>
    </main>
    <footer class="pie"><span class="marca">TFlix<span class="marca-punto">.</span></span><span>Tu próxima historia empieza aquí.</span><span>HECHO PARA LOS AMANTES DE LAS HISTORIAS</span></footer>
</body>
</html>

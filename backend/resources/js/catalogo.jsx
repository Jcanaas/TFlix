import React, { useEffect, useRef, useState } from 'react';

const urlPoster = (poster) => typeof poster === 'string' && /^\/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)$/i.test(poster)
    ? `https://image.tmdb.org/t/p/w342${poster}` : null;

const estadosProveedor = { ok: 'disponible', sin_configurar: 'sin configurar', credenciales_invalidas: 'credenciales no válidas', limite_excedido: 'límite de consultas alcanzado', no_disponible: 'no disponible', respuesta_invalida: 'respuesta no válida' };

// Traduce los fallos del catálogo a mensajes comprensibles: la clave ausente no se arregla reintentando.
const falloCatalogo = (estado, mensaje, porDefecto) => (estado === 503
    ? { texto: 'Falta la clave del catálogo: TFlix no puede mostrar películas y series hasta que quien lo administra la configure.', reintento: false }
    : { texto: mensaje || porDefecto, reintento: true });

function Reproduccion({ referencia }) {
    const [estado, setEstado] = useState({ preparando: true });
    const [indice, setIndice] = useState('');
    const [estadoVideo, setEstadoVideo] = useState('');
    const detenerRef = useRef(null);

    useEffect(() => {
        let vigente = true;
        let detenida = false;
        let id;
        let token;
        let temporizador;
        const controlador = new AbortController();
        const eliminar = () => {
            if (!id || !token) return;
            const ruta = `/reproducciones/${encodeURIComponent(id)}`;
            id = null;
            fetch(ruta, { method: 'DELETE', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token }, credentials: 'same-origin', keepalive: true }).catch(() => {});
        };
        // Parar y cerrar: corta el vídeo y libera la reproducción para que la descarga no siga en segundo plano.
        const detener = () => {
            if (detenida) return;
            detenida = true;
            clearTimeout(temporizador);
            eliminar();
            setIndice('');
            setEstadoVideo('');
            setEstado({ detenida: true });
        };
        detenerRef.current = detener;
        // Al cerrar la pestaña o salir de la página no hay desmontaje: liberar antes de que la página desaparezca.
        window.addEventListener('pagehide', detener);
        async function iniciar() {
            try {
                const csrf = await fetch('/comunidad/csrf', { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controlador.signal });
                const datosCsrf = await csrf.json();
                if (!csrf.ok || typeof datosCsrf.csrf_token !== 'string' || !datosCsrf.csrf_token) throw new Error();
                token = datosCsrf.csrf_token;
                if (!vigente || detenida) return;
                // No se aborta la creación: una respuesta tardía permite eliminar el recurso creado.
                const respuesta = await fetch('/reproducciones', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, credentials: 'same-origin', body: JSON.stringify({ referencia }), keepalive: true });
                if (!respuesta.ok) {
                    // El estado HTTP distingue la causa; se explica en palabras llanas qué puede hacer quien usa TFlix.
                    const textos = {
                        503: 'La reproducción no está disponible ahora mismo: el servicio de streaming está detenido o sin configurar. Avisa a quien administra TFlix.',
                        502: 'No se pudo iniciar la reproducción. Vuelve a intentarlo en unos momentos.',
                        404: 'Esta fuente ya no está disponible. Busca las fuentes de nuevo y elige otra.',
                        409: 'Ya hay una reproducción en marcha en esta sesión. Detenla antes de empezar otra.',
                        413: 'Este torrent es demasiado grande para reproducirlo.',
                        422: 'La solicitud de reproducción no es válida. Busca las fuentes de nuevo y elige otra.',
                    };
                    const fallo = await respuesta.json().catch(() => null);
                    throw new Error(textos[respuesta.status] || (typeof fallo?.error === 'string' && fallo.error ? fallo.error : 'No se pudo iniciar la reproducción. Vuelve a intentarlo.'));
                }
                const datos = await respuesta.json();
                if (!datos || !/^[A-Za-z0-9_-]+$/.test(String(datos.id ?? ''))) throw new Error('La respuesta de la reproducción no es válida.');
                id = String(datos.id);
                if (!vigente || detenida) { eliminar(); return; }
                await consultar();
            } catch (error) {
                if (vigente && !detenida) setEstado({ error: error instanceof TypeError ? 'No se pudo conectar con el servidor de TFlix. Comprueba tu conexión y vuelve a intentarlo.' : (error.message || 'No se pudo iniciar la reproducción. Vuelve a intentarlo.') });
            }
        }
        async function consultar() {
            try {
                const respuesta = await fetch(`/reproducciones/${encodeURIComponent(id)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controlador.signal });
                const datos = await respuesta.json();
                if (!respuesta.ok || !datos || !['preparando', 'listo', 'sin_video', 'error'].includes(datos.estado) || !Array.isArray(datos.videos) || !Number.isFinite(datos.progreso) || datos.progreso < 0 || datos.progreso > 1 || ![datos.descargados, datos.velocidad, datos.pares].every((valor) => Number.isFinite(valor) && valor >= 0)) throw new Error();
                if (!vigente || detenida) return;
                const videos = datos.videos.filter((video) => video && Number.isSafeInteger(video.indice) && video.indice >= 0 && Number.isFinite(video.tamano) && video.tamano > 0 && typeof video.tipo === 'string' && /^[\w.+-]+(?:\/[\w.+-]+)?$/.test(video.tipo));
                if (datos.estado === 'error' || datos.estado === 'sin_video' || (datos.estado === 'listo' && !videos.length)) {
                    setEstado({ error: datos.estado === 'error' ? 'No se pudo preparar el vídeo.' : 'No se encontró ningún vídeo válido.' });
                    eliminar();
                    return;
                }
                setEstado((actual) => ({ ...actual, preparando: false, datos, videos, id }));
                if (datos.estado === 'listo' && videos.length === 1) setIndice(String(videos[0].indice));
                temporizador = setTimeout(consultar, 2000);
            } catch {
                if (vigente && !detenida) { setEstado({ error: 'No se pudo consultar el estado de reproducción.' }); eliminar(); }
            }
        }
        iniciar();
        return () => { vigente = false; detenerRef.current = null; window.removeEventListener('pagehide', detener); clearTimeout(temporizador); controlador.abort(); eliminar(); };
    }, [referencia]);

    const datos = estado.datos;
    return <section className="catalogo-reproduccion" aria-label="Reproducción">
        <h4>Reproducción</h4>
        <div role="status" aria-live="polite">{estado.detenida ? 'Reproducción detenida. La descarga se ha detenido y no continúa en segundo plano.' : estado.preparando ? 'Iniciando reproducción…' : datos?.estado === 'preparando' ? 'Preparando el vídeo; puede tardar varios minutos.' : datos?.estado === 'listo' ? (estadoVideo === 'esperando' ? 'Esperando datos para reproducir; puede tardar varios minutos.' : estadoVideo === 'reproduciendo' ? 'Reproduciendo vídeo.' : 'Vídeo preparado.') : ''}</div>
        {datos && <p>Descarga global: {Math.round(datos.progreso * 100)} % · Descargados: {datos.descargados} bytes · Velocidad: {datos.velocidad} bytes/s · Pares: {datos.pares}. El porcentaje global no garantiza que los datos necesarios para reproducir estén disponibles.</p>}
        {estado.error && <p role="alert" className="catalogo-error">{estado.error}</p>}
        {!estado.detenida && !estado.error && <button type="button" onClick={() => detenerRef.current?.()}>Parar la reproducción</button>}
        {datos?.estado === 'listo' && estado.videos.length > 1 && <label>Elige un vídeo
            <select value={indice} onChange={(evento) => setIndice(evento.target.value)}>
                <option value="">Selecciona un vídeo</option>
                {estado.videos.map((video) => <option key={video.indice} value={video.indice}>Vídeo {video.indice} · {video.tipo} · {video.tamano} bytes</option>)}
            </select>
        </label>}
        {datos?.estado === 'listo' && indice !== '' && <video controls src={`/reproducciones/${encodeURIComponent(estado.id)}/video/${encodeURIComponent(indice)}`} onLoadStart={() => setEstadoVideo('esperando')} onWaiting={() => setEstadoVideo('esperando')} onPlaying={() => setEstadoVideo('reproduciendo')} onPause={() => setEstadoVideo('')} onEnded={() => setEstadoVideo('')} onError={() => { setEstadoVideo(''); setEstado((actual) => ({ ...actual, error: 'No se pudo reproducir este vídeo en el navegador.' })); }}>Tu navegador no permite reproducir vídeo.</video>}
    </section>;
}

function Fuentes({ datos, temporada, episodio }) {
    const [busqueda, setBusqueda] = useState(0);
    const [estado, setEstado] = useState({});
    const [reproduccion, setReproduccion] = useState(null);
    const secuencia = useRef(0);
    const disponible = datos.tipo === 'pelicula' || (temporada !== '' && episodio !== '');

    useEffect(() => {
        if (!busqueda || !disponible) return;
        const controlador = new AbortController();
        let vigente = true;
        setEstado({ cargando: true });
        async function cargar() {
            try {
                const parametros = new URLSearchParams({ tipo: datos.tipo, id: String(datos.id), nombre: datos.titulo });
                if (datos.tipo === 'serie') {
                    parametros.set('temporada', temporada);
                    parametros.set('episodio', episodio);
                }
                const respuesta = await fetch(`/catalogo/fuentes?${parametros}`, { headers: { Accept: 'application/json' }, signal: controlador.signal });
                const resultado = await respuesta.json();
                if (!respuesta.ok) throw new Error(typeof resultado?.error === 'string' && resultado.error ? resultado.error : 'No se pudieron buscar fuentes.');
                if (!resultado || !Array.isArray(resultado.fuentes) || !Array.isArray(resultado.proveedores) || resultado.fuentes.some((fuente) => !fuente || typeof fuente.nombre !== 'string' || typeof fuente.proveedor !== 'string') || resultado.proveedores.some((proveedor) => !proveedor || typeof proveedor.nombre !== 'string' || typeof proveedor.estado !== 'string')) throw new Error('La respuesta de fuentes no es válida.');
                if (vigente) setEstado({ datos: resultado });
            } catch (error) {
                if (vigente) setEstado({ error: error instanceof TypeError ? 'No se pudo conectar para buscar fuentes.' : (error.message || 'No se pudieron buscar fuentes.') });
            }
        }
        cargar();
        return () => { vigente = false; controlador.abort(); };
    }, [busqueda, disponible, datos.tipo, datos.id, datos.titulo, temporada, episodio]);

    return <section className="catalogo-fuentes" aria-label="Fuentes disponibles">
        <button type="button" disabled={!disponible || estado.cargando} onClick={() => { setReproduccion(null); setBusqueda((valor) => valor + 1); }}>Buscar fuentes</button>
        {!disponible && <p>Selecciona una temporada y un episodio para buscar fuentes.</p>}
        <div role="status" aria-live="polite">{estado.cargando ? 'Buscando fuentes…' : estado.datos ? `${estado.datos.fuentes.length} fuentes encontradas.` : ''}</div>
        {estado.error && <p role="alert" className="catalogo-error">{estado.error}</p>}
        {estado.datos && <>
            {!estado.datos.proveedores.length ? <p>No hay proveedores disponibles.</p> : <div>
                <h4>Estado de los proveedores</h4>
                <ul className="catalogo-proveedores">{estado.datos.proveedores.map((proveedor, indice) => <li key={indice}>{proveedor.nombre || 'Proveedor desconocido'}: {estadosProveedor[proveedor.estado] || 'estado desconocido'}</li>)}</ul>
            </div>}
            <p>El idioma y la calidad son etiquetas aproximadas y pueden ser incorrectas.</p>
            {!estado.datos.fuentes.length ? <p>{estado.datos.proveedores.some((proveedor) => proveedor.estado === 'ok')
                ? 'No se encontraron fuentes para este título. Puedes probar con otro título o episodio.'
                : 'No se encontraron fuentes porque los proveedores de torrents no están disponibles o no están configurados. Avisa a quien administra TFlix.'}</p>
                : <ul className="catalogo-fuentes-lista">{estado.datos.fuentes.map((fuente, indice) => <li key={indice}>
                <strong>{fuente.nombre || 'Nombre desconocido'}</strong>
                <p>Proveedor: {fuente.proveedor || 'desconocido'}</p>
                <p>Idioma aproximado: {typeof fuente.idioma === 'string' && fuente.idioma.trim() ? fuente.idioma : 'desconocido'} · Calidad aproximada: {typeof fuente.calidad === 'string' && fuente.calidad.trim() ? fuente.calidad : 'desconocida'}</p>
                {typeof fuente.referencia === 'string' && fuente.referencia.trim() && <button type="button" onClick={() => setReproduccion({ referencia: fuente.referencia, clave: ++secuencia.current })}>Reproducir</button>}
            </li>)}</ul>}
        </>}
        {reproduccion && <Reproduccion key={reproduccion.clave} referencia={reproduccion.referencia} />}
    </section>;
}

function Detalle({ seleccion, volver }) {
    const [estado, setEstado] = useState({ cargando: true });
    const [intento, setIntento] = useState(0);
    const [temporada, setTemporada] = useState('');
    const [episodio, setEpisodio] = useState('');
    const [capitulos, setCapitulos] = useState({});
    const [intentoCapitulos, setIntentoCapitulos] = useState(0);
    const volverRef = useRef(null);

    useEffect(() => { volverRef.current?.focus(); }, []);

    useEffect(() => {
        const controlador = new AbortController();
        let vigente = true;
        setEstado({ cargando: true });
        async function cargar() {
            try {
                const respuesta = await fetch(`/catalogo/detalle/${seleccion.tipo}/${encodeURIComponent(seleccion.id)}`, { headers: { Accept: 'application/json' }, signal: controlador.signal });
                const datos = await respuesta.json();
                if (!respuesta.ok) {
                    const fallo = falloCatalogo(respuesta.status, typeof datos?.error === 'string' && datos.error ? datos.error : '', 'No se pudo cargar el detalle.');
                    throw Object.assign(new Error(fallo.texto), { sinReintento: !fallo.reintento });
                }
                if (!datos || datos.tipo !== seleccion.tipo || String(datos.id) !== String(seleccion.id) || typeof datos.titulo !== 'string' || !Array.isArray(datos.temporadas) || datos.temporadas.some((item) => !item || !Number.isInteger(item.numero) || (item.nombre !== null && typeof item.nombre !== 'string'))) throw new Error('La respuesta del detalle no es válida.');
                if (vigente) setEstado({ datos });
            } catch (error) {
                if (vigente) setEstado({ error: error instanceof TypeError ? 'No se pudo conectar con el catálogo.' : (error.message || 'No se pudo cargar el detalle.'), sinReintento: error.sinReintento === true });
            }
        }
        cargar();
        return () => { vigente = false; controlador.abort(); };
    }, [seleccion, intento]);

    useEffect(() => {
        if (temporada === '') return;
        const controlador = new AbortController();
        let vigente = true;
        setCapitulos({ cargando: true });
        async function cargar() {
            try {
                const respuesta = await fetch(`/catalogo/detalle/serie/${encodeURIComponent(seleccion.id)}/temporadas/${encodeURIComponent(temporada)}`, { headers: { Accept: 'application/json' }, signal: controlador.signal });
                const datos = await respuesta.json();
                if (!respuesta.ok) {
                    const fallo = falloCatalogo(respuesta.status, typeof datos?.error === 'string' && datos.error ? datos.error : '', 'No se pudieron cargar los episodios.');
                    throw Object.assign(new Error(fallo.texto), { sinReintento: !fallo.reintento });
                }
                if (!datos || String(datos.numero) !== temporada || !Array.isArray(datos.episodios) || datos.episodios.some((item) => !item || !Number.isInteger(item.numero) || (item.nombre !== null && typeof item.nombre !== 'string'))) throw new Error('La respuesta de episodios no es válida.');
                if (vigente) setCapitulos({ datos });
            } catch (error) {
                if (vigente) setCapitulos({ error: error instanceof TypeError ? 'No se pudo conectar con el catálogo.' : (error.message || 'No se pudieron cargar los episodios.'), sinReintento: error.sinReintento === true });
            }
        }
        cargar();
        return () => { vigente = false; controlador.abort(); };
    }, [seleccion, temporada, intentoCapitulos]);

    const datos = estado.datos;
    const poster = datos && urlPoster(datos.poster);
    const nombreTemporada = datos?.temporadas.find((item) => String(item.numero) === temporada)?.nombre;
    const nombreEpisodio = capitulos.datos?.episodios.find((item) => String(item.numero) === episodio)?.nombre;

    return <section className="catalogo-detalle" aria-label="Detalle del catálogo">
        <button ref={volverRef} type="button" onClick={volver}>Volver a resultados</button>
        <div role="status" aria-live="polite">{estado.cargando ? 'Cargando detalle…' : ''}</div>
        {estado.error && <div role="alert" className="catalogo-error"><p>{estado.error}</p>{!estado.sinReintento && <button type="button" onClick={() => setIntento(intento + 1)}>Volver a intentar</button>}</div>}
        {datos && <>
            <div className="catalogo-detalle-contenido">
                {poster ? <img src={poster} alt={`Póster de ${datos.titulo}`} /> : <p>Póster no disponible</p>}
                <div className="catalogo-detalle-texto">
                    <h3>{datos.titulo}</h3>
                    <p>{datos.tipo === 'serie' ? 'Serie' : 'Película'} · {typeof datos.fecha_estreno === 'string' && /^\d{4}/.test(datos.fecha_estreno) ? datos.fecha_estreno.slice(0, 4) : 'Año desconocido'}</p>
                    <h4>Sinopsis</h4><p>{typeof datos.sinopsis === 'string' && datos.sinopsis.trim() ? datos.sinopsis : 'Sinopsis no disponible.'}</p>
                </div>
            </div>
            {datos.tipo === 'serie' && <div className="catalogo-detalle-seleccion">
                {datos.temporadas.length ? <label>Temporada
                    <select value={temporada} onChange={(evento) => { setTemporada(evento.target.value); setEpisodio(''); setCapitulos({}); }}>
                        <option value="">Selecciona una temporada</option>
                        {datos.temporadas.map((item) => <option key={item.numero} value={item.numero}>{item.nombre || `Temporada ${item.numero}`}</option>)}
                    </select>
                </label> : <p>No hay temporadas disponibles.</p>}
                <div role="status" aria-live="polite">{capitulos.cargando ? 'Cargando episodios…' : capitulos.datos && !capitulos.datos.episodios.length ? 'No hay episodios disponibles para esta temporada.' : ''}</div>
                {capitulos.error && <div role="alert" className="catalogo-error"><p>{capitulos.error}</p>{!capitulos.sinReintento && <button type="button" onClick={() => setIntentoCapitulos(intentoCapitulos + 1)}>Volver a intentar</button>}</div>}
                {capitulos.datos?.episodios.length > 0 && <label>Episodio
                    <select value={episodio} onChange={(evento) => setEpisodio(evento.target.value)}>
                        <option value="">Selecciona un episodio</option>
                        {capitulos.datos.episodios.map((item) => <option key={item.numero} value={item.numero}>{item.numero}. {item.nombre || `Episodio ${item.numero}`}</option>)}
                    </select>
                </label>}
                <p role="status" aria-live="polite">{temporada === '' ? 'Ninguna temporada seleccionada.' : `Temporada seleccionada: ${nombreTemporada || temporada}. ${episodio === '' ? 'Ningún episodio seleccionado.' : `Episodio seleccionado: ${nombreEpisodio || episodio}.`}`}</p>
            </div>}
            <Fuentes key={`${datos.tipo}-${datos.id}-${temporada}-${episodio}`} datos={datos} temporada={temporada} episodio={episodio} />
        </>}
    </section>;
}

export default function Catalogo() {
    const [pagina, setPagina] = useState(1);
    const [intento, setIntento] = useState(0);
    const [estado, setEstado] = useState({ cargando: true });
    const [vista, setVista] = useState('populares');
    const [texto, setTexto] = useState('');
    const [consulta, setConsulta] = useState('');
    const [tipo, setTipo] = useState('todos');
    const [seleccion, setSeleccion] = useState(null);
    const origenRef = useRef(null);

    useEffect(() => {
        const controlador = new AbortController();
        let vigente = true;
        if (vista === 'buscar' && !consulta) {
            setEstado({});
            return () => { vigente = false; controlador.abort(); };
        }
        setEstado({ cargando: true });

        async function cargar() {
            try {
                const parametros = new URLSearchParams({ pagina: String(pagina) });
                if (vista === 'buscar') parametros.set('consulta', consulta);
                const ruta = vista === 'populares' ? 'peliculas' : vista;
                const respuesta = await fetch(`/catalogo/${ruta}?${parametros}`, {
                    headers: { Accept: 'application/json' }, signal: controlador.signal,
                });
                const datos = await respuesta.json();
                if (!respuesta.ok) {
                    const fallo = falloCatalogo(respuesta.status, typeof datos?.error === 'string' && datos.error ? datos.error : '', 'No se pudo cargar el catálogo.');
                    throw Object.assign(new Error(fallo.texto), { sinReintento: !fallo.reintento });
                }
                const resultados = vista === 'populares' ? datos.peliculas : datos.resultados;
                if (!Array.isArray(resultados) || !Number.isInteger(datos.total_paginas) || datos.total_paginas < 0 || !Number.isInteger(datos.total_resultados) || datos.total_resultados < 0 || resultados.some((item) => !item || typeof item.titulo !== 'string' || (vista !== 'populares' && !['pelicula', 'serie'].includes(item.tipo)))) throw new Error('La respuesta del catálogo no es válida.');
                datos.resultados = resultados;
                if (vigente) setEstado({ datos });
            } catch (error) {
                if (vigente) setEstado({ error: error instanceof TypeError ? 'No se pudo conectar con el catálogo.' : (error.message || 'No se pudo cargar el catálogo.'), sinReintento: error.sinReintento === true });
            }
        }
        cargar();
        return () => { vigente = false; controlador.abort(); };
    }, [pagina, intento, vista, consulta]);

    const datos = estado.datos;
    const ultimaPagina = datos ? Math.min(datos.total_paginas, 500) : 0;
    const resultados = datos ? datos.resultados.filter((item) => tipo === 'todos' || (vista === 'populares' ? tipo === 'pelicula' : item.tipo === tipo)) : [];

    function cambiarVista(nuevaVista) {
        setPagina(1);
        setTipo('todos');
        setVista(nuevaVista);
    }

    function buscar(evento) {
        evento.preventDefault();
        const nuevaConsulta = texto.trim();
        if (!nuevaConsulta) return;
        setPagina(1);
        setTipo('todos');
        setConsulta(nuevaConsulta);
        setVista('buscar');
    }

    return <div className="catalogo">
        {seleccion && <Detalle seleccion={seleccion} volver={() => { setSeleccion(null); requestAnimationFrame(() => origenRef.current?.focus()); }} />}
        <div className="catalogo-vista" hidden={!!seleccion}>
        <nav className="catalogo-controles" aria-label="Explorar catálogo">
            <button type="button" aria-pressed={vista === 'populares'} onClick={() => cambiarVista('populares')}>Películas populares</button>
            <button type="button" aria-pressed={vista === 'tendencias'} onClick={() => cambiarVista('tendencias')}>Tendencias</button>
        </nav>
        <form className="catalogo-busqueda" onSubmit={buscar} role="search">
            <label htmlFor="catalogo-consulta">Buscar películas y series por nombre</label>
            <div className="catalogo-controles"><input id="catalogo-consulta" type="search" value={texto} onChange={(evento) => setTexto(evento.target.value)} required /><button type="submit">Buscar</button></div>
        </form>
        {vista !== 'populares' && <label className="catalogo-filtro">Filtrar esta página por tipo
            <select value={tipo} onChange={(evento) => setTipo(evento.target.value)}><option value="todos">Películas y series</option><option value="pelicula">Películas</option><option value="serie">Series</option></select>
        </label>}
        <div role="status" aria-live="polite">{estado.cargando ? 'Cargando catálogo…' : datos && !datos.resultados.length ? 'No hay películas ni series en esta página.' : datos && !resultados.length ? 'No hay resultados de este tipo en esta página.' : datos ? `${resultados.length} resultados en esta página.` : vista === 'buscar' ? 'Introduce un nombre para buscar.' : ''}</div>
        {estado.error && <div role="alert" className="catalogo-error"><p>{estado.error}</p>{!estado.sinReintento && <button type="button" onClick={() => setIntento(intento + 1)}>Volver a intentar</button>}</div>}
        {resultados.length > 0 && <ul className="catalogo-lista">{resultados.map((pelicula) => {
            const poster = urlPoster(pelicula.poster);
            return <li key={`${pelicula.tipo || 'pelicula'}-${pelicula.id}`}><article className="catalogo-tarjeta">
                {poster && <img src={poster} alt="" loading="lazy" />}
                <div><h3>{pelicula.titulo}</h3><p>{pelicula.tipo === 'serie' ? 'Serie' : 'Película'}</p><p>{pelicula.fecha_estreno || 'Fecha de estreno desconocida'}</p><button type="button" aria-label={`Ver detalle de ${pelicula.titulo}`} onClick={(evento) => { origenRef.current = evento.currentTarget; setSeleccion({ tipo: pelicula.tipo || 'pelicula', id: pelicula.id }); }}>Ver detalle</button></div>
            </article></li>;
        })}</ul>}
        {datos && ultimaPagina > 1 && <nav className="catalogo-paginacion" aria-label="Paginación del catálogo">
            <button type="button" disabled={pagina <= 1} onClick={() => setPagina(pagina - 1)}>Anterior</button>
            <span>Página {pagina} de {ultimaPagina}</span>
            <button type="button" disabled={pagina >= ultimaPagina} onClick={() => setPagina(pagina + 1)}>Siguiente</button>
        </nav>}
        </div>
    </div>;
}

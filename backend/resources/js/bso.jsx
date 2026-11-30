import React, { useEffect, useRef, useState } from 'react';
import { Icono } from './iconos.jsx';
import { urlPosterPequeno } from './almacen.js';

// Pestaña «BSO»: busca la banda sonora de una película y reproduce cada pista ENTERA con su audio oficial de YouTube
// (se acepta solo el vídeo cuyo título y duración coinciden con la pista del álbum). Si no hay audio oficial, suena el fragmento de 30 s de Apple Music.
const minutos = (ms) => (Number.isFinite(ms) ? `${Math.floor(ms / 60000)}:${String(Math.floor((ms % 60000) / 1000)).padStart(2, '0')}` : '');
const segundos = (s) => minutos(s * 1000);
const SUGERENCIAS = ['Dune', 'Interstellar', 'Gladiator', 'El señor de los anillos', 'Inception', 'Star Wars'];

async function pedir(ruta) {
    let respuesta;
    try { respuesta = await fetch(ruta, { headers: { Accept: 'application/json' } }); } catch { throw new Error('No se pudo conectar. Revisa tu conexión.'); }
    const datos = await respuesta.json().catch(() => ({}));
    if (!respuesta.ok) { const fallo = new Error(datos.error ?? 'No se pudo cargar la música. Prueba de nuevo en un rato.'); fallo.estado = respuesta.status; throw fallo; }
    return datos;
}

// API de reproductor de YouTube: se carga una sola vez.
let promesaYoutube = null;
function cargarYoutube() {
    if (window.YT?.Player) return Promise.resolve(window.YT);
    promesaYoutube ??= new Promise((resolver, rechazar) => {
        const previa = window.onYouTubeIframeAPIReady;
        window.onYouTubeIframeAPIReady = () => { previa?.(); resolver(window.YT); };
        const guion = document.createElement('script');
        guion.src = 'https://www.youtube.com/iframe_api';
        guion.onerror = () => { promesaYoutube = null; rechazar(new Error('No se pudo cargar YouTube.')); };
        document.head.append(guion);
    });
    return promesaYoutube;
}

function TarjetaAlbum({ a, abrir }) {
    return <button type="button" className="bso-album" onClick={() => abrir(a.id)} title={a.motivo}>
        {a.portada ? <img src={a.portada} alt="" loading="lazy" /> : <span className="bso-sin-portada" aria-hidden="true"><Icono nombre="musica" /></span>}
        <span>
            <strong>{a.nombre}</strong>
            <small>{a.artista}{a.anio ? ` · ${a.anio}` : ''}{a.pistas ? ` · ${a.pistas} ${a.pistas === 1 ? 'pista' : 'pistas'}` : ''}</small>
            <span className="bso-insignias">
                <em className={a.verificada ? 'bso-insignia bso-verificada' : 'bso-insignia'}>{a.verificada ? 'Verificada' : 'Posible coincidencia'}</em>
                {a.clase === 'canciones' && <em className="bso-insignia">Canciones de la película</em>}
            </span>
        </span>
        <span className="bso-tocar" aria-hidden="true"><Icono nombre="reproducir" /></span>
    </button>;
}

export default function Bso({ consultaInicial = '', obraInicial = null }) {
    const [texto, setTexto] = useState(consultaInicial);
    const [resultados, setResultados] = useState(null);   // { obras, albumes, aviso }: null mientras no se ha buscado
    const [obra, setObra] = useState(null);                // { obra, albumes }: la película o serie elegida y sus álbumes
    const [abierto, setAbierto] = useState(null);   // { album, pistas }
    const [cargando, setCargando] = useState(false);
    const [error, setError] = useState('');
    const [actual, setActual] = useState(-1);
    const [modo, setModo] = useState('');            // 'completo' (YouTube) | 'fragmento' (Apple Music, 30 s)
    const [sonando, setSonando] = useState(false);
    const [preparando, setPreparando] = useState(-1);
    const [avance, setAvance] = useState(0);
    const [tiempo, setTiempo] = useState(0);        // segundos reproducidos
    const [total, setTotal] = useState(0);          // duración de lo que suena, en segundos
    const audio = useRef(null);
    const contenedor = useRef(null);
    const reproductor = useRef(null);
    const resueltas = useRef(new Map());              // pista → audio oficial ya buscado (o null si no hay)
    const peticion = useRef(0);                       // descarta respuestas de una pista que ya no es la elegida
    const actualRef = useRef(-1);                     // pista en curso, legible desde los eventos de YouTube
    const ultimo = useRef({});                        // funciones de la última renderización, para los eventos de YouTube

    useEffect(() => { if (obraInicial) abrirObra(obraInicial); else if (consultaInicial.trim().length >= 2) buscar(consultaInicial); }, []);
    useEffect(() => { ultimo.current = { alTerminar }; });
    useEffect(() => () => { audio.current?.pause(); destruirYoutube(); }, []);
    useEffect(() => {   // la barra de avance del audio de YouTube se consulta cada medio segundo
        if (modo !== 'completo' || !sonando) return undefined;
        const reloj = setInterval(() => {
            const p = reproductor.current;
            const duracion = p?.getDuration?.();
            if (duracion) { setTotal(duracion); setTiempo(p.getCurrentTime()); setAvance(p.getCurrentTime() / duracion); }
        }, 500);
        return () => clearInterval(reloj);
    }, [modo, sonando]);

    // Se busca la obra (TMDB) y, aparte, álbumes por texto: si una fuente falla se enseña lo que haya y se avisa.
    async function buscar(consulta) {
        const q = consulta.trim();
        if (q.length < 2) return;
        setCargando(true); setError(''); setAbierto(null); setObra(null); parar();
        const [obras, albumes] = await Promise.allSettled([pedir(`/catalogo/buscar?consulta=${encodeURIComponent(q)}`), pedir(`/catalogo/bso?q=${encodeURIComponent(q)}`)]);
        if (obras.status === 'rejected' && albumes.status === 'rejected') { setError(obras.reason.message); setResultados(null); }
        else setResultados({
            obras: obras.status === 'fulfilled' ? obras.value.resultados.filter((r) => r.tipo === 'pelicula' || r.tipo === 'serie').slice(0, 8) : [],
            albumes: albumes.status === 'fulfilled' ? albumes.value.albumes.slice(0, 6) : [],
            aviso: obras.status === 'rejected' ? 'No se pudo consultar el catálogo de películas; solo se muestran álbumes.' : albumes.status === 'rejected' ? 'No se pudo consultar el catálogo de música; solo se muestran películas y series.' : '',
        });
        setCargando(false);
    }

    async function abrirObra({ tipo, id }) {
        setCargando(true); setError(''); setAbierto(null); parar();
        try { setObra(await pedir(`/catalogo/bso/obra/${tipo}/${id}`)); } catch (fallo) { setError(fallo.message); } finally { setCargando(false); }
    }

    async function abrirAlbum(id) {
        setCargando(true); setError(''); parar(); resueltas.current = new Map();
        try { setAbierto({ ...(await pedir(`/catalogo/bso/${id}`)), origen: obra ? 'obra' : 'resultados' }); } catch (fallo) { setError(fallo.message); } finally { setCargando(false); }
    }

    function atras() {
        parar();
        if (abierto) { setAbierto(null); return; }
        setObra(null);
    }

    function destruirYoutube() { try { reproductor.current?.destroy?.(); } catch { /* ya no existe */ } reproductor.current = null; }

    function fijarActual(indice) { actualRef.current = indice; setActual(indice); }

    function parar() {
        peticion.current += 1;
        audio.current?.pause(); destruirYoutube();
        fijarActual(-1); setModo(''); setSonando(false); setAvance(0); setTiempo(0); setTotal(0); setPreparando(-1);
    }

    async function audioOficial(indice, datos) {
        const pista = datos.pistas[indice];
        if (resueltas.current.has(pista.nombre)) return resueltas.current.get(pista.nombre);
        const consulta = new URLSearchParams({ nombre: pista.nombre, artista: pista.artista || datos.album.artista, album: datos.album.nombre, ...(pista.duracion_ms ? { duracion_ms: pista.duracion_ms } : {}) });
        try {
            const encontrado = await pedir(`/catalogo/bso/pista?${consulta}`);
            resueltas.current.set(pista.nombre, encontrado);
            return encontrado;
        } catch (fallo) {
            if (fallo.estado === 404) resueltas.current.set(pista.nombre, null);   // no existe: no se vuelve a buscar
            return null;
        }
    }

    async function ponerYoutube(id) {
        const YT = await cargarYoutube();
        if (reproductor.current) { reproductor.current.loadVideoById(id); return; }
        const hueco = document.createElement('div');   // YouTube sustituye este elemento por su iframe; React no lo gestiona
        contenedor.current.replaceChildren(hueco);
        await new Promise((listo) => {
            reproductor.current = new YT.Player(hueco, {
                videoId: id, width: '100%', height: '100%',
                playerVars: { autoplay: 1, rel: 0, playsinline: 1, modestbranding: 1 },
                events: {
                    onReady: () => listo(),
                    onStateChange: (evento) => {
                        if (evento.data === 1) setSonando(true);
                        else if (evento.data === 2) setSonando(false);
                        else if (evento.data === 0) ultimo.current.alTerminar();
                    },
                },
            });
        });
    }

    // Pulsar la pista actual la pausa o reanuda; otra pista la busca (audio oficial entero) y la reproduce.
    async function tocar(indice, datos = abierto) {
        if (!datos) return;
        if (indice === actual && modo) {
            if (modo === 'completo') { if (sonando) reproductor.current.pauseVideo(); else reproductor.current.playVideo(); }
            else if (audio.current.paused) audio.current.play().catch(() => {}); else audio.current.pause();
            return;
        }
        const turno = ++peticion.current;
        setError(''); setPreparando(indice); setAvance(0); setTiempo(0); setTotal(0);
        audio.current?.pause(); reproductor.current?.pauseVideo?.();
        const oficial = await audioOficial(indice, datos);
        if (turno !== peticion.current) return;
        setPreparando(-1); fijarActual(indice);
        if (oficial) {
            setModo('completo');
            try { await ponerYoutube(oficial.id); return; } catch { /* sin YouTube: se usa el fragmento */ }
            if (turno !== peticion.current) return;
        }
        const previa = datos.pistas[indice].vista_previa;
        if (!previa) { setModo(''); fijarActual(-1); setError('Esta pista no tiene audio disponible.'); return; }
        setModo('fragmento');
        audio.current.src = previa;
        audio.current.play().catch(() => setError('El navegador no ha permitido reproducir el audio. Pulsa de nuevo.'));
    }

    function alTerminar() {
        const indice = actualRef.current;
        if (indice >= 0 && indice + 1 < (abierto?.pistas.length ?? 0)) { tocar(indice + 1); return; }
        setModo(''); setSonando(false); setAvance(0); setTiempo(0); fijarActual(-1);
    }

    function siguiente(delta) {
        const destino = actualRef.current + delta;
        if (abierto && destino >= 0 && destino < abierto.pistas.length) tocar(destino);
    }

    function moverA(fraccion) {   // la barra de posición: salta dentro de la pista que suena
        if (modo === 'completo' && reproductor.current?.getDuration?.()) reproductor.current.seekTo(fraccion * reproductor.current.getDuration(), true);
        else if (modo === 'fragmento' && audio.current?.duration) audio.current.currentTime = fraccion * audio.current.duration;
        setAvance(fraccion);
    }

    const pista = actual >= 0 ? abierto?.pistas[actual] : null;
    
    return <div className="bso">
        <header className="bso-cabecera">
            <div>
                <h2>Bandas sonoras</h2>
                <p className="social-subtitulo">Busca una película o serie, elige la correcta y escucha su banda sonora, entera.</p>
            </div>
            <form className="directorio-buscar" role="search" onSubmit={(evento) => { evento.preventDefault(); buscar(texto); }}>
                <label htmlFor="bso-consulta" className="solo-lectores">Buscar la banda sonora de una película o serie</label>
                <Icono nombre="buscar" />
                <input id="bso-consulta" type="search" placeholder="Película, serie, compositor o pista" value={texto} maxLength={100} onChange={(evento) => setTexto(evento.target.value)} />
                <button type="submit" className="boton boton-secundario" disabled={cargando || texto.trim().length < 2}>Buscar</button>
            </form>
        </header>

        <audio ref={audio} preload="none" onPlay={() => setSonando(true)} onPause={() => setSonando(false)} onEnded={alTerminar}
            onTimeUpdate={(evento) => { const a = evento.currentTarget; if (a.duration) { setTotal(a.duration); setTiempo(a.currentTime); setAvance(a.currentTime / a.duration); } }} />

        <p role="status" className="solo-lectores">{cargando ? 'Cargando…' : pista ? `${sonando ? 'Sonando' : 'En pausa'}: ${pista.nombre}` : ''}</p>
        {error && <p className="catalogo-error" role="alert">{error}</p>}
        {cargando && !abierto && <ul className="bso-albumes" aria-hidden="true">{[0, 1, 2, 3, 4, 5].map((n) => <li key={n}><span className="esqueleto bso-esqueleto" /></li>)}</ul>}

        {/* 1 · Búsqueda: primero las obras (películas y series), luego álbumes sueltos sin verificar */}
        {!abierto && !obra && !cargando && !resultados && !error && <div className="social-vacio">
            <Icono nombre="musica" />
            <h3>¿De qué película quieres la banda sonora?</h3>
            <p>Escribe el título, elige la película correcta y verás sus bandas sonoras. También puedes buscar un compositor o una pista.</p>
            <div className="bso-sugerencias" role="group" aria-label="Ideas para buscar">{SUGERENCIAS.map((idea) => <button key={idea} type="button" onClick={() => { setTexto(idea); buscar(idea); }}>{idea}</button>)}</div>
        </div>}
        {!abierto && !obra && !cargando && resultados && <>
            {resultados.aviso && <p className="bso-aviso" role="status">{resultados.aviso}</p>}
            {resultados.obras.length === 0 && resultados.albumes.length === 0 && <div className="social-vacio">
                <Icono nombre="musica" />
                <h3>No hemos encontrado nada</h3>
                <p>Prueba con el título original de la película o con menos palabras.</p>
            </div>}
            {resultados.obras.length > 0 && <section aria-labelledby="bso-h-obras">
                <h3 id="bso-h-obras" className="bso-seccion">Películas y series</h3>
                <ul className="bso-albumes">{resultados.obras.map((o) => <li key={`${o.tipo}-${o.id}`}>
                    <button type="button" className="bso-album" onClick={() => abrirObra(o)}>
                        {urlPosterPequeno(o.poster) ? <img src={urlPosterPequeno(o.poster)} alt="" loading="lazy" className="bso-cartel" /> : <span className="bso-sin-portada bso-cartel" aria-hidden="true"><Icono nombre="musica" /></span>}
                        <span><strong>{o.titulo}</strong><small>{o.tipo === 'serie' ? 'Serie' : 'Película'}{o.fecha_estreno ? ` · ${o.fecha_estreno.slice(0, 4)}` : ''}</small></span>
                    </button>
                </li>)}</ul>
            </section>}
            {resultados.albumes.length > 0 && <section aria-labelledby="bso-h-albumes">
                <h3 id="bso-h-albumes" className="bso-seccion">Álbumes con ese nombre <span>sin verificar</span></h3>
                <ul className="bso-albumes">{resultados.albumes.map((a) => <li key={a.id}>
                    <button type="button" className="bso-album" onClick={() => abrirAlbum(a.id)}>
                        {a.portada ? <img src={a.portada} alt="" loading="lazy" /> : <span className="bso-sin-portada" aria-hidden="true"><Icono nombre="musica" /></span>}
                        <span><strong>{a.nombre}</strong><small>{a.artista}{a.anio ? ` · ${a.anio}` : ''}{a.pistas ? ` · ${a.pistas} ${a.pistas === 1 ? 'pista' : 'pistas'}` : ''}</small></span>
                        <span className="bso-tocar" aria-hidden="true"><Icono nombre="reproducir" /></span>
                    </button>
                </li>)}</ul>
            </section>}
        </>}

        {/* 2 · Obra elegida: sus bandas sonoras verificadas y las posibles coincidencias */}
        {!abierto && obra && !cargando && <section className="bso-obra" aria-label={obra.obra.titulo}>
            <button type="button" className="boton boton-secundario bso-volver" onClick={atras}><Icono nombre="atras" /> {resultados ? 'Volver a los resultados' : 'Nueva búsqueda'}</button>
            <div className="bso-ficha-obra">
                {urlPosterPequeno(obra.obra.poster) ? <img src={urlPosterPequeno(obra.obra.poster)} alt="" /> : null}
                <div>
                    <p className="bso-etiqueta">{obra.obra.tipo === 'serie' ? 'Serie' : 'Película'}{obra.obra.anio ? ` · ${obra.obra.anio}` : ''}</p>
                    <h3>{obra.obra.titulo}</h3>
                    {obra.obra.titulo_original && obra.obra.titulo_original !== obra.obra.titulo && <p className="bso-meta">{obra.obra.titulo_original}</p>}
                    {obra.obra.compositores.length > 0 && <p className="bso-meta">Música de <strong>{obra.obra.compositores.join(', ')}</strong></p>}
                </div>
            </div>
            {obra.albumes.filter((a) => a.verificada).length > 0 && <section aria-labelledby="bso-h-verificadas">
                <h3 id="bso-h-verificadas" className="bso-seccion">Bandas sonoras verificadas</h3>
                <ul className="bso-albumes">{obra.albumes.filter((a) => a.verificada).map((a) => <li key={a.id}><TarjetaAlbum a={a} abrir={abrirAlbum} /></li>)}</ul>
            </section>}
            {obra.albumes.filter((a) => !a.verificada).length > 0 && <section aria-labelledby="bso-h-posibles">
                <h3 id="bso-h-posibles" className="bso-seccion">Posibles coincidencias <span>no confirmadas</span></h3>
                <ul className="bso-albumes">{obra.albumes.filter((a) => !a.verificada).map((a) => <li key={a.id}><TarjetaAlbum a={a} abrir={abrirAlbum} /></li>)}</ul>
            </section>}
            {obra.albumes.length === 0 && <div className="social-vacio">
                <Icono nombre="musica" />
                <h3>No hemos encontrado su banda sonora</h3>
                <p>Puede que no esté publicada o que tenga otro título. Prueba a buscar el nombre del compositor.</p>
            </div>}
        </section>}

        {abierto && <section className="bso-detalle" aria-label={abierto.album.nombre}>
            <button type="button" className="boton boton-secundario bso-volver" onClick={atras}><Icono nombre="atras" /> {abierto.origen === 'obra' ? `Volver a ${obra.obra.titulo}` : 'Volver a los resultados'}</button>
            <div className="bso-hero" style={abierto.album.portada ? { '--portada': `url("${abierto.album.portada}")` } : undefined}>
                {abierto.album.portada ? <img src={abierto.album.portada} alt="" /> : <span className="bso-sin-portada" aria-hidden="true"><Icono nombre="musica" /></span>}
                <div>
                    <p className="bso-etiqueta">Banda sonora{abierto.origen === 'obra' && obra?.albumes.find((x) => x.id === abierto.album.id)?.verificada ? ' · Verificada' : abierto.origen === 'obra' ? ' · Posible coincidencia' : ''}</p>
                    <h3>{abierto.album.nombre}</h3>
                    <p className="bso-meta"><strong>{abierto.album.artista}</strong>{abierto.album.anio ? <span>{abierto.album.anio}</span> : null}<span>{abierto.pistas.length} pistas</span></p>
                    {abierto.album.enlace && <a className="bso-enlace" href={abierto.album.enlace} target="_blank" rel="noopener noreferrer">Abrir en Apple Music</a>}
                    <button type="button" className="boton boton-principal" disabled={abierto.pistas.length === 0 || preparando >= 0} onClick={() => (actual >= 0 ? tocar(actual) : tocar(0))}>
                        <Icono nombre={sonando ? 'pausa' : 'reproducir'} /> {sonando ? 'Pausar' : actual >= 0 ? 'Seguir escuchando' : 'Escuchar la banda sonora'}
                    </button>
                </div>
            </div>

            <div className="bso-cuerpo">
                <aside className="bso-lateral" aria-label="Reproductor">
                    <div className="bso-escenario">
                        <div className={modo === 'completo' ? 'bso-video' : 'bso-video bso-oculto'} aria-hidden={modo !== 'completo'}><div ref={contenedor} /></div>
                        {modo !== 'completo' && (abierto.album.portada ? <img src={abierto.album.portada} alt="" /> : <span className="bso-sin-portada" aria-hidden="true"><Icono nombre="musica" /></span>)}
                    </div>
                    <div className="bso-controles">
                        <p className="bso-ahora"><strong>{pista ? pista.nombre : 'Elige una pista'}</strong><small>{preparando >= 0 ? 'Buscando el audio oficial…' : modo === 'completo' ? 'Audio oficial completo' : modo === 'fragmento' ? 'Solo fragmento de 30 s: no hay audio oficial completo' : 'Pulsa una pista para escucharla entera'}</small></p>
                        <input type="range" className="bso-posicion" min="0" max="1000" value={Math.round(avance * 1000)} disabled={!modo} aria-label="Posición en la pista" style={{ '--avance': Math.round(avance * 100) }} onChange={(evento) => moverA(Number(evento.target.value) / 1000)} />
                        <div className="bso-tiempos" aria-hidden="true"><span>{segundos(tiempo)}</span><span>{total ? segundos(total) : pista ? minutos(pista.duracion_ms) : ''}</span></div>
                        <div className="bso-botones">
                            <button type="button" className="bso-boton" aria-label="Pista anterior" disabled={actual <= 0} onClick={() => siguiente(-1)}><Icono nombre="siguiente" className="icono-invertido" /></button>
                            <button type="button" className="bso-boton bso-boton-principal" aria-label={sonando ? 'Pausar' : 'Reproducir'} disabled={preparando >= 0} onClick={() => (actual >= 0 ? tocar(actual) : tocar(0))}><Icono nombre={sonando ? 'pausa' : 'reproducir'} /></button>
                            <button type="button" className="bso-boton" aria-label="Pista siguiente" disabled={actual < 0 || actual + 1 >= abierto.pistas.length} onClick={() => siguiente(1)}><Icono nombre="siguiente" /></button>
                        </div>
                    </div>
                </aside>

                <ol className="bso-pistas">{abierto.pistas.map((p, i) => <li key={`${p.numero}-${p.nombre}`} className={i === actual ? 'bso-actual' : undefined}>
                    <button type="button" className="bso-pista" disabled={preparando >= 0 && preparando !== i} onClick={() => tocar(i)}
                        aria-label={`${i === actual && sonando ? 'Pausar' : 'Escuchar'} ${p.nombre}`} aria-pressed={i === actual && sonando}>
                        <span className="bso-numero">
                            <span className="bso-n">{p.numero || i + 1}</span>
                            <span className="bso-accion"><Icono nombre={i === actual && sonando ? 'pausa' : 'reproducir'} /></span>
                            {i === actual && sonando && <span className="bso-ecualizador" aria-hidden="true"><i /><i /><i /></span>}
                        </span>
                        <span className="bso-nombre"><strong>{p.nombre}</strong>
                            <small>{preparando === i ? 'Buscando el audio oficial…' : i === actual && modo === 'fragmento' ? 'Solo fragmento de 30 s' : p.artista && p.artista !== abierto.album.artista ? p.artista : ''}</small></span>
                        <span className="bso-duracion">{minutos(p.duracion_ms)}</span>
                    </button>
                </li>)}</ol>
            </div>
            <p className="bso-creditos">Audio oficial de YouTube; si una pista no lo tiene, un fragmento de 30 s de Apple Music (iTunes). Datos de las pistas: Apple Music.</p>
        </section>}
    </div>;
}

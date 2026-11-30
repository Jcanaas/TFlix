import React, { useEffect, useRef, useState } from 'react';
import { Icono } from './iconos.jsx';

// Pestaña «BSO»: busca la banda sonora de una película y permite escuchar las pistas (fragmentos de 30 s de Apple Music y canciones enteras desde YouTube).
const minutos = (ms) => (Number.isFinite(ms) ? `${Math.floor(ms / 60000)}:${String(Math.floor((ms % 60000) / 1000)).padStart(2, '0')}` : '');

async function pedir(ruta) {
    let respuesta;
    try { respuesta = await fetch(ruta, { headers: { Accept: 'application/json' } }); } catch { throw new Error('No se pudo conectar. Revisa tu conexión.'); }
    const datos = await respuesta.json().catch(() => ({}));
    if (!respuesta.ok) throw new Error(datos.error ?? 'No se pudo cargar la música. Prueba de nuevo en un rato.');
    return datos;
}

export default function Bso({ consultaInicial = '' }) {
    const [texto, setTexto] = useState(consultaInicial);
    const [albumes, setAlbumes] = useState(null);   // null: aún no se ha buscado
    const [abierto, setAbierto] = useState(null);   // { album, pistas }
    const [cargando, setCargando] = useState(false);
    const [error, setError] = useState('');
    const [actual, setActual] = useState(-1);
    const [sonando, setSonando] = useState(false);
    const [avance, setAvance] = useState(0);
    const [completo, setCompleto] = useState(null);   // { tipo, id } de YouTube: las canciones enteras, sin cuenta
    const [buscandoCompleto, setBuscandoCompleto] = useState(false);
    const audio = useRef(null);

    useEffect(() => { if (consultaInicial.trim().length >= 2) buscar(consultaInicial); }, []);
    useEffect(() => () => audio.current?.pause(), []);

    async function buscar(consulta) {
        const q = consulta.trim();
        if (q.length < 2) return;
        setCargando(true); setError(''); setAbierto(null); parar();
        try { setAlbumes((await pedir(`/catalogo/bso?q=${encodeURIComponent(q)}`)).albumes); } catch (fallo) { setError(fallo.message); setAlbumes(null); } finally { setCargando(false); }
    }

    async function abrirAlbum(id) {
        setCargando(true); setError(''); parar();
        try { setAbierto(await pedir(`/catalogo/bso/${id}`)); } catch (fallo) { setError(fallo.message); } finally { setCargando(false); }
    }

    function parar() { setCompleto(null); audio.current?.pause(); setActual(-1); setSonando(false); setAvance(0); }

    function tocar(indice) {
        setCompleto(null);
        const pista = abierto?.pistas[indice];
        if (!pista?.vista_previa || !audio.current) return;
        if (indice === actual) { if (audio.current.paused) audio.current.play().catch(() => {}); else audio.current.pause(); return; }
        setActual(indice); setAvance(0);
        audio.current.src = pista.vista_previa;
        audio.current.play().catch(() => setError('El navegador no ha permitido reproducir el audio. Pulsa de nuevo.'));
    }

    async function alternarCompleto() {
        if (completo) { setCompleto(null); return; }
        audio.current?.pause();
        setBuscandoCompleto(true); setError('');
        try { setCompleto(await pedir(`/catalogo/bso/youtube?q=${encodeURIComponent(`${abierto.album.nombre} ${abierto.album.artista}`)}`)); } catch (fallo) { setError(fallo.message); } finally { setBuscandoCompleto(false); }
    }

    function alTerminar() {
        const siguiente = abierto.pistas.findIndex((p, i) => i > actual && p.vista_previa);
        if (siguiente >= 0) tocar(siguiente); else parar();
    }

    const primera = abierto?.pistas.findIndex((p) => p.vista_previa) ?? -1;
    const pista = actual >= 0 ? abierto?.pistas[actual] : null;

    return <div className="bso">
        <header className="bso-cabecera">
            <div>
                <h2>Bandas sonoras</h2>
                <p className="social-subtitulo">Busca una película y escucha las pistas de su banda sonora.</p>
            </div>
            <form className="directorio-buscar" role="search" onSubmit={(evento) => { evento.preventDefault(); buscar(texto); }}>
                <label htmlFor="bso-consulta" className="solo-lectores">Buscar la banda sonora de una película</label>
                <Icono nombre="buscar" />
                <input id="bso-consulta" type="search" placeholder="Título de la película" value={texto} maxLength={100} onChange={(evento) => setTexto(evento.target.value)} />
                <button type="submit" className="boton boton-secundario" disabled={cargando || texto.trim().length < 2}>Buscar</button>
            </form>
        </header>

        <audio ref={audio} preload="none" onPlay={() => setSonando(true)} onPause={() => setSonando(false)} onEnded={alTerminar}
            onTimeUpdate={(evento) => setAvance(evento.currentTarget.duration ? evento.currentTarget.currentTime / evento.currentTarget.duration : 0)} />

        <p role="status" className="solo-lectores">{cargando ? 'Cargando…' : pista ? `${sonando ? 'Sonando' : 'En pausa'}: ${pista.nombre}` : ''}</p>
        {error && <p className="catalogo-error" role="alert">{error}</p>}
        {cargando && !albumes && !abierto && <div className="esqueleto social-esqueleto" aria-hidden="true" />}

        {!abierto && albumes && albumes.length === 0 && <div className="social-vacio">
            <Icono nombre="musica" />
            <h3>No hemos encontrado esa banda sonora</h3>
            <p>Prueba con el título original de la película o con menos palabras.</p>
        </div>}
        {!abierto && albumes === null && !cargando && !error && <div className="social-vacio">
            <Icono nombre="musica" />
            <h3>¿Qué banda sonora quieres escuchar?</h3>
            <p>Escribe el título de una película y pulsa Buscar. Verás sus álbumes y podrás escuchar un fragmento de cada pista.</p>
        </div>}

        {!abierto && albumes && albumes.length > 0 && <ul className="bso-albumes" aria-label="Álbumes encontrados">{albumes.map((a) => <li key={a.id}>
            <button type="button" className="bso-album" onClick={() => abrirAlbum(a.id)}>
                {a.portada ? <img src={a.portada} alt="" loading="lazy" /> : <span className="bso-sin-portada" aria-hidden="true"><Icono nombre="musica" /></span>}
                <span><strong>{a.nombre}</strong><small>{a.artista}{a.anio ? ` · ${a.anio}` : ''}{a.pistas ? ` · ${a.pistas} pistas` : ''}</small></span>
            </button>
        </li>)}</ul>}

        {abierto && <section className="bso-detalle" aria-label={abierto.album.nombre}>
            <button type="button" className="boton boton-secundario bso-volver" onClick={() => { parar(); setAbierto(null); }}><Icono nombre="atras" /> Volver a los resultados</button>
            <div className="bso-ficha">
                {abierto.album.portada ? <img src={abierto.album.portada} alt="" /> : <span className="bso-sin-portada" aria-hidden="true"><Icono nombre="musica" /></span>}
                <div>
                    <h3>{abierto.album.nombre}</h3>
                    <p className="social-subtitulo">{abierto.album.artista}{abierto.album.anio ? ` · ${abierto.album.anio}` : ''} · {abierto.pistas.length} pistas</p>
                    <button type="button" className="boton boton-principal" disabled={primera < 0} onClick={() => tocar(primera)}><Icono nombre="reproducir" /> Escuchar la banda sonora</button>
                    <button type="button" className="boton boton-secundario" aria-pressed={!!completo} disabled={buscandoCompleto} onClick={alternarCompleto}><Icono nombre="musica" /> {completo ? 'Cerrar el reproductor completo' : buscandoCompleto ? 'Buscando…' : 'Escuchar canciones enteras'}</button>
                </div>
            </div>
            {completo && <div className="bso-completo">
                <iframe title={`Reproductor de YouTube: ${completo.titulo || abierto.album.nombre}`} loading="lazy" allow="autoplay; encrypted-media; fullscreen" referrerPolicy="strict-origin-when-cross-origin" allowFullScreen
                    src={completo.tipo === 'playlist' ? `https://www.youtube-nocookie.com/embed/videoseries?list=${encodeURIComponent(completo.id)}` : `https://www.youtube-nocookie.com/embed/${encodeURIComponent(completo.id)}`} />
                <p>Suenan las canciones enteras desde YouTube. Si no es la banda sonora que buscabas, <a href={completo.tipo === 'playlist' ? `https://www.youtube.com/playlist?list=${encodeURIComponent(completo.id)}` : `https://www.youtube.com/watch?v=${encodeURIComponent(completo.id)}`} target="_blank" rel="noopener noreferrer">ábrela en YouTube</a>.</p>
            </div>}
            <ol className="bso-pistas">{abierto.pistas.map((p, i) => <li key={`${p.numero}-${p.nombre}`} className={i === actual ? 'bso-actual' : undefined}>
                <button type="button" className="bso-pista" disabled={!p.vista_previa} onClick={() => tocar(i)} aria-label={`${i === actual && sonando ? 'Pausar' : 'Escuchar'} ${p.nombre}`} aria-pressed={i === actual && sonando}>
                    <span className="bso-numero"><Icono nombre={i === actual && sonando ? 'pausa' : 'reproducir'} /></span>
                    <span className="bso-nombre"><strong>{p.nombre}</strong><small>{p.vista_previa ? `Fragmento de 30 s · pista completa ${minutos(p.duracion_ms)}` : 'Sin vista previa disponible'}</small></span>
                    {i === actual && <span className="bso-progreso" aria-hidden="true" style={{ '--avance': Math.round(avance * 100) }} />}
                </button>
            </li>)}</ol>
            <p className="bso-creditos">Datos y fragmentos de 30 s de Apple Music (iTunes). Las canciones enteras las reproduce YouTube.</p>
        </section>}
    </div>;
}

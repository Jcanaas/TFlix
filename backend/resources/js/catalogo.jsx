import React, { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Icono } from './iconos.jsx';
import VerConAmigos from './sala.jsx';
import Bso from './bso.jsx';
import Social from './social.jsx';
import Ajustes from './ajustes.jsx';
import { AnadirALista, BotonNotificaciones, BotonPerfil, RecomendarAmigo, Estrellas, Resenas, VentanaMedia, navegar, useCuenta } from './comunidad.jsx';
import Perfil from './perfil.jsx';
import Persona, { FotoPersona } from './persona.jsx';
import Bienvenida from './bienvenida.jsx';
import { conInstruccion, falloCatalogo, falloReproduccion, mensajeError } from './errores.js';
import { anioMaximo, generosPeliculas, leerFiltros, leerVistaPeliculas, parametrosPeliculas } from './filtros-catalogo.js';
import { debeMarcarseVisto, debeMostrarBienvenida, etiquetaLlana, fuentePuedeTardar, guardarBienvenida } from './almacen.js';
import { ajustarVolumenVideo, alternarSilencioVideo, elegirAleatorias, volumenAudible, leerListasInicio, listasParaInicio, debeSubtitularSolo, subtituloAutomatico, pistaCastellano, desfaseSub, desplazarCues, etiquetaOnline, guardarDesfaseSub, preferenciasSerie, guardarPreferenciaSerie, VELOCIDADES, velocidadGuardada, guardarVelocidad, textoVelocidad, MINIATURA, posicionMiniatura, pistaEquivalente, audioInicial, textoDesfase, alternarLista, audioAConvertir, claveCue, cuesRelativos, etiquetaSubtitulo, parsearVtt, subtituloPorDefecto, ventanasNecesarias, audioIncompatible, claveItem, estadoYoutube, etiquetaFuente, filtrarFuentes, opcionesFiltro, tiempoYoutube, trailerVisible, ventanaSaltar, etiquetaPista, guardarProgreso, mejorFuente, obtenerLista, obtenerProgreso, quitarProgreso, seguirViendo, siguienteEpisodio, textoDuracion, marcaEpisodio, textoProximo, textoVisitas, urlFondo, urlTrailer } from './almacen.js';

const almacen = (() => { try { return window.localStorage; } catch { return { getItem: () => null, setItem: () => {} }; } })();
const AVISO_ALMACEN = 'tflix:almacen';
const avisarCambio = () => window.dispatchEvent(new Event(AVISO_ALMACEN));

// Lista y progreso guardados en el navegador; se refrescan cuando cambian en cualquier parte de la página.
function useAlmacen() {
    const [version, setVersion] = useState(0);
    useEffect(() => {
        const alCambiar = () => setVersion((v) => v + 1);
        window.addEventListener(AVISO_ALMACEN, alCambiar);
        return () => window.removeEventListener(AVISO_ALMACEN, alCambiar);
    }, []);
    return { version, lista: obtenerLista(almacen), viendo: seguirViendo(almacen) };
}

// «Mi lista»: con sesión vive en la cuenta (todos los dispositivos); sin sesión, en este navegador.
function useMiLista() {
    const { usuario, principal } = useCuenta();
    const { lista } = useAlmacen();
    return usuario ? (principal?.elementos ?? []) : lista;
}

function BotonLista({ item, className = 'boton boton-secundario' }) {
    const { usuario, principal, alternarEnLista } = useCuenta();
    const lista = useMiLista();
    const dentro = lista.some((x) => claveItem(x) === claveItem(item));
    const alternar = () => {
        if (usuario) { if (principal) alternarEnLista(principal, item).catch(() => {}); return; }
        alternarLista(almacen, item); avisarCambio();
    };
    return <button type="button" className={className} aria-pressed={dentro} onClick={alternar}><Icono nombre={dentro ? 'check' : 'mas'} /> Mi lista</button>;
}

// Tráiler de YouTube de fondo: se monta mudo tras una pausa y solo se muestra (tapando el póster) cuando YouTube avisa
// de que ya está sonando, para que no se vean su portada ni sus controles. El sonido se activa por la API, sin recargar.
const ORIGEN_YOUTUBE = 'https://www.youtube-nocookie.com';
function Trailer({ clave, alActivar, retraso = 300 }) {
    const marco = useRef(null);
    const [montado, setMontado] = useState(false);
    const [activo, setActivo] = useState(false);
    const [silenciado, setSilenciado] = useState(true);

    useEffect(() => { setMontado(false); setActivo(false); setSilenciado(true); const t = setTimeout(() => setMontado(true), retraso); return () => clearTimeout(t); }, [clave]);
    useEffect(() => { alActivar?.(activo); }, [activo]);
    useEffect(() => () => alActivar?.(false), []);
    useEffect(() => {
        const info = { estado: null, tiempo: null, duracion: null };
        const alMensaje = (evento) => {
            if (evento.origin !== ORIGEN_YOUTUBE || evento.source !== marco.current?.contentWindow) return;
            const estado = estadoYoutube(evento.data);
            const { tiempo, duracion } = tiempoYoutube(evento.data);
            if (estado !== null) { info.estado = estado; if (estado === 1) { ordenar('setPlaybackQualityRange', ['hd1080', 'hd1080']); ordenar('setPlaybackQuality', ['hd1080']); } }   // pide 1080p (YouTube lo respeta si hay ancho de banda)
            if (tiempo !== null) info.tiempo = tiempo;
            if (duracion !== null) info.duracion = duracion;
            setActivo(trailerVisible(info));
        };
        window.addEventListener('message', alMensaje);
        return () => window.removeEventListener('message', alMensaje);
    },[clave]);

    const ordenar = (func, args = []) => marco.current?.contentWindow?.postMessage(JSON.stringify({ event: 'command', func, args }), ORIGEN_YOUTUBE);
    const escuchar = () => {
        marco.current?.contentWindow?.postMessage(JSON.stringify({ event: 'listening', id: 'tflix', channel: 'widget' }), ORIGEN_YOUTUBE);
        ordenar('addEventListener', ['onStateChange']);
    };
    function alternarSonido() {
        if (silenciado) { ordenar('unMute'); ordenar('setVolume', [100]); } else ordenar('mute');   // sin «playVideo»: vuelve a dibujar el botón de pausa de YouTube
        setSilenciado(!silenciado);
    }

    const url = urlTrailer(clave, window.location.origin);
    if (!url || !montado) return null;
    return <>
        <div className={`trailer-marco${activo ? ' activo' : ''}`} aria-hidden="true"><iframe ref={marco} className="trailer" src={url} title="Tráiler" allow="autoplay; encrypted-media" tabIndex={-1} onLoad={escuchar} /></div>
        {activo && <button type="button" className="trailer-sonido" aria-label={silenciado ? 'Activar el sonido del tráiler' : 'Silenciar el tráiler'} aria-pressed={!silenciado} onClick={alternarSonido}><Icono nombre={silenciado ? 'silencio' : 'volumen'} /></button>}
    </>;
}

const urlPoster = (poster) => typeof poster === 'string' && /^\/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)$/i.test(poster)
    ? `https://image.tmdb.org/t/p/w342${poster}`
    : typeof poster === 'string' && /^https:\/\/(?:media\.kitsu\.io|media\.kitsu\.app)\/[A-Za-z0-9_./-]+$/i.test(poster) ? poster : null;

const estadosProveedor = { ok: 'disponible', sin_configurar: 'catálogo sin configurar', sin_id_imdb: 'sin ID de IMDb', node_requerido: 'falta Node.js', no_disponible: 'no disponible', respuesta_invalida: 'respuesta no válida' };

function Reproduccion({ referencia, item, temporada, episodio, inicio = 0, siguiente = null, nombre = '', idiomaFuente = '', otraFuente = null, marcas = null }) {
    const { cargando: cargandoCuenta, alternarVisto } = useCuenta();
    const [estado, setEstado] = useState({ preparando: true });
    const [indice, setIndice] = useState('');
    const [estadoVideo, setEstadoVideo] = useState('');
    const detenerRef = useRef(null);
    const videoRef = useRef(null);
    const marcoRef = useRef(null);
    const ultimoGuardado = useRef(0);
    const finalizada = useRef(false);
    const marcaEnCurso = useRef(false);
    const [marcarPendiente, setMarcarPendiente] = useState(false);
    const [errorVisto, setErrorVisto] = useState(false);
    const [cuenta, setCuenta] = useState(null);
    // Audio AC3/DTS: el motor lo convierte a AAC con ffmpeg. «base» es el segundo desde el que se pidió la conversión,
    // porque ese flujo no admite rangos y para saltar se vuelve a pedir desde otro segundo.
    // «base» es el segundo del ARCHIVO en el que arranca el vídeo convertido (el vídeo copiado no puede cortar entre fotogramas clave);
    // mientras «listo» sea false se está averiguando dónde aterrizará ffmpeg (inicio-real) y todavía no hay vídeo que reproducir.
    const [compatible, setCompatible] = useState(audioIncompatible(nombre) ? { base: Math.floor(inicio), listo: false } : null);
    const [subtitulos, setSubtitulos] = useState([]);
    const [subElegido, setSubElegido] = useState(null);
    const eligioSub = useRef(false);
    // Subtítulos de OpenSubtitles: lista buscada, el elegido (con sus cues en tiempo del ARCHIVO) y su desfase manual.
    const [online, setOnline] = useState({ estado: 'inactivo', resultados: [], error: '' });
    const [subExterno, setSubExterno] = useState(null);
    const [desfaseExterno, setDesfaseExterno] = useState(0);
    const desfaseRef = useRef(0);   // evita perder pulsaciones seguidas: el estado aún no se ha actualizado entre dos clics rápidos
    const pistaTexto = useRef(null);
    const saltoPendiente = useRef(null);   // segundo del archivo al que había que llegar tras reiniciar la conversión (cae dentro del mismo grupo de imágenes)
    const [duracionTotal, setDuracionTotal] = useState(null);
    const [pistas, setPistas] = useState([]);
    // Cuándo ya se sabe qué audio y qué subtítulos incrustados hay (aunque la consulta falle): hasta entonces no se decide si poner subtítulos solos.
    const [sondeo, setSondeo] = useState({ pistas: false, subtitulos: false });
    const autoSubs = useRef(false);
    const [subsAutomaticos, setSubsAutomaticos] = useState(null);   // release del subtítulo puesto solo, para avisar al usuario
    const eligioAudio = useRef(false);
    const preferencias = useRef(preferenciasSerie(almacen, item));   // ajustes recordados de esta serie (audio, subtítulos, sincronía)
    const [posicion, setPosicion] = useState(0);
    const [arrastre, setArrastre] = useState(null);
    // Controles propios del vídeo convertido: es un MP4 que se genera mientras se ve, sin duración en la cabecera, y los controles
    // nativos solo conocen lo ya recibido («0:34 / 0:35»). Aquí la duración sale de ffprobe y la posición del origen medido.
    const [pausado, setPausado] = useState(false);
    const [silenciado, setSilenciado] = useState(false);
    const [volumen, setVolumen] = useState(1);
    const [volumenArrastrando, setVolumenArrastrando] = useState(false);
    const volumenVisible = volumenAudible({ volumen, silenciado });
    const volumenSobreRef = useRef(false);
    const [cargadoHasta, setCargadoHasta] = useState(0);
    const [duracionNativa, setDuracionNativa] = useState(null);   // en reproducción directa el navegador sí sabe la duración
    const [panel, setPanel] = useState(false);                    // panel «Audio y subtítulos»
    const [activo, setActivo] = useState(true);                   // controles visibles (se ocultan solos en pantalla completa)
    const [enPantalla, setEnPantalla] = useState(false);
    const relojControles = useRef(null);
    const saltarRef = useRef(null);
    useEffect(() => () => { clearTimeout(relojMiniatura.current); for (const m of miniaturas.current.values()) if (m.url) URL.revokeObjectURL(m.url); }, []);
    const ventanaRef = useRef(null);
    const [velocidad, setVelocidad] = useState(() => velocidadGuardada(almacen));   // se conserva entre episodios y al cambiar de fuente
    const miniaturas = useRef(new Map());   // ventana → {url} | {cargando} | {fallo}
    const relojMiniatura = useRef(null);
    const [vista, setVista] = useState(null);   // miniatura bajo el ratón: {segundo, porcentaje}
    const [, setVersionMiniaturas] = useState(0);
    const comprobadoSonido = useRef(false);

    useEffect(() => {
        let vigente = true;
        let detenida = false;
        let id;
        let token;
        let temporizador;
        let eventos;
        const controlador = new AbortController();
        const eliminar = () => {
            eventos?.close();
            eventos = null;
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
                    const fallo = await respuesta.json().catch(() => null);
                    throw new Error(falloReproduccion(respuesta.status, typeof fallo?.error === 'string' ? fallo.error : ''));
                }
                const datos = await respuesta.json();
                if (!datos || !/^[A-Za-z0-9_-]+$/.test(String(datos.id ?? ''))) throw new Error('La respuesta de la reproducción no es válida. Prueba otra fuente.');
                id = String(datos.id);
                if (!vigente || detenida) { eliminar(); return; }
                eventos = new EventSource(`/reproducciones/${encodeURIComponent(id)}/eventos`);
                eventos.addEventListener('progress', (evento) => {
                    if (!vigente || detenida) return;
                    try {
                        const avance = JSON.parse(evento.data);
                        if (![avance.progress, avance.downloaded, avance.speed, avance.peers, avance.elapsed].every(Number.isFinite)) throw new Error();
                        setEstado({ preparando: true, datos: { estado: 'preparando', progreso: avance.progress, descargados: avance.downloaded, velocidad: avance.speed, pares: avance.peers } });
                    } catch {
                        setEstado({ error: 'No se pudo leer el progreso de la reproducción. Vuelve a abrir la fuente.' });
                        eliminar();
                    }
                });
                eventos.addEventListener('ready', (evento) => {
                    if (!vigente || detenida) return;
                    try {
                        const listo = JSON.parse(evento.data);
                        const destino = new URL(listo.url, window.location.origin);
                        if (destino.origin !== window.location.origin || !Array.isArray(listo.videos) || listo.videos.length !== 1
                            || !Number.isSafeInteger(listo.videos[0]?.indice) || listo.videos[0].indice < 0
                            || !Number.isFinite(listo.videos[0]?.tamano) || listo.videos[0].tamano <= 0
                            || typeof listo.videos[0]?.tipo !== 'string') throw new Error();
                        const video = { indice: listo.videos[0].indice, tamano: listo.videos[0].tamano, tipo: listo.videos[0].tipo };
                        eventos.close();
                        eventos = null;
                        setEstado({ preparando: false, id, datos: { estado: 'listo', progreso: 0, descargados: 0, velocidad: 0, pares: 0 }, videos: [video], videoUrl: destino.href });
                        setIndice(String(video.indice));
                        // AVI y MOV no se reproducen en el navegador: se piden ya convertidos.
                        if (['video/x-msvideo', 'video/quicktime'].includes(video.tipo)) setCompatible((actual) => actual ?? { base: Math.floor(inicio), listo: false });
                    } catch {
                        setEstado({ error: 'La respuesta de la reproducción no es válida. Prueba otra fuente.' });
                        eliminar();
                    }
                });
                eventos.addEventListener('error', (evento) => {
                    if (!vigente || detenida) return;
                    if (evento.data) {
                        try {
                            const fallo = JSON.parse(evento.data);
                            setEstado({ error: conInstruccion((typeof fallo?.message === 'string' && fallo.message) || 'No se pudo preparar la reproducción.', 'Prueba otra fuente.') });
                        } catch {
                            setEstado({ error: 'No se pudo preparar la reproducción. Prueba otra fuente.' });
                        }
                        eliminar();
                    } else if (eventos?.readyState === EventSource.CLOSED) {
                        setEstado({ error: 'Se perdió la conexión con el servidor de TFlix. Comprueba tu conexión y vuelve a abrir la fuente.' });
                        eliminar();
                    }
                });
            } catch (error) {
                if (vigente && !detenida) setEstado({ error: mensajeError(error, 'No se pudo iniciar la reproducción. Vuelve a intentarlo.') });
            }
        }
        iniciar();
        return () => { vigente = false; detenerRef.current = null; window.removeEventListener('pagehide', detener); clearTimeout(temporizador); controlador.abort(); eliminar(); };
    }, [referencia]);

    const datos = estado.datos;
    const videoListo = datos?.estado === 'listo' && indice !== '';

    // Atajos: espacio/K pausa, F pantalla completa, M silencio, ←/→ 10 s, ↑/↓ volumen.
    useEffect(() => {
        if (!videoListo) return undefined;
        const alTeclear = (evento) => {
            const destino = evento.target;
            const video = videoRef.current;
            if (!video || destino === video || evento.ctrlKey || evento.metaKey || evento.altKey || destino.closest?.('input, textarea, select')) return;
            if (evento.key === ' ' && destino.closest?.('button, a')) return;
            const acciones = {
                ' ': () => (video.paused ? video.play() : video.pause()),
                k: () => (video.paused ? video.play() : video.pause()),
                f: () => (document.fullscreenElement ? document.exitFullscreen() : marcoRef.current?.requestFullscreen?.()),
                m: () => { video.muted = !video.muted; },
                ArrowRight: () => saltarRef.current?.(10),
                ArrowLeft: () => saltarRef.current?.(-10),
                ArrowUp: () => { video.volume = Math.min(1, video.volume + 0.1); },
                ArrowDown: () => { video.volume = Math.max(0, video.volume - 0.1); },
                c: () => setPanel((abierto) => !abierto),
                i: () => { const v = ventanaRef.current; if (v) saltarRef.current?.(0, v.destino); },
                Escape: () => setPanel(false),
            };
            const accion = acciones[evento.key];
            if (!accion) return;
            evento.preventDefault();
            Promise.resolve(accion()).catch(() => {});
        };
        document.addEventListener('keydown', alTeclear);
        return () => document.removeEventListener('keydown', alTeclear);
    }, [videoListo]);

    // Cuenta atrás para el siguiente episodio.
    useEffect(() => {
        if (cuenta === null) return undefined;
        if (cuenta <= 0) { siguiente?.ir(); return undefined; }
        const t = setTimeout(() => setCuenta(cuenta - 1), 1000);
        return () => clearTimeout(t);
    }, [cuenta]);

    // Segundo del archivo que corresponde al 0 del vídeo: donde aterrizó ffmpeg menos el retardo de reordenación de fotogramas (el
    // MP4 empieza en el DTS del primer paquete, así que su imagen aparece ese tiempo después del 0).
    const origen = compatible ? compatible.base - (compatible.retardo ?? 0) : 0;
    const tiempoReal = (video) => origen + video.currentTime;
    // «sub» (opcional) es el índice de un subtítulo de IMAGEN que se incrusta en el vídeo; sin él se copia el vídeo (o se recodifica solo si hace falta).
    const pedirConversion = (objetivo, audio, sub) => {
        const video = videoRef.current;
        if (video) { video.pause(); video.removeAttribute('src'); video.load(); }   // corta ya la descarga anterior: no deja un trabajador del servidor esperando
        setCompatible({ base: Math.round(objetivo * 1000) / 1000, audio, sub, listo: false });
    };
    const rutaVideo = estado.id && indice !== '' ? `/reproducciones/${encodeURIComponent(estado.id)}/video/${encodeURIComponent(indice)}` : '';

    // Salta «delta» segundos (o a «absoluto»): en el vídeo directo mueve la posición; en el convertido lo pide desde ese segundo.
    function saltar(delta, absoluto = null) {
        const video = videoRef.current;
        if (!video) return;
        const tope = duracionTotal || (Number.isFinite(video.duration) ? video.duration : 86400);
        const destino = Math.max(0, Math.min(tope - 1, absoluto ?? tiempoReal(video) + delta));
        if (compatible) {
            // Dentro de lo ya convertido y descargado se salta sin más; fuera, se reinicia la conversión (solo puede arrancar en un
            // fotograma clave) y, cuando haya datos suficientes, se avanza hasta el segundo pedido.
            const rel = destino - origen;
            const fin = video.buffered.length ? video.buffered.end(video.buffered.length - 1) : 0;
            if (compatible.listo && rel >= 0 && rel < fin - 0.5) { video.currentTime = rel; return; }
            saltoPendiente.current = destino;
            pedirConversion(destino, compatible.audio, compatible.sub);
            return;
        }
        else video.currentTime = destino;
    }
    saltarRef.current = saltar;
    // La sala pide saltar a la posición del anfitrión.
    useEffect(() => {
        const pedir = (evento) => saltarRef.current?.(0, evento.detail);
        window.addEventListener('tflix:saltar', pedir);
        return () => window.removeEventListener('tflix:saltar', pedir);
    }, []);

    // Averigua dónde aterrizará ffmpeg para el segundo pedido y fija ahí el origen: vídeo, audio, barra y subtítulos comparten ese 0.
    useEffect(() => {
        if (!compatible || compatible.listo || !rutaVideo) return undefined;
        // Con un subtítulo incrustado el vídeo se recodifica y ffmpeg arranca exactamente donde se le pide: no hay nada que medir.
        if (compatible.sub !== undefined) { setCompatible((actual) => (actual && !actual.listo ? { ...actual, retardo: 0, exacto: true, listo: true } : actual)); return undefined; }
        const controlador = new AbortController();
        let vigente = true;
        const fijar = (base, retardo = 0, exacto = true) => { if (vigente) setCompatible((actual) => (actual && !actual.listo ? { ...actual, base, retardo, exacto, listo: true } : actual)); };
        fetch(`${rutaVideo}/inicio-real?inicio=${compatible.base}`, { headers: { Accept: 'application/json' }, signal: controlador.signal })
            .then((respuesta) => (respuesta.ok ? respuesta.json() : null))
            .then((datos) => (Number.isFinite(datos?.inicio) && datos.inicio <= compatible.base + 0.001 ? fijar(datos.inicio, Number.isFinite(datos.retardo) ? datos.retardo : 0) : fijar(compatible.base, 0, false)))
            .catch(() => fijar(compatible.base, 0, false));
        return () => { vigente = false; controlador.abort(); };
    }, [compatible, rutaVideo]);

    useEffect(() => {
        if (!compatible || !rutaVideo || duracionTotal !== null) return undefined;
        const controlador = new AbortController();
        fetch(`${rutaVideo}/duracion`, { headers: { Accept: 'application/json' }, signal: controlador.signal })
            .then((respuesta) => (respuesta.ok ? respuesta.json() : null)).then((datos) => { if (Number.isFinite(datos?.duracion)) setDuracionTotal(datos.duracion); }).catch(() => {});
        return () => controlador.abort();
    }, [!!compatible, rutaVideo]);

    // Pistas de audio del archivo (ffprobe tarda unos segundos): si hay una en castellano y no es la primera, se pasa a ella sola.
    useEffect(() => {
        if (!videoListo || !rutaVideo) return undefined;
        const controlador = new AbortController();
        fetch(`${rutaVideo}/pistas`, { headers: { Accept: 'application/json' }, signal: controlador.signal })
            .then((respuesta) => (respuesta.ok ? respuesta.json() : null))
            .then((datos) => {
                if (!Array.isArray(datos?.pistas)) return;
                setPistas(datos.pistas);
                // El códec real de la pista decide si hay que convertir (por navegador), sin esperar a oír el silencio.
                const audio = eligioAudio.current ? null : audioInicial(datos.pistas, preferencias.current.audio, (tipo) => document.createElement('audio').canPlayType(tipo));
                const video = videoRef.current;
                if (audio !== null && video) setCompatible((actual) => (actual?.audio !== undefined ? actual : { base: Math.round((actual?.listo === false ? actual.base : tiempoReal(video)) * 1000) / 1000, audio, listo: false }));
            }).catch(() => {})
            .finally(() => { if (!controlador.signal.aborted) setSondeo((actual) => ({ ...actual, pistas: true })); });
        return () => controlador.abort();
    }, [videoListo, rutaVideo]);

    // Subtítulos incrustados (solo los de texto se pueden mostrar).
    useEffect(() => {
        if (!videoListo || !rutaVideo) return undefined;
        const controlador = new AbortController();
        fetch(`${rutaVideo}/subtitulos`, { headers: { Accept: 'application/json' }, signal: controlador.signal })
            .then((respuesta) => (respuesta.ok ? respuesta.json() : null))
            .then((datos) => { if (Array.isArray(datos?.subtitulos)) setSubtitulos(datos.subtitulos); })
            .catch(() => {})
            .finally(() => { if (!controlador.signal.aborted) setSondeo((actual) => ({ ...actual, subtitulos: true })); });
        return () => controlador.abort();
    }, [videoListo, rutaVideo]);

    // Activación automática (salvo que el usuario ya haya elegido): depende del idioma del audio que suena.
    useEffect(() => {
        if (eligioSub.current || !subtitulos.length) return;
        const recordado = preferencias.current.subtitulo;
        if (recordado === 'ninguno' || recordado === 'online') { eligioSub.current = recordado === 'ninguno'; return; }
        if (recordado?.tipo === 'texto') {
            const equivalente = pistaEquivalente(subtitulos, recordado, { texto: true });
            if (equivalente !== null) { eligioSub.current = true; setSubElegido(equivalente); return; }
        }
        const audioActual = pistas.find((pista) => pista.indice === (compatible?.audio ?? pistaCastellano(pistas) ?? 0)) ?? pistas[0];
        const elegido = subtituloPorDefecto(subtitulos, audioActual?.idioma);
        if (elegido !== null) setSubElegido(elegido);
    }, [subtitulos, pistas, compatible?.audio]);

    const pistaDeTexto = (video) => {
        if (pistaTexto.current?.video !== video) pistaTexto.current = { video, pista: video.addTextTrack('subtitles', 'Subtítulos', 'es') };
        return pistaTexto.current.pista;
    };

    // Subtítulo externo: todos los cues a la vez, pasados del tiempo del archivo (+ desfase manual) al del vídeo.
    useEffect(() => {
        const video = videoRef.current;
        if (!videoListo || !subExterno || !video || (compatible && (!compatible.listo || compatible.exacto === false))) return undefined;
        const pista = pistaDeTexto(video);
        const borrar = () => { for (const cue of Array.from(pista.cues ?? [])) pista.removeCue(cue); };
        borrar();
        pista.mode = 'showing';
        for (const cue of cuesRelativos(desplazarCues(subExterno.cues, desfaseExterno), origen)) pista.addCue(new VTTCue(cue.inicio, cue.fin, cue.texto));
        return () => { borrar(); pista.mode = 'disabled'; };
    }, [videoListo, subExterno, desfaseExterno, origen, compatible?.listo, compatible?.exacto]);

    // Búsqueda en OpenSubtitles (solo cuando se pide: cada descarga gasta cuota diaria).
    async function buscarOnline() {
        setOnline({ estado: 'buscando', resultados: [], error: '' });
        return buscarOnlineInterno();
    }

    async function buscarOnlineInterno() {
        try {
            const tipoBusqueda = item?.catalogo === 'anime' ? 'anime' : item?.tipo === 'serie' ? 'serie' : 'pelicula';
            const parametros = new URLSearchParams({ tipo: tipoBusqueda, id: String(item.id), nombre: item.titulo, release: nombre || '' });
            if (tipoBusqueda !== 'pelicula') parametros.set('episodio', String(Number(episodio) || 1));
            if (tipoBusqueda !== 'serie' && /^\d{4}/.test(item.fecha_estreno || '')) parametros.set('anio', item.fecha_estreno.slice(0, 4));   // en anime filtra la serie; en películas permite saber qué subtítulo es fiable
            if (tipoBusqueda === 'serie') parametros.set('temporada', String(Number(temporada) || 1));
            if (!nombre) parametros.delete('release');
            const respuesta = await fetch(`/catalogo/subtitulos?${parametros}`, { headers: { Accept: 'application/json' } });
            const datos = await respuesta.json().catch(() => null);
            if (!respuesta.ok) throw new Error(typeof datos?.error === 'string' ? datos.error : 'No se pudo buscar en OpenSubtitles.');
            if (!Array.isArray(datos?.subtitulos)) throw new Error('La respuesta de OpenSubtitles no es válida.');
            setOnline({ estado: 'listo', resultados: datos.subtitulos, error: '' });
            return datos.subtitulos;
        } catch (error) {
            setOnline({ estado: 'error', resultados: [], error: error instanceof TypeError ? 'No se pudo conectar con el servidor de TFlix.' : error.message });
            return [];
        }
    }

    async function elegirOnline(id) {
        setSubElegido(null);
        setSubExterno(null);
        try {
            const respuesta = await fetch(`/catalogo/subtitulos/${encodeURIComponent(id)}`);
            if (!respuesta.ok) {
                const datos = await respuesta.json().catch(() => null);
                throw new Error(typeof datos?.error === 'string' ? datos.error : 'No se pudo descargar el subtítulo.');
            }
            const cues = parsearVtt(await respuesta.text());
            if (!cues.length) throw new Error('El subtítulo descargado está vacío.');
            desfaseRef.current = desfaseSub(almacen, id) || preferencias.current.desfase;
            setDesfaseExterno(desfaseRef.current);
            setSubExterno({ id, cues });
        } catch (error) {
            setOnline((actual) => ({ ...actual, error: error instanceof TypeError ? 'No se pudo conectar con el servidor de TFlix.' : error.message }));
        }
    }

    // Subtítulos solos: cuando ya se sabe el audio y los subtítulos incrustados, y nada los cubre, se busca en Stremio (sin cuota) y se
    // pone el que más se parece a la fuente. Una sola vez por reproducción, y nunca si el usuario ya eligió algo (incluido «sin subtítulos»).
    useEffect(() => {
        if (autoSubs.current || !videoListo || !sondeo.pistas || !sondeo.subtitulos || !item) return;
        autoSubs.current = true;
        const audioActual = pistas.find((pista) => pista.indice === (compatible?.audio ?? pistaCastellano(pistas) ?? 0)) ?? pistas[0];
        const hayPorDefecto = subtituloPorDefecto(subtitulos, audioActual?.idioma) !== null;
        if (!debeSubtitularSolo({ idiomaFuente, idiomaAudio: audioActual?.idioma, hayPorDefecto, yaElegido: eligioSub.current || preferencias.current.subtitulo === 'ninguno', forzarOnline: preferencias.current.subtitulo === 'online' })) return;
        (async () => {
            setOnline({ estado: 'buscando', resultados: [], error: '' });
            const resultados = await buscarOnlineInterno();
            const elegido = subtituloAutomatico(resultados);
            if (elegido && !eligioSub.current) {
                await elegirOnline(elegido.id);
                setSubsAutomaticos(elegido.release);
            }
        })();
    }, [videoListo, sondeo.pistas, sondeo.subtitulos]);

    // El aviso de «puestos solos» desaparece a los 8 s (el panel sigue diciendo cuál está elegido).
    useEffect(() => {
        if (!subsAutomaticos) return undefined;
        const t = setTimeout(() => setSubsAutomaticos(null), 8000);
        return () => clearTimeout(t);
    }, [subsAutomaticos]);

    function ajustarDesfase(delta) {
        if (!subExterno) return;
        desfaseRef.current = guardarDesfaseSub(almacen, subExterno.id, delta === 0 ? 0 : desfaseRef.current + delta);
        preferencias.current = guardarPreferenciaSerie(almacen, item, { desfase: desfaseRef.current });
        setDesfaseExterno(desfaseRef.current);
    }

    // Los cues se añaden en tiempo del VÍDEO (tiempo del archivo menos el origen); si el origen cambia (salto, otro audio) se rehacen.
    useEffect(() => {
        const video = videoRef.current;
        // Sin el origen medido (inicio-real falló) los subtítulos podrían ir desfasados varios segundos: mejor no mostrarlos.
        if (!videoListo || subElegido === null || !video || !rutaVideo || (compatible && (!compatible.listo || compatible.exacto === false))) return undefined;
        const pista = pistaDeTexto(video);
        const borrar = () => { for (const cue of Array.from(pista.cues ?? [])) pista.removeCue(cue); };
        borrar();
        pista.mode = 'showing';
        const controlador = new AbortController();
        const pedidas = new Set();
        const puestas = new Set();
        const cargar = (ventana) => {
            if (pedidas.has(ventana)) return;
            pedidas.add(ventana);
            fetch(`${rutaVideo}/subtitulo/${subElegido}?desde=${ventana}`, { signal: controlador.signal })
                .then((respuesta) => (respuesta.ok ? respuesta.text() : ''))
                .then((texto) => {
                    for (const cue of cuesRelativos(parsearVtt(texto), origen)) {
                        const clave = claveCue(cue);
                        if (puestas.has(clave)) continue;
                        puestas.add(clave);
                        pista.addCue(new VTTCue(cue.inicio, cue.fin, cue.texto));
                    }
                })
                .catch(() => pedidas.delete(ventana));   // se reintenta en el siguiente repaso
        };
        const repasar = () => ventanasNecesarias(origen + video.currentTime).forEach(cargar);
        repasar();
        const reloj = setInterval(repasar, 1000);
        return () => { clearInterval(reloj); controlador.abort(); borrar(); pista.mode = 'disabled'; };
    }, [videoListo, subElegido, origen, rutaVideo, compatible?.listo]);

    // Valores del selector: '' ninguno, «t3» subtítulo de texto 3, «i1» subtítulo de imagen 1 (se incrusta recodificando el vídeo).
    function elegirSubtitulo(valor) {
        eligioSub.current = true;
        const pistaSub = valor.length > 1 && 'ti'.includes(valor[0]) ? subtitulos.find((s) => s.indice === Number(valor.slice(1))) : null;
        preferencias.current = guardarPreferenciaSerie(almacen, item, { subtitulo: valor === '' ? 'ninguno' : valor.startsWith('o') ? 'online' : pistaSub ? { tipo: valor[0] === 'i' ? 'imagen' : 'texto', pista: pistaSub } : null });
        setSubsAutomaticos(null);
        const video = videoRef.current;
        const ahora = video && (!compatible || compatible.listo) ? tiempoReal(video) : (compatible?.base ?? inicio);
        if (valor.startsWith('o')) {
            elegirOnline(valor.slice(1));
            if (compatible?.sub !== undefined) pedirConversion(ahora, compatible.audio);
            return;
        }
        setSubExterno(null);
        if (valor.startsWith('i')) {
            setSubElegido(null);
            pedirConversion(ahora, compatible?.audio, Number(valor.slice(1)));
            return;
        }
        setSubElegido(valor === '' ? null : Number(valor.slice(1)));
        if (compatible?.sub !== undefined) pedirConversion(ahora, compatible.audio);   // se vuelve a la conversión ligera, sin recodificar
    }

    function elegirAudio(indiceAudio) {
        eligioAudio.current = true;
        preferencias.current = guardarPreferenciaSerie(almacen, item, { audio: pistas.find((p) => p.indice === indiceAudio) ?? null });
        const video = videoRef.current;
        pedirConversion(video && (!compatible || compatible.listo) ? tiempoReal(video) : (compatible?.base ?? inicio), indiceAudio, compatible?.sub);
    }

    // Tras reiniciar en un fotograma clave anterior, avanza hasta el segundo pedido en cuanto está descargado.
    function aplicarSaltoPendiente(video) {
        if (saltoPendiente.current === null || !compatible?.listo) return;
        const rel = saltoPendiente.current - origen;
        if (rel <= 0.3) { saltoPendiente.current = null; return; }
        const fin = video.buffered.length ? video.buffered.end(video.buffered.length - 1) : 0;
        if (fin >= rel + 0.5) { saltoPendiente.current = null; video.currentTime = rel; }
    }

    function completar() {
        if (!item || finalizada.current) return;
        finalizada.current = true;
        quitarProgreso(almacen, item, item.tipo === 'serie' ? { temporada, episodio } : null);
        avisarCambio();
        setMarcarPendiente(true);
    }

    useEffect(() => {
        if (!marcarPendiente || cargandoCuenta || marcaEnCurso.current || !item) return;
        const marca = item.tipo === 'serie' ? marcaEpisodio(temporada, episodio) : '';
        marcaEnCurso.current = true;
        alternarVisto(claveItem(item), marca, true)
            .catch(() => setErrorVisto(true))
            .finally(() => { marcaEnCurso.current = false; setMarcarPendiente(false); });
    }, [marcarPendiente, cargandoCuenta, alternarVisto, item, temporada, episodio]);

    function alAvanzar(evento) {
        const video = evento.currentTarget;
        const real = tiempoReal(video);
        video.dataset.tiempo = String(real);   // lo lee la sala para sincronizar con el anfitrión
        comprobarSonido(video, real);
        if (compatible) actualizarCargado(video);
        if (Math.abs(real - posicion) >= 1) setPosicion(real);
        const duracionReal = compatible ? duracionTotal : video.duration;
        if ((!compatible || compatible.listo) && debeMarcarseVisto(real, duracionReal)) { completar(); return; }
        if (!item || finalizada.current || (real - ultimoGuardado.current < 5 && real >= ultimoGuardado.current)) return;
        ultimoGuardado.current = real;
        guardarProgreso(almacen, { item, temporada, episodio, tiempo: real, duracion: duracionReal });
        avisarCambio();
    }

    // Los navegadores no decodifican audio AC3/DTS: el vídeo avanza mudo. Si se detecta, se pasa solo a la versión convertida.
    function comprobarSonido(video, real) {
        if (compatible || comprobadoSonido.current || video.currentTime < 4 || video.muted) return;
        comprobadoSonido.current = true;
        const sinPista = video.mozHasAudio === false || (typeof video.webkitAudioDecodedByteCount === 'number' && video.webkitAudioDecodedByteCount === 0)
            || (video.audioTracks && video.audioTracks.length === 0);
        if (sinPista) pedirConversion(real);
    }
    const actualizarCargado = (video) => {
        const fin = video.buffered.length ? video.buffered.end(video.buffered.length - 1) : 0;
        setCargadoHasta(origen + fin);
    };
    const alternarPausa = () => { const v = videoRef.current; if (v) Promise.resolve(v.paused ? v.play() : v.pause()).catch(() => {}); };
    const alternarSilencio = () => {
        const v = videoRef.current;
        if (!v) return;
        const nuevo = alternarSilencioVideo({ volumen: v.volume, silenciado: v.muted });
        v.volume = nuevo.volumen;
        v.muted = nuevo.silenciado;
    };
    const ajustarVolumen = (valor) => {
        const v = videoRef.current;
        if (!v) return;
        const nuevo = ajustarVolumenVideo({ volumen: v.volume, silenciado: v.muted }, valor);
        v.volume = nuevo.volumen;
        v.muted = nuevo.silenciado;
        setVolumen(nuevo.volumen);
    };
    const mostrarControles = () => {
        setActivo(true);
        clearTimeout(relojControles.current);
        if (!volumenArrastrando) relojControles.current = setTimeout(() => setActivo(false), 3000);
    };
    useEffect(() => {
        if (!volumenArrastrando) return undefined;
        const terminarArrastre = () => {
            setVolumenArrastrando(false);
            setActivo(true);
            clearTimeout(relojControles.current);
            if (!volumenSobreRef.current) relojControles.current = setTimeout(() => setActivo(false), 3000);
        };
        window.addEventListener('pointerup', terminarArrastre);
        window.addEventListener('pointercancel', terminarArrastre);
        return () => {
            window.removeEventListener('pointerup', terminarArrastre);
            window.removeEventListener('pointercancel', terminarArrastre);
        };
    }, [volumenArrastrando]);
    useEffect(() => {
        const alCambiar = () => setEnPantalla(document.fullscreenElement === marcoRef.current && !!marcoRef.current);
        document.addEventListener('fullscreenchange', alCambiar);
        return () => { document.removeEventListener('fullscreenchange', alCambiar); clearTimeout(relojControles.current); };
    }, []);
    const alternarPantalla = () => { Promise.resolve(document.fullscreenElement ? document.exitFullscreen() : marcoRef.current?.requestFullscreen?.()).catch(() => {}); };

    const duracion = compatible ? duracionTotal : duracionNativa;
    useEffect(() => { if (videoRef.current) videoRef.current.playbackRate = velocidad; }, [velocidad, videoListo]);
    function cargarMiniatura(ventana) {
        const previa = miniaturas.current.get(ventana);
        if (!rutaVideo || (previa && (previa.url || previa.cargando || Date.now() - previa.fallo < 5000))) return;
        miniaturas.current.set(ventana, { cargando: true });
        fetch(`${rutaVideo}/miniaturas?ventana=${ventana}`)
            .then((respuesta) => (respuesta.ok ? respuesta.blob() : Promise.reject(new Error('sin miniatura'))))
            .then((imagen) => { miniaturas.current.set(ventana, { url: URL.createObjectURL(imagen) }); setVersionMiniaturas((v) => v + 1); })
            .catch(() => miniaturas.current.set(ventana, { fallo: Date.now() }));
    }
    function moverSobreBarra(evento) {
        if (!(duracion > 0) || evento.pointerType === 'touch') return;
        const caja = evento.currentTarget.getBoundingClientRect();
        const razon = Math.max(0, Math.min(1, (evento.clientX - caja.left) / (caja.width || 1)));
        const segundo = razon * duracion;
        setVista({ segundo, porcentaje: razon * 100 });
        const posicion = posicionMiniatura(segundo, duracion);
        clearTimeout(relojMiniatura.current);
        if (posicion) relojMiniatura.current = setTimeout(() => cargarMiniatura(posicion.ventana), 150);   // solo si el ratón se detiene
    }
    const miniaturaVista = vista ? posicionMiniatura(vista.segundo, duracion) : null;
    const miniaturaUrl = miniaturaVista ? miniaturas.current.get(miniaturaVista.ventana)?.url : null;
    const ventana = videoListo ? ventanaSaltar({ tiempo: posicion, duracion, serie: item?.tipo === 'serie', marcas }) : null;
    ventanaRef.current = ventana;
    const valorSubtitulo = subExterno ? `o${subExterno.id}` : compatible?.sub !== undefined ? `i${compatible.sub}` : subElegido !== null ? `t${subElegido}` : '';

    const formatoTiempo = (segundos) => {
        const total = Math.max(0, Math.floor(segundos));
        const [h, m, sg] = [Math.floor(total / 3600), Math.floor(total / 60) % 60, total % 60];
        return `${h ? `${h}:` : ''}${String(m).padStart(h ? 2 : 1, '0')}:${String(sg).padStart(2, '0')}`;
    };

    function alTerminar(evento) {
        setEstadoVideo('');
        // El flujo convertido puede cortarse antes del final físico del archivo.
        if (compatible && (!compatible.listo || (duracionTotal > 0 && !debeMarcarseVisto(tiempoReal(evento.currentTarget), duracionTotal)))) return;
        completar();
        if (siguiente) setCuenta(8);
    }

    return <section className="catalogo-reproduccion" aria-label="Reproducción">
        <h4>Reproducción</h4>
        <div role="status" aria-live="polite">{estado.detenida ? 'Reproducción detenida. La descarga se ha detenido y no continúa en segundo plano.' : estado.preparando ? 'Iniciando reproducción…' : datos?.estado === 'preparando' ? 'Preparando el vídeo; puede tardar varios minutos.' : datos?.estado === 'listo' ? (estadoVideo === 'esperando' ? 'Esperando datos para reproducir; puede tardar varios minutos.' : estadoVideo === 'reproduciendo' ? 'Reproduciendo vídeo.' : 'Vídeo preparado.') : ''}</div>
        {datos && <p>Descarga global: {Math.round(datos.progreso * 100)} % · Descargados: {datos.descargados} bytes · Velocidad: {datos.velocidad} bytes/s · Pares: {datos.pares}. El porcentaje global no garantiza que los datos necesarios para reproducir estén disponibles.</p>}
        {estado.error && <p role="alert" className="catalogo-error">{estado.error}</p>}
        {errorVisto && <div role="alert" className="catalogo-error"><p>No se pudo guardar la marca de visto.</p><button type="button" onClick={() => { setErrorVisto(false); setMarcarPendiente(true); }}>Volver a intentar</button></div>}
        {!estado.detenida && !estado.error && <button type="button" onClick={() => detenerRef.current?.()}>Parar la reproducción</button>}
        {datos?.estado === 'listo' && estado.videos.length > 1 && <label>Elige un vídeo
            <select value={indice} onChange={(evento) => setIndice(evento.target.value)}>
                <option value="">Selecciona un vídeo</option>
                {estado.videos.map((video) => <option key={video.indice} value={video.indice}>Vídeo {video.indice} · {video.tipo} · {video.tamano} bytes</option>)}
            </select>
        </label>}
        {videoListo && <div className={`reproductor con-controles-propios${enPantalla ? ' en-pantalla' : ''}${!activo && !pausado && !panel ? ' inactivo' : ''}`} ref={marcoRef} onMouseMove={mostrarControles} onTouchStart={mostrarControles}><video ref={videoRef} autoPlay onClick={() => { if (panel) setPanel(false); else alternarPausa(); }} onDurationChange={(evento) => { if (!compatible && Number.isFinite(evento.currentTarget.duration)) setDuracionNativa(evento.currentTarget.duration); }} src={compatible ? (compatible.listo ? `${rutaVideo}/compatible?inicio=${compatible.base}&audio=${compatible.audio ?? 0}${compatible.sub !== undefined ? `&sub=${compatible.sub}` : ''}` : undefined) : (estado.videoUrl || rutaVideo)} onLoadedMetadata={(evento) => { const v = evento.currentTarget; v.playbackRate = velocidad; if (!compatible && inicio > 0 && v.duration > inicio + 15) v.currentTime = inicio; }} onTimeUpdate={alAvanzar} onProgress={(evento) => { aplicarSaltoPendiente(evento.currentTarget); actualizarCargado(evento.currentTarget); }} onPlay={() => setPausado(false)} onVolumeChange={(evento) => { setSilenciado(evento.currentTarget.muted || evento.currentTarget.volume === 0); setVolumen(evento.currentTarget.volume); }} onLoadStart={() => setEstadoVideo('esperando')} onWaiting={() => setEstadoVideo('esperando')} onPlaying={() => setEstadoVideo('reproduciendo')} onPause={() => { setEstadoVideo(''); setPausado(true); }} onEnded={alTerminar} onError={(evento) => {
                if (!compatible) { pedirConversion(tiempoReal(evento.currentTarget)); return; }   // vídeo o audio no decodificable: se convierte
                setEstadoVideo(''); setEstado((actual) => ({ ...actual, error: compatible ? 'No se pudo convertir el audio de este vídeo. Prueba otra fuente.' : 'No se pudo reproducir este vídeo en el navegador.' })); }}>Tu navegador no permite reproducir vídeo.</video>
            {estadoVideo === 'esperando' && <p className="reproductor-espera" role="status">{compatible && !compatible.listo ? 'Preparando el vídeo convertido…' : 'Esperando datos del torrent…'}</p>}
            {subsAutomaticos && subExterno && <p className="reproductor-aviso" role="status">Subtítulos en castellano puestos solos: {subsAutomaticos}. Cámbialos en «Audio y subtítulos».</p>}
            {panel && <div className="panel-pistas" role="dialog" aria-label="Audio y subtítulos">
                <button type="button" className="panel-cerrar" onClick={() => setPanel(false)} aria-label="Cerrar"><Icono nombre="cerrar" /></button>
                <div className="panel-columna">
                    <h5>Audio</h5>
                    {pistas.length > 0 ? pistas.map((pista) => <button key={pista.indice} type="button" aria-pressed={(compatible?.audio ?? 0) === pista.indice} onClick={() => elegirAudio(pista.indice)}>{etiquetaPista(pista)}</button>)
                        : <p className="panel-nota">Pista original del archivo.</p>}
                </div>
                <div className="panel-columna">
                    <h5>Subtítulos</h5>
                    <button type="button" aria-pressed={valorSubtitulo === ''} onClick={() => elegirSubtitulo('')}>Desactivados</button>
                    {subtitulos.map((pista) => <button key={`s${pista.indice}`} type="button" aria-pressed={valorSubtitulo === `${pista.texto ? 't' : 'i'}${pista.indice}`} onClick={() => elegirSubtitulo(`${pista.texto ? 't' : 'i'}${pista.indice}`)}>{etiquetaSubtitulo(pista)}</button>)}
                    {online.resultados.length > 0 && <p className="panel-grupo">Online</p>}
                    {online.resultados.map((r) => <button key={`o${r.id}`} type="button" aria-pressed={valorSubtitulo === `o${r.id}`} onClick={() => elegirSubtitulo(`o${r.id}`)}>{etiquetaOnline(r)}</button>)}
                    <button type="button" className="panel-buscar" onClick={buscarOnline} disabled={online.estado === 'buscando'}>{online.estado === 'buscando' ? 'Buscando subtítulos online…' : online.resultados.length ? 'Buscar de nuevo online' : 'Buscar subtítulos online'}</button>
                    {online.estado === 'listo' && !online.resultados.length && <p className="panel-nota" role="status">No hay subtítulos en español online para este título.</p>}
                    {online.error && <p role="alert" className="catalogo-error">{online.error}</p>}
                    {subExterno && <div className="desfase-subs" role="group" aria-label="Ajustar la sincronía del subtítulo">
                        <span>Sincronía: <strong>{textoDesfase(desfaseExterno)}</strong></span>
                        <button type="button" onClick={() => ajustarDesfase(-0.5)} aria-label="Retrasar el subtítulo medio segundo">−0,5 s</button>
                        <button type="button" onClick={() => ajustarDesfase(0.5)} aria-label="Adelantar el subtítulo medio segundo">+0,5 s</button>
                        <button type="button" onClick={() => ajustarDesfase(0)} disabled={desfaseExterno === 0}>Restablecer</button>
                        <small>Si sale tarde, pulsa «+»; si sale pronto, «−».</small>
                    </div>}
                </div>
            </div>}
            <div className="controles-propios">
                <button type="button" onClick={alternarPausa} aria-label={pausado ? 'Reproducir' : 'Pausa'}><Icono nombre={pausado ? 'reproducir' : 'pausa'} /></button>
                <span className="controles-tiempo">{formatoTiempo(arrastre ?? posicion)} / {duracion > 0 ? formatoTiempo(duracion) : '—'}</span>
                {duracion > 0 ? <span className="controles-barra" onPointerMove={moverSobreBarra} onPointerLeave={() => { clearTimeout(relojMiniatura.current); setVista(null); }}>
                    {vista && <span className="miniatura-barra" aria-hidden="true" style={{ left: `${Math.max(8, Math.min(92, vista.porcentaje))}%` }}>
                        {miniaturaUrl && <span className="miniatura-imagen" style={{ width: MINIATURA.ancho, height: MINIATURA.alto, backgroundImage: `url(${miniaturaUrl})`, backgroundPosition: `-${miniaturaVista.columna * MINIATURA.ancho}px 0` }} />}
                        <span className="miniatura-tiempo">{formatoTiempo(vista.segundo)}</span>
                    </span>}
                    <span className="controles-cargado" aria-hidden="true" style={{ width: `${Math.min(100, Math.max(0, (cargadoHasta / duracion) * 100))}%` }} />
                    <input type="range" min="0" max={Math.floor(duracion)} step="1" value={Math.min(Math.floor(duracion), Math.floor(arrastre ?? posicion))} aria-label="Posición del vídeo"
                        aria-valuetext={`${formatoTiempo(arrastre ?? posicion)} de ${formatoTiempo(duracion)}; cargado hasta ${formatoTiempo(cargadoHasta)}`}
                        onChange={(evento) => setArrastre(Number(evento.target.value))}
                        onPointerUp={() => { if (arrastre !== null) { saltar(0, arrastre); setPosicion(arrastre); setArrastre(null); } }}
                        onKeyUp={() => { if (arrastre !== null) { saltar(0, arrastre); setPosicion(arrastre); setArrastre(null); } }} />
                </span> : <span className="controles-barra" />}
                <select className="controles-velocidad" value={velocidad} aria-label="Velocidad de reproducción" onChange={(evento) => setVelocidad(guardarVelocidad(almacen, Number(evento.target.value)))}>
                    {VELOCIDADES.map((v) => <option key={v} value={v}>{textoVelocidad(v)}</option>)}
                </select>
                {siguiente && <button type="button" onClick={siguiente.ir} aria-label="Siguiente episodio" title="Siguiente episodio"><Icono nombre="siguiente" /></button>}
                <button type="button" onClick={() => setPanel((abierto) => !abierto)} aria-label="Audio y subtítulos" aria-expanded={panel} title="Audio y subtítulos (C)" className={subExterno || subElegido !== null || compatible?.sub !== undefined ? 'con-subtitulos' : ''}><Icono nombre="subtitulos" /></button>
                <div className={`controles-volumen${volumenArrastrando ? ' volumen-arrastrando' : ''}`}
                    onMouseEnter={() => { volumenSobreRef.current = true; setActivo(true); clearTimeout(relojControles.current); }}
                    onMouseMove={(evento) => { evento.stopPropagation(); clearTimeout(relojControles.current); }}
                    onMouseLeave={() => { volumenSobreRef.current = false; if (!volumenArrastrando) mostrarControles(); }}
                    onFocus={() => { setActivo(true); clearTimeout(relojControles.current); }}
                    onBlur={(evento) => { if (!evento.currentTarget.contains(evento.relatedTarget)) mostrarControles(); }}>
                    <span className="controles-volumen-deslizador">
                        <input type="range" min="0" max="1" step="0.05" value={volumenVisible}
                            aria-label="Volumen" aria-valuetext={`${Math.round(volumenVisible * 100)} %`}
                            style={{ '--porcentaje-volumen': `${Math.round(volumenVisible * 100)}%` }}
                            onChange={(evento) => ajustarVolumen(Number(evento.currentTarget.value))}
                            onPointerDown={() => setVolumenArrastrando(true)} />
                    </span>
                    <button type="button" onClick={alternarSilencio} aria-label={silenciado ? 'Activar el sonido' : 'Silenciar'}><Icono nombre={silenciado ? 'silencio' : 'volumen'} /></button>
                </div>
                <button type="button" onClick={alternarPantalla} aria-label={enPantalla ? 'Salir de pantalla completa' : 'Pantalla completa'}><Icono nombre={enPantalla ? 'salirPantalla' : 'pantalla'} /></button>
            </div>
            {ventana && cuenta === null && <div className="siguiente-aviso saltar-aviso">
                <button type="button" className="boton-reproducir" onClick={() => saltar(0, ventana.destino)} title="Atajo: I"><Icono nombre="siguiente" /> {ventana.tipo === 'intro' ? 'Saltar intro' : 'Saltar créditos'}</button>
            </div>}
            {cuenta !== null && siguiente && <div className="siguiente-aviso" role="status">
                <p>Siguiente: {siguiente.nombre || `Episodio ${siguiente.numero}`} en {cuenta} s</p>
                <button type="button" className="boton-reproducir" onClick={siguiente.ir}><Icono nombre="reproducir" /> Ver ahora</button>
                <button type="button" onClick={() => setCuenta(null)}>Cancelar</button>
            </div>}
        </div>}
        {compatible?.sub !== undefined && <p role="status" className="aviso-sonido">Subtítulo de imagen incrustado: el vídeo se recodifica (más carga para el equipo) y se limita a 720p.</p>}
        {compatible?.exacto === false && subElegido !== null && <p role="status" className="aviso-sonido">No se pudo medir dónde arranca el vídeo convertido, así que los subtítulos se ocultan para que no salgan desfasados. Prueba a saltar de nuevo.</p>}
        {compatible && <div role="status" className="aviso-sonido">
            <p>Esta fuente trae un audio (AC3, DTS…) que el navegador no reproduce: TFlix lo está convirtiendo para que suene. Dentro de lo ya cargado los saltos son inmediatos; más allá tardan unos segundos.</p>
            {otraFuente && <button type="button" onClick={otraFuente}>Probar otra fuente</button>}
        </div>}
        {videoListo && <p className="atajos">Atajos: espacio pausa · F pantalla completa · M silencio · C audio y subtítulos · ← → saltan 10 s</p>}
    </section>;
}

function Fuentes({ datos, temporada, episodio, anime, automatica, ver = 0, alReproducir, siguiente, item, inicio }) {
    const [busqueda, setBusqueda] = useState(automatica ? 1 : 0);
    const [estado, setEstado] = useState({});
    const [reproduccion, setReproduccion] = useState(null);
    const reproductorRef = useRef(null);
    const secuencia = useRef(0);
    const [pendiente, setPendiente] = useState(ver > 0);
    const verPrevio = useRef(ver);
    const [filtros, setFiltros] = useState({});
    const probadas = useRef([]);
    const reproducir = (fuente) => { probadas.current = [...probadas.current, fuente.referencia]; setReproduccion({ referencia: fuente.referencia, nombre: fuente.nombre, idioma: fuente.idioma, inicio, clave: ++secuencia.current }); };
    const alternativa = estado.datos && mejorFuente(estado.datos.fuentes, probadas.current);
    const disponible = datos.tipo === 'pelicula' || (temporada !== '' && episodio !== '');

    useEffect(() => {
        if (!busqueda || !disponible) return;
        const controlador = new AbortController();
        let vigente = true;
        setEstado({ cargando: true });
        async function cargar() {
            try {
                const parametros = new URLSearchParams({ tipo: anime ? 'anime' : datos.tipo, id: String(datos.id), nombre: datos.titulo });
                if (datos.tipo === 'serie') {
                    parametros.set('temporada', temporada);
                    parametros.set('episodio', episodio);
                }
                const respuesta = await fetch(`/catalogo/fuentes?${parametros}`, { headers: { Accept: 'application/json' }, signal: controlador.signal });
                const resultado = await respuesta.json().catch(() => null);
                if (!respuesta.ok) {
                    const fallo = falloCatalogo(respuesta.status, typeof resultado?.error === 'string' ? resultado.error : '', 'No se pudieron buscar fuentes.', 'fuentes');
                    if (vigente) setEstado({ error: fallo.texto, sinReintento: !fallo.reintento });
                    return;
                }
                if (!resultado || !Array.isArray(resultado.fuentes) || !Array.isArray(resultado.proveedores) || resultado.fuentes.some((fuente) => !fuente || typeof fuente.nombre !== 'string' || typeof fuente.proveedor !== 'string') || resultado.proveedores.some((proveedor) => !proveedor || typeof proveedor.nombre !== 'string' || typeof proveedor.estado !== 'string')) throw new Error('No se pudieron leer las fuentes. Vuelve a intentarlo.');
                if (vigente) setEstado({ datos: resultado });
            } catch (error) {
                if (vigente) setEstado({ error: mensajeError(error, 'No se pudieron buscar fuentes. Vuelve a intentarlo.') });
            }
        }
        cargar();
        return () => { vigente = false; controlador.abort(); };
    }, [busqueda, disponible, datos.tipo, datos.id, datos.titulo, temporada, episodio]);

    // «Ver ahora»: reproduce la mejor fuente (la primera de la lista ordenada) en cuanto hay fuentes.
    useEffect(() => {
        if (ver === verPrevio.current) return;
        verPrevio.current = ver;
        const mejor = estado.datos && mejorFuente(estado.datos.fuentes);
        if (mejor) reproducir(mejor);
        else if (!estado.datos && disponible) { setPendiente(true); setBusqueda((valor) => valor || 1); }
    }, [ver]);
    useEffect(() => {
        if (!pendiente || !estado.datos) return;
        setPendiente(false);
        const mejor = mejorFuente(estado.datos.fuentes);
        if (mejor) reproducir(mejor);
    }, [pendiente, estado.datos]);
    useEffect(() => { if (estado.error) setPendiente(false); }, [estado.error]);
    useEffect(() => { alReproducir?.(!!reproduccion); }, [reproduccion]);
    useEffect(() => { if (reproduccion) reproductorRef.current?.scrollIntoView({ block: 'center', behavior: 'smooth' }); }, [reproduccion]);

    const fuentes = estado.datos?.fuentes ?? [];
    const hayCastellano = fuentes.some((fuente) => fuente.idioma === 'castellano');
    const idiomaFiltro = filtros.idioma ?? (hayCastellano ? 'castellano' : '');
    const visibles = filtrarFuentes(fuentes, { idioma: idiomaFiltro, calidad: filtros.calidad ?? '' });
    const recomendada = mejorFuente(visibles);
    const elegida = visibles.find((fuente) => fuente.referencia === filtros.elegida) ?? recomendada ?? visibles[0];
    const sinFuentesTexto = estado.datos && (estado.datos.proveedores.some((proveedor) => proveedor.estado === 'sin_id_imdb')
        ? 'No se encontró un identificador de IMDb para este título, necesario para buscar fuentes de Torrentio.'
        : estado.datos.proveedores.some((proveedor) => proveedor.estado === 'node_requerido')
            ? 'Falta Node.js para buscar torrents adicionales. Instálalo desde nodejs.org o consulta a quien administra TFlix.'
            : estado.datos.proveedores.some((proveedor) => proveedor.estado === 'ok')
                ? 'No se encontraron fuentes para este título. Puedes probar con otro título o episodio.'
                : 'No se encontraron fuentes porque Torrentio no está disponible o la configuración está incompleta. Avisa a quien administra TFlix.');

    return <section className="catalogo-fuentes" aria-label="Fuentes disponibles">
        {!disponible && <p>Selecciona una temporada y un episodio para buscar fuentes.</p>}
        {reproduccion && <div ref={reproductorRef} className="catalogo-reproductor"><Reproduccion key={reproduccion.clave} referencia={reproduccion.referencia} nombre={reproduccion.nombre} idiomaFuente={reproduccion.idioma} otraFuente={alternativa ? () => reproducir(alternativa) : null} item={item} temporada={temporada} episodio={episodio} inicio={reproduccion.inicio} siguiente={siguiente} /></div>}
        <div role="status" aria-live="polite" className="fuentes-estado">{estado.cargando ? 'Buscando fuentes…' : ''}</div>
        {estado.error && <div role="alert" className="catalogo-error"><p>{estado.error}</p>{!estado.sinReintento && <button type="button" onClick={() => setBusqueda((valor) => valor + 1)}>Volver a intentar</button>}</div>}
        {estado.datos && (!fuentes.length ? <p>{sinFuentesTexto}</p> : <div className="fuentes-panel">
            <div className="fuentes-cabecera">
                <h4>Fuentes <span>{visibles.length} de {fuentes.length}</span></h4>
                <label className="fuentes-filtro"><Icono nombre="filtro" /><span className="solo-lectores">Idioma</span>
                    <select value={idiomaFiltro} onChange={(evento) => setFiltros({ ...filtros, idioma: evento.target.value, elegida: null })}>
                        <option value="">Todos los idiomas</option>
                        {opcionesFiltro(fuentes, 'idioma').map((valor) => <option key={valor} value={valor}>{valor[0].toUpperCase() + valor.slice(1)}</option>)}
                    </select>
                </label>
                <label className="fuentes-filtro"><span className="solo-lectores">Calidad</span>
                    <select value={filtros.calidad ?? ''} onChange={(evento) => setFiltros({ ...filtros, calidad: evento.target.value, elegida: null })}>
                        <option value="">Todas las calidades</option>
                        {opcionesFiltro(fuentes, 'calidad').map((valor) => <option key={valor} value={valor}>{valor}</option>)}
                    </select>
                </label>
            </div>
            {!hayCastellano && <p className="fuentes-nota">No hay fuentes en castellano para este título.</p>}
            {!visibles.length ? <p className="fuentes-nota">Ninguna fuente cumple estos filtros.</p> : <div className="fuentes-eleccion">
                <label className="fuentes-select"><span className="solo-lectores">Fuente</span>
                    <select value={elegida?.referencia ?? ''} onChange={(evento) => setFiltros({ ...filtros, elegida: evento.target.value })}>
                        {visibles.map((fuente, indice) => <option key={fuente.referencia ?? indice} value={fuente.referencia}>{indice + 1}. {etiquetaLlana(fuente)}</option>)}
                    </select>
                </label>
                {typeof elegida?.referencia === 'string' && elegida.referencia.trim() && <button type="button" className="boton boton-principal" onClick={() => reproducir(elegida)}><Icono nombre="reproducir" /> Reproducir</button>}
            </div>}
            {elegida && <div className="fuente-elegida" aria-live="polite">
                <p className="fuentes-nota">{elegida === recomendada && 'Opción recomendada · '}{elegida.idioma === 'castellano' ? 'Castellano' : elegida.idioma === 'latino' ? 'Español latino' : 'Idioma sin confirmar'}</p>
                {fuentePuedeTardar(elegida) && <p className="fuentes-aviso"><Icono nombre="info" /> Pocas personas comparten esta fuente. Puede tardar en arrancar.</p>}
                {audioIncompatible(elegida.nombre) && <p className="fuentes-nota">TFlix preparará el sonido antes de reproducirlo.</p>}
                {elegida.pack && <p className="fuentes-nota">Pack de temporada: si no arranca el episodio correcto, elige el vídeo tras cargar.</p>}
                <details className="fuentes-info" key={elegida.referencia}>
                    <summary><Icono nombre="info" /> Detalles de la fuente</summary>
                    <p className="fuente-nombre">{etiquetaFuente(elegida)}</p>
                    <p>{elegida.proveedor}{Number.isInteger(elegida.semillas) ? ` · Personas compartiendo: ${elegida.semillas}` : ''}</p>
                </details>
            </div>}
            <details className="fuentes-info">
                <summary><Icono nombre="info" /> Proveedores y avisos</summary>
                <ul className="catalogo-proveedores">{estado.datos.proveedores.map((proveedor, indice) => <li key={indice}>{proveedor.nombre || 'Proveedor desconocido'}: {estadosProveedor[proveedor.estado] || 'estado desconocido'}</li>)}</ul>
                <p>El idioma y la calidad son etiquetas aproximadas y pueden ser incorrectas.</p>
                <p>Las fuentes P2P pueden incluir contenido protegido por derechos de autor. Reproduce solo contenido que tengas autorización para usar.</p>
            </details>
        </div>)}
    </section>;
}

const urlPosterGuardable = (poster) => (typeof poster === 'string' && /^\/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)$/i.test(poster) ? poster : null);
const urlTmdb = (ruta, tamano) => (typeof ruta === 'string' && /^\/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)$/i.test(ruta) ? `https://image.tmdb.org/t/p/${tamano}${ruta}` : null);

function Detalle({ seleccion, volver, verInicial, abrir, abrirBso }) {
    const salaDestino = useRef(null);   // hueco a la derecha del vídeo donde se pinta la sala
    const [enSala, setEnSala] = useState(false);
    const { cargando: cuentaCargando, solicitar, esVisto, alternarVisto } = useCuenta();
    useAlmacen();
    const [resumen, setResumen] = useState(null);
    const [saga, setSaga] = useState(null);
    const [media, setMedia] = useState(null);
    const [estado, setEstado] = useState({ cargando: true });
    const [intento, setIntento] = useState(0);
    const [temporada, setTemporada] = useState('');
    const [episodio, setEpisodio] = useState('');
    const [capitulos, setCapitulos] = useState({});
    const [intentoCapitulos, setIntentoCapitulos] = useState(0);
    const cerrarRef = useRef(null);
    const [ver, setVer] = useState(verInicial ? 1 : 0);
    const [reproduciendo, setReproduciendo] = useState(false);
    const [conTrailer, setConTrailer] = useState(false);
    const [progresoInicial] = useState(() => obtenerProgreso(almacen, seleccion));

    useEffect(() => { window.scrollTo({ top: 0 }); cerrarRef.current?.focus(); }, []);

    useEffect(() => {
        const controlador = new AbortController();
        let vigente = true;
        setEstado({ cargando: true });
        async function cargar() {
            try {
                const rutaDetalle = seleccion.catalogo === 'anime'
                    ? `/catalogo/anime/detalle/${encodeURIComponent(seleccion.id)}`
                    : `/catalogo/detalle/${seleccion.tipo}/${encodeURIComponent(seleccion.id)}`;
                const respuesta = await fetch(rutaDetalle, { headers: { Accept: 'application/json' }, signal: controlador.signal });
                const datos = await respuesta.json().catch(() => null);
                if (!respuesta.ok) {
                    const fallo = falloCatalogo(respuesta.status, typeof datos?.error === 'string' && datos.error ? datos.error : '', 'No se pudo cargar el detalle.');
                    throw Object.assign(new Error(fallo.texto), { sinReintento: !fallo.reintento });
                }
                if (!datos || datos.tipo !== seleccion.tipo || String(datos.id) !== String(seleccion.id)
                    || (seleccion.catalogo === 'anime' && datos.catalogo !== 'anime')
                    || typeof datos.titulo !== 'string' || !Array.isArray(datos.temporadas) || datos.temporadas.some((item) => !item || !Number.isInteger(item.numero) || (item.nombre !== null && typeof item.nombre !== 'string'))) throw new Error('No se pudo leer el detalle. Vuelve a intentarlo.');
                if (vigente) setEstado({ datos });
            } catch (error) {
                if (vigente) setEstado({ error: mensajeError(error, 'No se pudo cargar el detalle. Vuelve a intentarlo.'), sinReintento: error.sinReintento === true });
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
                const rutaTemporada = seleccion.catalogo === 'anime'
                    ? `/catalogo/anime/detalle/${encodeURIComponent(seleccion.id)}/temporadas/${encodeURIComponent(temporada)}`
                    : `/catalogo/detalle/serie/${encodeURIComponent(seleccion.id)}/temporadas/${encodeURIComponent(temporada)}`;
                const respuesta = await fetch(rutaTemporada, { headers: { Accept: 'application/json' }, signal: controlador.signal });
                const datos = await respuesta.json().catch(() => null);
                if (!respuesta.ok) {
                    const fallo = falloCatalogo(respuesta.status, typeof datos?.error === 'string' && datos.error ? datos.error : '', 'No se pudieron cargar los episodios.');
                    throw Object.assign(new Error(fallo.texto), { sinReintento: !fallo.reintento });
                }
                if (!datos || String(datos.numero) !== temporada || !Array.isArray(datos.episodios) || datos.episodios.some((item) => !item || !Number.isInteger(item.numero) || (item.nombre !== null && typeof item.nombre !== 'string'))) throw new Error('No se pudieron leer los episodios. Vuelve a intentarlo.');
                if (vigente) setCapitulos({ datos });
            } catch (error) {
                if (vigente) setCapitulos({ error: mensajeError(error, 'No se pudieron cargar los episodios. Vuelve a intentarlo.'), sinReintento: error.sinReintento === true });
            }
        }
        cargar();
        return () => { vigente = false; controlador.abort(); };
    }, [seleccion, temporada, intentoCapitulos]);

    // Series: elegir temporada y episodio solos (el último visto, o el primero) para poder dar a «Ver ahora» sin pensar.
    useEffect(() => {
        if (estado.datos?.tipo !== 'serie' || temporada !== '' || !estado.datos.temporadas.length) return;
        const temporadas = estado.datos.temporadas;
        const guardada = progresoInicial?.temporada && temporadas.some((item) => String(item.numero) === progresoInicial.temporada) ? progresoInicial.temporada : null;
        setTemporada(guardada ?? String((temporadas.find((item) => item.numero > 0) || temporadas[0]).numero));
    }, [estado.datos]);
    useEffect(() => {
        const episodios = capitulos.datos?.episodios;
        if (!episodios?.length || episodio !== '') return;
        setEpisodio(String((episodios.find((item) => progresoInicial?.temporada === temporada && String(item.numero) === progresoInicial.episodio) || episodios[0]).numero));
    }, [capitulos.datos]);

    // Cuenta la visita (una por hora y sesión) y trae la nota de la comunidad y qué amigos lo han reseñado.
    const claveTitulo = claveItem(seleccion);
    useEffect(() => {
        if (cuentaCargando || !estado.datos) return;
        solicitar(`/titulos/${claveTitulo}/visita`, 'POST').then(setResumen).catch(() => {});
    }, [cuentaCargando, claveTitulo, !!estado.datos]);
    useEffect(() => {
        const idSaga = estado.datos?.coleccion?.id;
        if (!idSaga) { setSaga(null); return undefined; }
        const controlador = new AbortController();
        fetch(`/catalogo/coleccion/${idSaga}`, { headers: { Accept: 'application/json' }, signal: controlador.signal })
            .then((respuesta) => (respuesta.ok ? respuesta.json() : null)).then((datos) => setSaga(datos && Array.isArray(datos.peliculas) ? datos : null)).catch(() => {});
        return () => controlador.abort();
    }, [estado.datos?.coleccion?.id]);

    const datos = estado.datos;
    const poster = datos && urlPoster(datos.poster);
    const fondo = datos && urlFondo(datos.fondo);
    const item = datos && { id: seleccion.id, tipo: seleccion.tipo, catalogo: seleccion.catalogo, titulo: datos.titulo, poster: datos.poster, fecha_estreno: datos.fecha_estreno };
    const siguiente = datos?.tipo === 'serie' ? siguienteEpisodio(capitulos.datos?.episodios, episodio) : null;
    const enSerie = datos?.tipo === 'serie';
    const progreso = obtenerProgreso(almacen, seleccion);
    const hayProgreso = progreso && progreso.tiempo > 10 && !debeMarcarseVisto(progreso.tiempo, progreso.duracion)
        && (!enSerie || (progreso.temporada === temporada && progreso.episodio === episodio));
    const nombreTemporada = datos?.temporadas.find((item) => String(item.numero) === temporada)?.nombre;
    const nombreEpisodio = capitulos.datos?.episodios.find((item) => String(item.numero) === episodio)?.nombre;
    const tipoTexto = seleccion.catalogo === 'anime' ? 'Anime' : datos?.tipo === 'serie' ? 'Serie' : 'Película';

    const marcaVisto = enSerie ? (episodio !== '' ? marcaEpisodio(temporada, episodio) : null) : '';
    const visto = marcaVisto !== null && esVisto(claveTitulo, marcaVisto);
    const textoProximoEp = datos?.proximo_episodio && textoProximo(datos.proximo_episodio);
    return <div className={`detalle-pagina${conTrailer && !reproduciendo ? ' trailer-activo' : ''}`}>
        {(fondo || poster) && <img className={`portada-fondo${fondo ? ' nitido' : ''}`} src={fondo || poster} alt="" />}
        {datos && !reproduciendo && <Trailer clave={datos.trailer} alActivar={setConTrailer} />}
        <div className="portada-degradado" aria-hidden="true" />
        <section className="catalogo-detalle" aria-label="Detalle del catálogo">
            <button ref={cerrarRef} type="button" className="detalle-volver" onClick={volver}><Icono nombre="atras" /> Volver</button>
            <div role="status" aria-live="polite">{estado.cargando ? 'Cargando detalle…' : ''}</div>
            {estado.cargando && <div className="esqueleto ventana-esqueleto" aria-hidden="true" />}
            {estado.error && <div role="alert" className="catalogo-error"><p>{estado.error}</p>{!estado.sinReintento && <button type="button" onClick={() => setIntento(intento + 1)}>Volver a intentar</button>}</div>}
            {datos && <>
                <div className="catalogo-detalle-contenido">
                    {poster ? <img src={poster} alt={`Póster de ${datos.titulo}`} /> : <p className="sin-poster">Póster no disponible</p>}
                    <div className="catalogo-detalle-texto">
                        <h3>{datos.titulo}</h3>
                        {datos.eslogan && <p className="eslogan">{datos.eslogan}</p>}
                        <p className="meta"><span className="meta-tipo">{tipoTexto}</span> · {typeof datos.fecha_estreno === 'string' && /^\d{4}/.test(datos.fecha_estreno) ? datos.fecha_estreno.slice(0, 4) : 'Año desconocido'}{datos.estado_serie ? ` · ${datos.estado_serie}` : ''}</p>
                        {(datos.generos?.length > 0 || datos.duracion || datos.valoracion || datos.clasificacion) && <p className="ficha-linea">
                            {datos.clasificacion && <span className="ficha-edad" title="Edad recomendada">{datos.clasificacion}</span>}
                            {datos.valoracion && <span className="ficha-nota" title="Nota en TMDB"><Icono nombre="estrella" relleno /> {String(datos.valoracion).replace('.', ',')}</span>}
                            {textoDuracion(datos.duracion) && <span>{textoDuracion(datos.duracion)}</span>}
                            {datos.generos?.map((genero) => <span key={genero} className="ficha-genero">{genero}</span>)}
                        </p>}
                        {(resumen?.visitas > 0 || resumen?.resenas?.total > 0) && <p className="ficha-linea ficha-comunidad">
                            {resumen.resenas.total > 0 && <span className="ficha-nota" title="Nota de los usuarios de TFlix"><Icono nombre="perfil" /> {String(resumen.resenas.media).replace('.', ',')} <small>({resumen.resenas.total} {resumen.resenas.total === 1 ? 'reseña' : 'reseñas'})</small></span>}
                            {resumen.visitas > 0 && <span>{textoVisitas(resumen.visitas)}</span>}
                        </p>}
                        {textoProximoEp && <p className="ficha-proximo"><span>Próximo episodio</span> {textoProximoEp}</p>}
                        <h4 className="solo-lectores">Sinopsis</h4><p className="sinopsis">{typeof datos.sinopsis === 'string' && datos.sinopsis.trim() ? datos.sinopsis : 'Sinopsis no disponible.'}</p>
                        {datos.direccion?.length > 0 && <p className="ficha-creditos"><span>{enSerie ? 'Creación' : 'Dirección'}</span> {datos.direccion.map((persona, i) => <React.Fragment key={persona.id}>{i > 0 && ', '}<button type="button" className="enlace-persona" onClick={() => navegar(`/persona/${persona.id}`)}>{persona.nombre}</button></React.Fragment>)}</p>}
                        {datos.reparto?.length > 0 && <p className="ficha-creditos"><span>Reparto</span> {datos.reparto.slice(0, 4).map((persona, i) => <React.Fragment key={persona.id}>{i > 0 && ', '}<button type="button" className="enlace-persona" onClick={() => navegar(`/persona/${persona.id}`)}>{persona.nombre}</button></React.Fragment>)}{datos.reparto.length > 4 && <a href="#reparto" className="enlace-persona"> y más…</a>}</p>}
                        <div className="portada-acciones">
                            <button type="button" className="boton boton-principal" disabled={enSerie && episodio === ''} onClick={() => setVer((valor) => valor + 1)}><Icono nombre="reproducir" /> {hayProgreso ? 'Reanudar' : 'Ver ahora'}</button>
                            <BotonLista item={item} />
                            <button type="button" className="boton boton-secundario" aria-pressed={visto} disabled={marcaVisto === null} onClick={() => alternarVisto(claveTitulo, marcaVisto).catch(() => {})}
                                title={marcaVisto === null ? 'Elige un episodio para marcarlo' : undefined}><Icono nombre={visto ? 'check' : 'ojo'} /> {enSerie ? (visto ? 'Episodio visto' : 'Marcar episodio') : (visto ? 'Vista' : 'Marcar como vista')}</button>
                            <AnadirALista item={item} />
                            <RecomendarAmigo item={item} />
                            <VerConAmigos item={item} destino={salaDestino} alCambiar={setEnSala} />
                            <button type="button" className="boton boton-secundario" onClick={() => abrirBso(item)}><Icono nombre="musica" /> Banda sonora</button>
                        </div>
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
                            {capitulos.datos.episodios.map((item) => <option key={item.numero} value={item.numero}>{item.numero}. {item.nombre || `Episodio ${item.numero}`}{esVisto(claveTitulo, marcaEpisodio(temporada, item.numero)) ? ' · visto' : ''}</option>)}
                        </select>
                    </label>}
                    <p role="status" aria-live="polite">{temporada === '' ? 'Ninguna temporada seleccionada.' : `Temporada seleccionada: ${nombreTemporada || temporada}. ${episodio === '' ? 'Ningún episodio seleccionado.' : `Episodio seleccionado: ${nombreEpisodio || episodio}.`}`}</p>
                </div>}
                <div className={`visor${enSala ? ' con-sala' : ''}`}>
                    <div className="visor-video">
                <Fuentes key={`${seleccion.catalogo}-${datos.tipo}-${datos.id}-${temporada}-${episodio}`} datos={datos} temporada={temporada} episodio={episodio} anime={seleccion.catalogo === 'anime'} automatica={datos.tipo === 'pelicula' || episodio !== ''} ver={ver} alReproducir={setReproduciendo} item={item} inicio={hayProgreso ? progreso.tiempo : 0}
                    siguiente={siguiente ? { numero: siguiente.numero, nombre: siguiente.nombre, ir: () => { setEpisodio(String(siguiente.numero)); setVer((valor) => valor + 1); } } : null} />
                    </div>
                    <aside ref={salaDestino} className="visor-sala" hidden={!enSala} />
                </div>
                {saga?.peliculas.length > 1 && <Fila titulo={`Saga: ${saga.nombre}`} items={saga.peliculas.map((pelicula) => ({ ...pelicula, actual: String(pelicula.id) === String(datos.id) }))} vista="inicio" abrir={abrir} />}
                {datos.reparto?.length > 0 && <section className="reparto" id="reparto" aria-labelledby="titulo-reparto">
                    <h4 id="titulo-reparto">Reparto</h4>
                    <ul className="reparto-lista">{datos.reparto.map((persona) => <li key={persona.id}><button type="button" onClick={() => navegar(`/persona/${persona.id}`)} aria-label={`Ficha de ${persona.nombre}`}>
                        <FotoPersona persona={persona} />
                        <strong>{persona.nombre}</strong>
                        {persona.personaje && <small>{persona.personaje}</small>}
                    </button></li>)}</ul>
                </section>}
                {datos.extras?.length > 0 && <section className="reparto" aria-labelledby="titulo-extras">
                    <h4 id="titulo-extras">Vídeos</h4>
                    <ul className="extras-lista">{datos.extras.map((video) => <li key={video.clave}><button type="button" onClick={() => setMedia({ tipo: 'video', valor: video.clave, nombre: video.nombre })}>
                        <span className="extra-miniatura"><img src={`https://i.ytimg.com/vi/${video.clave}/mqdefault.jpg`} alt="" loading="lazy" /><Icono nombre="reproducir" /></span>
                        <strong>{video.nombre}</strong><small>{video.tipo}</small>
                    </button></li>)}</ul>
                </section>}
                {datos.galeria?.length > 1 && <section className="reparto" aria-labelledby="titulo-galeria">
                    <h4 id="titulo-galeria">Imágenes</h4>
                    <ul className="extras-lista">{datos.galeria.map((ruta) => <li key={ruta}><button type="button" className="galeria-imagen" aria-label="Ver imagen grande" onClick={() => setMedia({ tipo: 'imagen', valor: ruta, nombre: 'Imagen de la película' })}><img src={urlTmdb(ruta, 'w300')} alt="" loading="lazy" /></button></li>)}</ul>
                </section>}
                {datos.recomendadas?.length > 0 && <Fila titulo="Te puede gustar" items={datos.recomendadas} vista="inicio" abrir={abrir} />}
                <Resenas clave={claveItem(item)} titulo={datos.titulo} poster={urlPosterGuardable(datos.poster)} />
                {media && <VentanaMedia cerrar={() => setMedia(null)} etiqueta={media.nombre}>
                    {media.tipo === 'video'
                        ? <iframe className="media-video" src={`https://www.youtube-nocookie.com/embed/${encodeURIComponent(media.valor)}?autoplay=1&rel=0`} title={media.nombre} allow="autoplay; encrypted-media; fullscreen" allowFullScreen />
                        : <img className="media-imagen" src={urlTmdb(media.valor, 'w1280')} alt={media.nombre} />}
                </VentanaMedia>}
            </>}
        </section>
    </div>;
}

// /pelicula/ID · /serie/ID · /anime/TIPO/ID  →  qué detalle abrir (o null si es la portada)
function rutaASeleccion(ruta) {
    const perfil = ruta.match(/^\/perfil\/(\d{1,12})\/?$/);
    if (perfil) return { perfil: perfil[1] };
    const persona = ruta.match(/^\/persona\/(\d{1,12})\/?$/);
    if (persona) return { persona: persona[1] };
    const m = ruta.match(/^\/(pelicula|serie)\/([A-Za-z0-9_-]+)\/?$/) || ruta.match(/^\/anime\/(pelicula|serie)\/([A-Za-z0-9_-]+)\/?$/);
    if (!m) return null;
    return ruta.startsWith('/anime/') ? { catalogo: 'anime', tipo: m[1], id: m[2] } : { catalogo: 'tmdb', tipo: m[1], id: m[2] };
}

const vistas = [['inicio', 'Inicio'], ['populares', 'Películas'], ['tendencias', 'Tendencias'], ['anime', 'Anime'], ['milista', 'Mi lista'], ['bso', 'BSO'], ['social', 'Social']];
const textoTipo = (item, vista) => (vista === 'anime' || item.catalogo === 'anime' ? 'Anime' : item.tipo === 'serie' ? 'Serie' : 'Película');

// Pide una lista al catálogo y valida su forma; devuelve {resultados, total_paginas, ...} o lanza un error con mensaje comprensible.
async function pedirLista(ruta, parametros, senal) {
    const respuesta = await fetch(`/catalogo/${ruta}?${parametros}`, { headers: { Accept: 'application/json' }, signal: senal });
    const datos = await respuesta.json().catch(() => null);
    if (!respuesta.ok) {
        const fallo = falloCatalogo(respuesta.status, typeof datos?.error === 'string' && datos.error ? datos.error : '', 'No se pudo cargar el catálogo.');
        throw Object.assign(new Error(fallo.texto), { sinReintento: !fallo.reintento });
    }
    const resultados = ruta === 'peliculas' ? datos?.peliculas : datos?.resultados;
    const valido = ruta === 'buscar/personas'
        ? (item) => item?.tipo === 'persona' && Number.isSafeInteger(item.id) && item.id > 0 && typeof item.nombre === 'string'
        : (item) => !!item && typeof item.titulo === 'string' && (ruta === 'peliculas' || ['pelicula', 'serie'].includes(item.tipo));
    if (!Array.isArray(resultados) || !Number.isInteger(datos.total_paginas) || datos.total_paginas < 0 || !Number.isInteger(datos.total_resultados) || datos.total_resultados < 0 || !resultados.every(valido)) throw new Error('No se pudo leer el catálogo. Vuelve a intentarlo.');
    datos.resultados = resultados.map((item) => ({ ...item, tipo: item.tipo || 'pelicula' }));
    return datos;
}

// Película destacada que ha fijado el superadmin: {id, titulo, poster, sinopsis, fecha_estreno} o null (si no hay o algo falla, se usa la automática).
async function pedirDestacada(senal) {
    try {
        const fija = await (await fetch('/comunidad/destacada', { headers: { Accept: 'application/json' }, signal: senal })).json();
        if (!Number.isSafeInteger(fija?.destacada?.id)) return null;
        const respuesta = await fetch(`/catalogo/detalle/pelicula/${fija.destacada.id}`, { headers: { Accept: 'application/json' }, signal: senal });
        const d = respuesta.ok ? await respuesta.json() : null;
        return d && d.id === fija.destacada.id && typeof d.titulo === 'string'
            ? { id: d.id, tipo: 'pelicula', catalogo: 'tmdb', titulo: d.titulo, poster: d.poster ?? null, sinopsis: d.sinopsis ?? '', fecha_estreno: d.fecha_estreno ?? null } : null;
    } catch { return null; }
}

// Carga la IFrame Player API de YouTube una sola vez (no necesita clave).
let apiYoutubeCargada = null;
function cargarApiYoutube() {
    if (window.YT?.Player) return Promise.resolve(window.YT);
    apiYoutubeCargada ??= new Promise((resolver, rechazar) => {
        const previa = window.onYouTubeIframeAPIReady;
        window.onYouTubeIframeAPIReady = () => { previa?.(); resolver(window.YT); };
        const guion = document.createElement('script');
        guion.src = 'https://www.youtube.com/iframe_api';
        guion.onerror = () => { apiYoutubeCargada = null; rechazar(new Error('No se pudo cargar YouTube.')); };
        document.head.append(guion);
    });
    return apiYoutubeCargada;
}

// Tráiler silenciado del avance: se muestra solo cuando YouTube confirma que está sonando (estado 1);
// mientras arranca o si se pausa, se ve la imagen de la película.
function TraillerSilencioso({ clave, titulo }) {
    const contenedor = useRef(null);
    const [sonando, setSonando] = useState(false);
    useEffect(() => {
        let vigente = true;
        let reproductor = null;
        cargarApiYoutube().then((YT) => {
            if (!vigente || !contenedor.current) return;
            reproductor = new YT.Player(contenedor.current, {
                videoId: clave, width: '100%', height: '100%',
                playerVars: { autoplay: 1, mute: 1, controls: 0, disablekb: 1, fs: 0, iv_load_policy: 3, modestbranding: 1, rel: 0, playsinline: 1 },
                events: {
                    onReady: (evento) => { evento.target.mute(); evento.target.playVideo(); },
                    onStateChange: (evento) => { if (vigente) setSonando(evento.data === 1); },
                },
            });
        }).catch(() => {});
        return () => { vigente = false; try { reproductor?.destroy(); } catch { /* ya retirado */ } };
    }, [clave]);
    return <div className={`tarjeta-flotante-trailer${sonando ? ' sonando' : ''}`} aria-label={`Tráiler de ${titulo}`}><div ref={contenedor} /></div>;
}

// Ficha breve de una película para el avance de la tarjeta: se pide a la ficha completa una vez y queda en memoria.
const fichasTarjeta = new Map();
async function fichaDeTarjeta(id) {
    if (fichasTarjeta.has(id)) return fichasTarjeta.get(id);
    const d = await fetch(`/catalogo/detalle/pelicula/${id}`, { headers: { Accept: 'application/json' } }).then((r) => (r.ok ? r.json() : null)).catch(() => null);
    const ficha = d && typeof d === 'object' ? {
        fondo: urlFondo(d.fondo), trailer: typeof d.trailer === 'string' ? d.trailer : null, sinopsis: typeof d.sinopsis === 'string' ? d.sinopsis : '',
        duracion: d.duracion, valoracion: d.valoracion, clasificacion: d.clasificacion, generos: Array.isArray(d.generos) ? d.generos.slice(0, 3) : [],
        anio: typeof d.fecha_estreno === 'string' ? d.fecha_estreno.slice(0, 4) : '',
    } : null;
    fichasTarjeta.set(id, ficha);
    return ficha;
}

function Tarjeta({ item, vista, abrir }) {
    const { esVisto } = useCuenta();
    const poster = urlPoster(item.poster);
    const visto = esVisto(claveItem(item));
    const meta = item.etiqueta || `${textoTipo(item, vista)}${item.fecha_estreno ? ` · ${item.fecha_estreno.slice(0, 4)}` : ''}`;
    // Solo películas. A los 3 s de hover se abre el avance horizontal con la ficha; a los 3 s de abrirse, el tráiler silenciado sustituye a la imagen.
    const pelicula = item.tipo === 'pelicula' && item.catalogo !== 'anime';
    const boton = useRef(null);
    const cierre = useRef(null);
    const [sobre, setSobre] = useState(false);
    const [abierta, setAbierta] = useState(false);
    const [conTrailer, setConTrailer] = useState(false);
    const [ficha, setFicha] = useState(null);
    const [sitio, setSitio] = useState(null);
    useEffect(() => {
        if (!sobre || !pelicula || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return undefined;
        let vigente = true;
        const pedir = setTimeout(() => { fichaDeTarjeta(item.id).then((f) => { if (vigente && f) setFicha(f); }); }, 1000);
        const abrirAvance = setTimeout(() => {
            if (!vigente || !boton.current) return;
            const r = boton.current.getBoundingClientRect();
            const ancho = Math.min(Math.max(r.width * 1.9, 340), 440);
            const alto = ancho * 9 / 16 + 230;
            setSitio({ ancho, left: Math.min(Math.max(r.left + r.width / 2 - ancho / 2, 16), window.innerWidth - ancho - 16), top: Math.min(Math.max(r.top, 16), Math.max(16, window.innerHeight - alto - 16)) });
            setAbierta(true);
        }, 3000);
        const poner = setTimeout(() => { if (vigente) setConTrailer(true); }, 6000);
        return () => { vigente = false; clearTimeout(pedir); clearTimeout(abrirAvance); clearTimeout(poner); setAbierta(false); setConTrailer(false); };
    }, [sobre, pelicula, item.id]);
    useEffect(() => {   // el avance se cierra al desplazar la página o cambiar su tamaño, porque iría descolocado
        if (!abierta) return undefined;
        const cerrar = () => setSobre(false);
        window.addEventListener('scroll', cerrar, { passive: true });
        window.addEventListener('resize', cerrar);
        return () => { window.removeEventListener('scroll', cerrar); window.removeEventListener('resize', cerrar); };
    }, [abierta]);
    const entrar = () => { clearTimeout(cierre.current); setSobre(true); };
    const salir = () => { clearTimeout(cierre.current); cierre.current = setTimeout(() => setSobre(false), 150); };
    useEffect(() => () => clearTimeout(cierre.current), []);
    return <>
    <button type="button" className={`tarjeta${item.actual ? ' tarjeta-actual' : ''}`} ref={boton} onMouseEnter={entrar} onMouseLeave={salir} onFocus={entrar} onBlur={salir} aria-label={`Ver detalle de ${item.titulo}${item.etiqueta ? `, ${item.etiqueta}` : ''}${visto ? ' (vista)' : ''}`} aria-current={item.actual ? 'true' : undefined} onClick={() => abrir(item)}>
        {visto && <span className="tarjeta-visto" aria-hidden="true"><Icono nombre="check" /></span>}
        {item.etiqueta && <span className="tarjeta-etiqueta" aria-hidden="true">{item.etiqueta}</span>}
        {poster ? <img src={poster} alt="" loading="lazy" /> : <span className="tarjeta-vacia" aria-hidden="true">{item.titulo}</span>}
        <span className="tarjeta-pie"><span className="tarjeta-titulo">{item.titulo}</span><span className="tarjeta-meta">{meta}</span></span>
        {item.progreso > 0 && <span className="tarjeta-progreso" aria-hidden="true"><span style={{ width: `${Math.min(100, Math.round(item.progreso * 100))}%` }} /></span>}
    </button>
    {abierta && ficha && sitio && createPortal(<div className="tarjeta-flotante" style={{ left: sitio.left, top: sitio.top, width: sitio.ancho }} role="group" aria-label={`Avance de ${item.titulo}`}
        onMouseEnter={entrar} onMouseLeave={salir} onFocus={entrar} onBlur={salir}>
        <div className="tarjeta-flotante-medio">
            {(ficha.fondo || urlPoster(item.poster)) && <img src={ficha.fondo || urlPoster(item.poster)} alt="" />}
            {conTrailer && ficha.trailer && <TraillerSilencioso clave={ficha.trailer} titulo={item.titulo} />}
        </div>
        <div className="tarjeta-flotante-cuerpo">
            <h3>{item.titulo}</h3>
            <div className="tarjeta-flotante-acciones">
                <button type="button" className="boton boton-principal" onClick={() => { setSobre(false); abrir(item); }}><Icono nombre="reproducir" /> Ver ahora</button>
                <BotonLista item={item} />
            </div>
            <p className="tarjeta-flotante-meta">
                {ficha.clasificacion && <span className="tarjeta-flotante-edad">{ficha.clasificacion}</span>}
                {ficha.anio && <span>{ficha.anio}</span>}
                {textoDuracion(ficha.duracion) && <span>{textoDuracion(ficha.duracion)}</span>}
                {Number.isFinite(ficha.valoracion) && ficha.valoracion > 0 && <span>★ {ficha.valoracion.toFixed(1)}</span>}
            </p>
            {ficha.generos.length > 0 && <p className="tarjeta-flotante-generos">{ficha.generos.join(' · ')}</p>}
            {ficha.sinopsis && <p className="tarjeta-flotante-sinopsis">{ficha.sinopsis}</p>}
        </div>
    </div>, document.body)}
    </>;
}

// «alQuitar» (opcional) pone una cruz en la esquina de cada tarjeta: la tarjeta se desvanece, la fila se cierra sobre el hueco y después se llama a alQuitar(item).
const DURACION_QUITAR = 320;
function Fila({ titulo, items, vista, abrir, alQuitar = null }) {
    const pista = useRef(null);
    const [saliendo, setSaliendo] = useState([]);
    const [aviso, setAviso] = useState('');
    const mover = (sentido) => pista.current?.scrollBy({ left: sentido * pista.current.clientWidth * 0.85, behavior: 'smooth' });
    const clave = (item) => `${item.tipo}-${item.id}`;
    function quitar(evento, item) {
        const li = evento.currentTarget.closest('li');
        const vecino = li?.nextElementSibling ?? li?.previousElementSibling;
        const foco = vecino?.querySelector('button.tarjeta');
        const espera = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 0 : DURACION_QUITAR;
        setSaliendo((actuales) => [...actuales, clave(item)]);
        setTimeout(() => {
            alQuitar(item);
            setSaliendo((actuales) => actuales.filter((k) => k !== clave(item)));
            setAviso(`«${item.titulo}» se ha quitado de ${titulo}.`);
            foco?.focus();
        }, espera);
    }
    return <section className="fila" aria-label={titulo}>
        <h2>{titulo}</h2>
        <div className="fila-marco">
            <button type="button" className="fila-flecha fila-flecha-izq" aria-label={`Desplazar ${titulo} a la izquierda`} onClick={() => mover(-1)}>‹</button>
            <ul className="fila-pista" ref={pista}>{items.map((item) => <li key={clave(item)} className={saliendo.includes(clave(item)) ? 'saliendo' : undefined}>
                <Tarjeta item={item} vista={vista} abrir={abrir} />
                {alQuitar && <button type="button" className="tarjeta-quitar" aria-label={`Quitar «${item.titulo}» de ${titulo}`} title={`Quitar de ${titulo}`} onClick={(evento) => quitar(evento, item)} tabIndex={saliendo.includes(clave(item)) ? -1 : 0}><Icono nombre="cerrar" /></button>}
            </li>)}</ul>
            <button type="button" className="fila-flecha fila-flecha-der" aria-label={`Desplazar ${titulo} a la derecha`} onClick={() => mover(1)}>›</button>
        </div>
        <p role="status" className="solo-lectores">{aviso}</p>
    </section>;
}

const filasRemotas = [
    ['Series populares', 'filas/series-populares'], ['Acción', 'filas/accion'], ['Comedia', 'filas/comedia'], ['Anime en tendencia', 'anime-tendencia'],
    ['Ciencia ficción', 'filas/ciencia-ficcion'], ['Terror', 'filas/terror'], ['Animación', 'filas/animacion'], ['Drama', 'filas/drama'],
];

// Fila que se pide solo cuando se acerca a la pantalla; si falla, desaparece sin romper el inicio.
function FilaRemota({ titulo, ruta, abrir }) {
    const marco = useRef(null);
    const [visible, setVisible] = useState(false);
    const [items, setItems] = useState(null);

    useEffect(() => {
        if (!('IntersectionObserver' in window)) { setVisible(true); return undefined; }
        const observador = new IntersectionObserver(([entrada]) => { if (entrada.isIntersecting) { setVisible(true); observador.disconnect(); } }, { rootMargin: '400px' });
        if (marco.current) observador.observe(marco.current);
        return () => observador.disconnect();
    }, []);

    useEffect(() => {
        if (!visible) return undefined;
        const controlador = new AbortController();
        let vigente = true;
        pedirLista(ruta, new URLSearchParams(), controlador.signal).then((datos) => { if (vigente) setItems(datos.resultados); }).catch(() => { if (vigente) setItems([]); });
        return () => { vigente = false; controlador.abort(); };
    }, [visible, ruta]);

    return <div ref={marco}>{items === null ? <div className="esqueleto fila-esqueleto" aria-hidden="true" /> : items.length > 0 && <Fila titulo={titulo} items={items} vista="inicio" abrir={abrir} />}</div>;
}

// Se monta de nuevo al cambiar de cuenta. No se guarda el resultado privado en el navegador.
function FilasPorqueViste({ abrir }) {
    const [filas, setFilas] = useState([]);
    useEffect(() => {
        const controlador = new AbortController();
        fetch('/comunidad/porque-viste', { headers: { Accept: 'application/json' }, cache: 'no-store', signal: controlador.signal })
            .then((respuesta) => respuesta.ok ? respuesta.json() : null)
            .then((datos) => {
                if (controlador.signal.aborted || !Array.isArray(datos?.filas)) return;
                setFilas(datos.filas.filter((fila) => Number.isSafeInteger(fila?.origen) && Array.isArray(fila.resultados) && fila.resultados.length
                    && fila.resultados.every((item) => item?.tipo === 'pelicula' && Number.isSafeInteger(item.id) && typeof item.titulo === 'string')));
            }).catch(() => {}); // Son filas opcionales: si no están disponibles se conserva el inicio habitual.
        return () => controlador.abort();
    }, []);

    return filas.map((fila) => <Fila key={fila.origen} titulo={`Porque viste ${fila.titulo?.trim() || 'una película que te gustó'}`} items={fila.resultados} vista="inicio" abrir={abrir} />);
}

const idSerieTmdb = (valor) => {
    const texto = String(valor ?? '');
    return /^[1-9][0-9]{0,11}$/.test(texto) ? texto : null;
};

// La semana se calcula en el servidor. El navegador solo envía los TMDB de «Seguir viendo» y «Mi lista».
function FilaEstrenos({ series, abrir }) {
    const [resultados, setResultados] = useState([]);
    const claveSeries = series.join(',');

    useEffect(() => {
        const controlador = new AbortController();
        const parametros = new URLSearchParams();
        if (claveSeries) parametros.set('series', claveSeries);
        pedirLista('estrenos-semana', parametros, controlador.signal).then((datos) => {
            if (controlador.signal.aborted) return;
            setResultados(datos.resultados.filter((item) => ['pelicula', 'serie'].includes(item.tipo)
                && Number.isSafeInteger(item.id) && item.id > 0 && typeof item.titulo === 'string'
                && /^[0-9]{4}-[0-9]{2}-[0-9]{2}$/.test(item.fecha_estreno ?? '') && typeof item.etiqueta === 'string'));
        }).catch(() => { if (!controlador.signal.aborted) setResultados([]); });

        return () => controlador.abort();
    }, [claveSeries]);

    return resultados.length > 0 && <Fila titulo="Sale esta semana" items={resultados} vista="inicio" abrir={abrir} />;
}

function Inicio({ abrir }) {
    const [estado, setEstado] = useState({ cargando: true });
    const [intento, setIntento] = useState(0);
    const [extra, setExtra] = useState(null);
    const [conTrailer, setConTrailer] = useState(false);
    const [recomendaciones, setRecomendaciones] = useState([]);
    const pistaRecomendaciones = useRef(null);
    const ultimasRecomendaciones = useRef([]);
    const { viendo } = useAlmacen();
    const lista = useMiLista();
    const { usuario, vistos, listas } = useCuenta();
    const seleccionListas = usuario ? leerListasInicio(almacen, usuario.id) : null;   // se elige en Ajustes › Inicio
    const tienePeliculasVistas = usuario && vistos.some(({ clave, marca }) => marca === '' && clave.startsWith('tmdb-pelicula-'));
    const seriesSeguidas = [...new Set([...viendo.map((entrada) => entrada.item), ...lista]
        .filter((item) => item?.tipo === 'serie' && item.catalogo !== 'anime')
        .map((item) => idSerieTmdb(item.id)).filter(Boolean))].slice(0, 20);

    useEffect(() => {
        const controlador = new AbortController();
        let vigente = true;
        setEstado({ cargando: true });
        Promise.all([pedirLista('peliculas', new URLSearchParams({ pagina: '1' }), controlador.signal), pedirLista('tendencias', new URLSearchParams({ pagina: '1' }), controlador.signal), pedirDestacada(controlador.signal)])
            .then(([populares, tendencias, fijada]) => { if (vigente) setEstado({ populares: populares.resultados, tendencias: tendencias.resultados, fijada }); })
            .catch((error) => { if (vigente) setEstado({ error: mensajeError(error, 'No se pudo cargar el catálogo.'), sinReintento: error.sinReintento === true }); });
        return () => { vigente = false; controlador.abort(); };
    }, [intento]);

    const peliculasRecomendables = [...new Map([...(estado.populares ?? []), ...(estado.tendencias ?? [])]
        .filter((item) => item?.tipo === 'pelicula')
        .map((item) => [claveItem(item), item])).values()];
    const moverRecomendaciones = (sentido) => pistaRecomendaciones.current?.scrollBy({
        left: sentido * pistaRecomendaciones.current.clientWidth * 0.85,
        behavior: 'smooth',
    });
    function recomendarAleatoria() {
        if (!peliculasRecomendables.length) return;
        const elegidas = elegirAleatorias(peliculasRecomendables, ultimasRecomendaciones.current);
        ultimasRecomendaciones.current = elegidas.map(claveItem);
        setRecomendaciones(elegidas);
    }

    // La película que ha designado el superadmin manda; si no hay (o falla), la primera popular con póster y sinopsis.
    const destacada = estado.fijada || estado.populares?.find((item) => urlPoster(item.poster) && typeof item.sinopsis === 'string' && item.sinopsis.trim()) || estado.populares?.[0];

    // Fondo real y tráiler de la película destacada (si falla, se queda el póster).
    useEffect(() => {
        if (!destacada) return undefined;
        const controlador = new AbortController();
        fetch(`/catalogo/detalle/pelicula/${encodeURIComponent(destacada.id)}`, { headers: { Accept: 'application/json' }, signal: controlador.signal })
            .then((respuesta) => (respuesta.ok ? respuesta.json() : null)).then((datos) => setExtra(datos && { fondo: urlFondo(datos.fondo), trailer: datos.trailer })).catch(() => {});
        return () => controlador.abort();
    }, [destacada?.id]);

    if (estado.cargando) return <div className="inicio" aria-busy="true"><div role="status" aria-live="polite" className="solo-lectores">Cargando catálogo…</div><div className="esqueleto portada-esqueleto" aria-hidden="true" /><div className="esqueleto fila-esqueleto" aria-hidden="true" /></div>;
    if (estado.error) return <div role="alert" className="catalogo-error estado-vacio"><p>{estado.error}</p>{!estado.sinReintento && <button type="button" onClick={() => setIntento(intento + 1)}>Volver a intentar</button>}</div>;

    const fondo = (extra?.fondo) || (destacada && urlPoster(destacada.poster));
    const itemDestacada = destacada && { id: destacada.id, tipo: 'pelicula', catalogo: 'tmdb', titulo: destacada.titulo, poster: destacada.poster, fecha_estreno: destacada.fecha_estreno };
    return <div className="inicio">
        {destacada && <section className={`portada${conTrailer ? ' trailer-activo' : ''}`} aria-label="Destacado">
            {fondo && <img className={`portada-fondo${extra?.fondo ? ' nitido' : ''}`} src={fondo} alt="" />}
            <Trailer clave={extra?.trailer} alActivar={setConTrailer} />
            <div className="portada-degradado" aria-hidden="true" />
            <div className="portada-texto">
                <p className="etiqueta"><span className="marca-icono" aria-hidden="true">T</span> PELÍCULA DESTACADA</p>
                <h1>{destacada.titulo}</h1>
                <p className="descripcion">{typeof destacada.sinopsis === 'string' && destacada.sinopsis.trim() ? destacada.sinopsis : 'Descubre esta película y consulta sus fuentes para verla.'}</p>
                <div className="portada-acciones">
                    <button type="button" className="boton boton-principal" onClick={() => abrir(destacada, true)}><Icono nombre="reproducir" /> Reproducir</button>
                    <button type="button" className="boton boton-secundario" onClick={() => abrir(destacada)}><Icono nombre="info" /> Más información</button>
                    <BotonLista item={itemDestacada} />
                </div>
            </div>
        </section>}
        <div className="filas">
            {viendo.length > 0 && <Fila titulo="Seguir viendo" items={viendo.map((e) => ({ ...e.item, progreso: e.duracion > 0 ? e.tiempo / e.duracion : 0.1 }))} vista="inicio" abrir={abrir} alQuitar={(item) => { quitarProgreso(almacen, item); avisarCambio(); }} />}
            {usuario
                ? listasParaInicio(listas, seleccionListas).map((l) => <Fila key={`lista-${l.id}`} titulo={l.rol === 'colaborador' ? `${l.nombre} · de ${l.propietario.name}` : l.nombre} items={l.elementos} vista="inicio" abrir={abrir} />)
                : lista.length > 0 && <Fila titulo="Mi lista" items={lista} vista="inicio" abrir={abrir} />}
            <FilaEstrenos series={seriesSeguidas} abrir={abrir} />
            {tienePeliculasVistas && <FilasPorqueViste key={usuario.id} abrir={abrir} />}
            {estado.tendencias.length > 0 && <Fila titulo="Tendencias ahora" items={estado.tendencias} vista="tendencias" abrir={abrir} />}
            {estado.populares.length > 0 && <Fila titulo="Películas populares" items={estado.populares} vista="populares" abrir={abrir} />}
            <section className="fila recomendacion-aleatoria" aria-labelledby="recomendacion-aleatoria-titulo">
                <h2 id="recomendacion-aleatoria-titulo">¿No sabes qué ver? Clica este botón</h2>
                <div className="recomendacion-aleatoria-accion">
                    <button type="button" className="boton boton-secundario" onClick={recomendarAleatoria} disabled={peliculasRecomendables.length === 0}>
                        {recomendaciones.length ? 'Elegir otras películas' : 'Elegir películas aleatorias'}
                    </button>
                </div>
                <div className="recomendacion-aleatoria-resultado fila-marco" aria-live="polite" aria-atomic="true">
                    {recomendaciones.length > 0 && <>
                        <button type="button" className="fila-flecha fila-flecha-izq" aria-label="Desplazar películas recomendadas a la izquierda" onClick={() => moverRecomendaciones(-1)}>‹</button>
                        <ul className="fila-pista recomendacion-aleatoria-pista" ref={pistaRecomendaciones}>
                            {recomendaciones.map((item) => <li key={claveItem(item)}><Tarjeta item={item} vista="inicio" abrir={abrir} /></li>)}
                        </ul>
                        <button type="button" className="fila-flecha fila-flecha-der" aria-label="Desplazar películas recomendadas a la derecha" onClick={() => moverRecomendaciones(1)}>›</button>
                        <span className="solo-lectores">Películas recomendadas: {recomendaciones.map((item) => item.titulo).join(', ')}.</span>
                    </>}
                </div>
            </section>
            {filasRemotas.map(([titulo, ruta]) => <FilaRemota key={ruta} titulo={titulo} ruta={ruta} abrir={abrir} />)}
        </div>
    </div>;
}

function FiltrosPeliculas({ filtros, aplicar }) {
    const [borrador, setBorrador] = useState(filtros);
    useEffect(() => { setBorrador(filtros); }, [filtros]);
    const cambiar = ({ target }) => setBorrador((actual) => ({ ...actual, [target.name]: target.value }));
    return <form className="catalogo-filtros-peliculas" aria-label="Filtros de películas" onSubmit={(evento) => {
        evento.preventDefault();
        aplicar(leerFiltros(new URLSearchParams(new FormData(evento.currentTarget))));
    }}>
        <label className="catalogo-filtro">Género<select name="genero" value={borrador.genero} onChange={cambiar}>
            <option value="">Todos los géneros</option>
            {generosPeliculas.map(([id, nombre]) => <option value={id} key={id}>{nombre}</option>)}
        </select></label>
        <label className="catalogo-filtro">Año<input type="number" name="anio" min="1888" max={anioMaximo()} placeholder="Cualquier año" value={borrador.anio} onChange={cambiar} /></label>
        <label className="catalogo-filtro">Nota mínima (de 10)<input type="number" name="nota" min="0" max="10" step="any" placeholder="Cualquier nota" value={borrador.nota} onChange={cambiar} /></label>
        <div className="catalogo-acciones-filtros">
            <button type="submit" className="boton boton-principal">Aplicar filtros</button>
            <button type="button" className="boton boton-secundario" onClick={() => aplicar(leerFiltros(new URLSearchParams()))}>Limpiar</button>
        </div>
    </form>;
}

export default function Catalogo() {
    const [bienvenida, setBienvenida] = useState(() => debeMostrarBienvenida(almacen));
    const marcaCabecera = useRef(null);
    const [rutaInicial] = useState(() => leerVistaPeliculas(window.location.search));
    const [pagina, setPagina] = useState(rutaInicial.activa ? rutaInicial.pagina : 1);
    const [filtrosPeliculas, setFiltrosPeliculas] = useState(rutaInicial.filtros);
    const [intento, setIntento] = useState(0);
    const [estado, setEstado] = useState({ cargando: true });
    const [vista, setVista] = useState(rutaInicial.activa ? 'populares' : 'inicio');
    const [texto, setTexto] = useState('');
    const [consulta, setConsulta] = useState('');
    const [tipo, setTipo] = useState('todos');
    const [pestana, setPestana] = useState('titulos');
    const [paginaPersonas, setPaginaPersonas] = useState(1);
    const [personas, setPersonas] = useState({});
    const [intentoPersonas, setIntentoPersonas] = useState(0);
    const [seleccion, setSeleccion] = useState(() => rutaASeleccion(window.location.pathname));
    const [solida, setSolida] = useState(false);
    const [verInicial, setVerInicial] = useState(false);
    const [sugerencias, setSugerencias] = useState([]);
    const [abiertas, setAbiertas] = useState(false);
    const lista = useMiLista();
    // Sugerencias mientras se escribe (con una pequeña espera para no pedir en cada tecla).
    useEffect(() => {
        const consultaParcial = texto.trim();
        if (consultaParcial.length < 2) { setSugerencias([]); return undefined; }
        const controlador = new AbortController();
        const temporizador = setTimeout(() => {
            pedirLista(vista === 'anime' ? 'anime' : 'buscar', new URLSearchParams({ consulta: consultaParcial }), controlador.signal)
                .then((datos) => setSugerencias(datos.resultados.slice(0, 6))).catch(() => setSugerencias([]));
        }, 300);
        return () => { clearTimeout(temporizador); controlador.abort(); };
    }, [texto, vista]);

    useEffect(() => {
        const alVolver = () => {
            const destino = rutaASeleccion(window.location.pathname);
            setSeleccion(destino);
            if (destino) return;
            const ruta = leerVistaPeliculas(window.location.search);
            if (ruta.activa) { setVista('populares'); setPagina(ruta.pagina); setFiltrosPeliculas(ruta.filtros); }
            else setVista((actual) => actual === 'populares' ? 'inicio' : actual);
        };
        window.addEventListener('popstate', alVolver);
        return () => window.removeEventListener('popstate', alVolver);
    }, []);

    useEffect(() => {
        const alDesplazar = () => setSolida(window.scrollY > 0);
        alDesplazar();
        window.addEventListener('scroll', alDesplazar, { passive: true });
        return () => window.removeEventListener('scroll', alDesplazar);
    }, []);

    useEffect(() => {
        const controlador = new AbortController();
        let vigente = true;
        if (vista === 'inicio' || vista === 'milista' || (['buscar', 'anime'].includes(vista) && !consulta)) {
            setEstado({});
            return () => { vigente = false; controlador.abort(); };
        }
        setEstado({ cargando: true });
        async function cargar() {
            try {
                const parametros = vista === 'populares' ? parametrosPeliculas(filtrosPeliculas, pagina) : new URLSearchParams();
                if (vista !== 'anime' && vista !== 'populares') parametros.set('pagina', String(pagina));
                if (['buscar', 'anime'].includes(vista)) parametros.set('consulta', consulta);
                const datos = await pedirLista(vista === 'populares' ? 'peliculas' : vista, parametros, controlador.signal);
                if (vigente) setEstado({ datos });
            } catch (error) {
                if (vigente) setEstado({ error: mensajeError(error, 'No se pudo cargar el catálogo.'), sinReintento: error.sinReintento === true });
            }
        }
        cargar();
        return () => { vigente = false; controlador.abort(); };
    }, [pagina, intento, vista, consulta, filtrosPeliculas]);

    // La búsqueda de personas no retrasa títulos ni comparte su paginación. Las sugerencias siguen pidiendo solo títulos.
    useEffect(() => {
        if (vista !== 'buscar' || !consulta) return undefined;
        const controlador = new AbortController();
        setPersonas({ cargando: true });
        pedirLista('buscar/personas', new URLSearchParams({ consulta, pagina: String(paginaPersonas) }), controlador.signal)
            .then((datos) => { if (!controlador.signal.aborted) setPersonas({ datos }); })
            .catch((error) => { if (!controlador.signal.aborted) setPersonas({ error: mensajeError(error, 'No se pudieron buscar personas. Vuelve a intentarlo.'), sinReintento: error.sinReintento }); });
        return () => controlador.abort();
    }, [vista, consulta, paginaPersonas, intentoPersonas]);

    const mostrandoPersonas = vista === 'buscar' && pestana === 'personas';
    const estadoVisible = mostrandoPersonas ? personas : estado;
    const datos = estadoVisible.datos;
    const ultimaPagina = datos ? Math.min(datos.total_paginas, 500) : 0;
    const resultados = (vista === 'milista' ? lista : datos?.resultados ?? []).filter((item) => mostrandoPersonas || tipo === 'todos' || item.tipo === tipo);
    const paginaVisible = mostrandoPersonas ? paginaPersonas : pagina;

    function irA(ruta) {
        if (window.location.pathname !== ruta) window.history.pushState({ interna: true }, '', ruta);
        setSeleccion(rutaASeleccion(ruta));
    }

    const [entradaBso, setEntradaBso] = useState({});   // obra (o título) con la que se abre la pestaña BSO desde una ficha
    function irABso(item) {
        window.history.pushState({}, '', '/');
        setSeleccion(null); setEntradaBso(item.catalogo !== 'anime' && /^\d+$/.test(String(item.id)) ? { obra: { tipo: item.tipo, id: item.id } } : { consulta: item.titulo }); setVista('bso');
        window.scrollTo({ top: 0 });
    }

    function cambiarVista(nuevaVista) {
        if (nuevaVista === 'populares') {
            irAPeliculas(filtrosPeliculas, 1);
        } else if (seleccion || leerVistaPeliculas(window.location.search).activa) {
            window.history.pushState({}, '', '/');
            setSeleccion(null);
        }
        setPagina(1);
        setTipo('todos');
        setSugerencias([]);
        if (nuevaVista === 'anime' || nuevaVista === 'inicio') { setConsulta(''); setTexto(''); }
        if (nuevaVista === 'bso') setEntradaBso({});
        setVista(nuevaVista);
        window.scrollTo({ top: 0 });
    }

    function irAPeliculas(filtros, nuevaPagina) {
        const parametros = parametrosPeliculas(filtros, nuevaPagina);
        parametros.set('vista', 'peliculas');
        const ruta = `/?${parametros}`;
        if (`${window.location.pathname}${window.location.search}` !== ruta) window.history.pushState({}, '', ruta);
        setSeleccion(null);
        setFiltrosPeliculas(filtros);
        setPagina(nuevaPagina);
    }

    function paginar(nuevaPagina) {
        if (mostrandoPersonas) setPaginaPersonas(nuevaPagina);
        else if (vista === 'populares') irAPeliculas(filtrosPeliculas, nuevaPagina);
        else setPagina(nuevaPagina);
    }

    function buscar(evento) {
        evento.preventDefault();
        const nuevaConsulta = texto.trim();
        if (!nuevaConsulta) return;
        if (seleccion || leerVistaPeliculas(window.location.search).activa) {
            window.history.pushState({}, '', '/');
            setSeleccion(null);
        }
        setPagina(1);
        setPaginaPersonas(1);
        setPestana('titulos');
        setTipo('todos');
        setConsulta(nuevaConsulta);
        setVista(vista === 'anime' ? 'anime' : 'buscar');
    }

    function abrir(item, verYa = false) {
        const tipoItem = item.tipo || 'pelicula';
        setVerInicial(verYa === true);
        setSugerencias([]);
        setAbiertas(false);
        irA(vista === 'anime' || item.catalogo === 'anime' ? `/anime/${tipoItem}/${encodeURIComponent(item.id)}` : `/${tipoItem}/${encodeURIComponent(item.id)}`);
    }

    function volver() {
        if (window.history.state?.interna) window.history.back(); else irA('/');
    }

    const titulo = vista === 'milista' ? 'Mi lista' : vista === 'anime' ? 'Anime' : vista === 'tendencias' ? 'Tendencias' : vista === 'buscar' ? `Resultados para «${consulta}»` : 'Películas populares';
    const estadoTexto = mostrandoPersonas
        ? (personas.cargando ? 'Buscando personas…' : datos ? (resultados.length ? `${resultados.length} resultados en esta página.` : 'No se encontraron personas con ese nombre.') : '')
        : vista === 'milista' ? (lista.length ? `${resultados.length} títulos en tu lista.` : 'Tu lista está vacía. Pulsa «+ Mi lista» en cualquier título para guardarlo aquí.') : estado.cargando ? 'Cargando catálogo…' : datos && !datos.resultados.length ? (vista === 'anime' ? 'No se encontró anime con ese nombre.' : vista === 'populares' ? 'No hay películas que coincidan. Prueba otros filtros.' : 'No hay películas ni series en esta página.') : datos && !resultados.length ? 'No hay resultados de este tipo en esta página.' : datos ? `${resultados.length} resultados en esta página.` : ['buscar', 'anime'].includes(vista) && !estado.error ? (vista === 'anime' ? 'Introduce un nombre para buscar anime.' : '') : '';
    return <div className="catalogo">
        <header className={`cabecera${solida ? ' cabecera-solida' : ''}`}>
            <a ref={marcaCabecera} className="marca" href="/" aria-label="TFlix, inicio" onClick={(evento) => { evento.preventDefault(); cambiarVista('inicio'); }}>TFLIX</a>
            <nav className="catalogo-controles" aria-label="Explorar catálogo">
                {vistas.map(([clave, nombre]) => <button key={clave} type="button" aria-pressed={vista === clave} onClick={() => cambiarVista(clave)}>{nombre}</button>)}
            </nav>
            <form className="catalogo-busqueda" onSubmit={(evento) => { setAbiertas(false); buscar(evento); }} role="search" onFocus={() => setAbiertas(true)} onBlur={(evento) => { if (!evento.currentTarget.contains(evento.relatedTarget)) setAbiertas(false); }} onKeyDown={(evento) => { if (evento.key === 'Escape') setAbiertas(false); }}>
                <label htmlFor="catalogo-consulta" className="solo-lectores">{vista === 'anime' ? 'Buscar anime por nombre' : 'Buscar películas, series y personas por nombre'}</label>
                <Icono nombre="buscar" className="busqueda-icono" />
                <input id="catalogo-consulta" type="search" placeholder={vista === 'anime' ? 'Buscar anime' : 'Títulos, personas…'} value={texto} onChange={(evento) => setTexto(evento.target.value)} required />
                <button type="submit">Buscar</button>
                {abiertas && sugerencias.length > 0 && <ul className="sugerencias" aria-label="Sugerencias">{sugerencias.map((sugerencia) => {
                    const miniatura = urlPoster(sugerencia.poster);
                    return <li key={`${sugerencia.tipo}-${sugerencia.id}`}><button type="button" onClick={() => { setTexto(''); abrir(sugerencia); }}>
                        {miniatura ? <img src={miniatura} alt="" /> : <span className="sugerencia-vacia" aria-hidden="true" />}
                        <span><strong>{sugerencia.titulo}</strong><small>{textoTipo(sugerencia, vista)}{sugerencia.fecha_estreno ? ` · ${sugerencia.fecha_estreno.slice(0, 4)}` : ''}</small></span>
                    </button></li>;
                })}</ul>}
            </form>
            <BotonNotificaciones />
            <BotonPerfil irAMiLista={() => cambiarVista('milista')} irAAjustes={() => cambiarVista('ajustes')} />
        </header>

        {seleccion?.perfil ? <Perfil id={seleccion.perfil} abrir={abrir} Tarjeta={Tarjeta} />
        : seleccion?.persona ? <Persona id={seleccion.persona} abrir={abrir} Tarjeta={Tarjeta} ir={{ volver }} />
        : seleccion ? <Detalle key={`${seleccion.catalogo}-${seleccion.tipo}-${seleccion.id}`} seleccion={seleccion} volver={volver} verInicial={verInicial} abrir={abrir} abrirBso={irABso} />
        : vista === 'inicio' ? <Inicio abrir={abrir} />
        : vista === 'social' ? <Social abrir={abrir} />
        : vista === 'bso' ? <Bso key={JSON.stringify(entradaBso)} consultaInicial={entradaBso.consulta ?? ''} obraInicial={entradaBso.obra ?? null} />
        : vista === 'ajustes' ? <Ajustes volver={() => cambiarVista('inicio')} /> : <div className="catalogo-vista">
            <div className="catalogo-vista-cabecera">
                <h2>{titulo}</h2>
                {vista === 'buscar' && <div className="catalogo-controles catalogo-tipos" role="group" aria-label="Tipo de resultados">
                    <button type="button" aria-pressed={!mostrandoPersonas} onClick={() => setPestana('titulos')}>Títulos</button>
                    <button type="button" aria-pressed={mostrandoPersonas} onClick={() => setPestana('personas')}>Personas</button>
                </div>}
                {!mostrandoPersonas && vista !== 'populares' && vista !== 'milista' && <label className="catalogo-filtro">Filtrar esta página por tipo
                    <select value={tipo} onChange={(evento) => setTipo(evento.target.value)}><option value="todos">Películas y series</option><option value="pelicula">Películas</option><option value="serie">Series</option></select>
                </label>}
            </div>
            {vista === 'populares' && <FiltrosPeliculas filtros={filtrosPeliculas} aplicar={(filtros) => irAPeliculas(filtros, 1)} />}
            <div role="status" aria-live="polite" className="catalogo-estado">{estadoTexto}</div>
            {estadoVisible.cargando && !mostrandoPersonas && <div className="catalogo-lista" aria-hidden="true">{Array.from({ length: 12 }, (_, i) => <div key={i} className="esqueleto tarjeta-esqueleto" />)}</div>}
            {estadoVisible.error && <div role="alert" className="catalogo-error"><p>{estadoVisible.error}</p>{!estadoVisible.sinReintento && <button type="button" onClick={() => mostrandoPersonas ? setIntentoPersonas(intentoPersonas + 1) : setIntento(intento + 1)}>Volver a intentar</button>}</div>}
            {resultados.length > 0 && (mostrandoPersonas
                ? <ul className="resultados-personas">{resultados.map((persona) => <li key={persona.id}><a href={`/persona/${persona.id}`} onClick={(evento) => {
                    if (evento.ctrlKey || evento.metaKey || evento.shiftKey || evento.altKey) return;
                    evento.preventDefault(); irA(`/persona/${persona.id}`);
                }}><FotoPersona persona={persona} /><strong>{persona.nombre}</strong>{persona.oficio && <small>{persona.oficio}</small>}</a></li>)}</ul>
                : <ul className="catalogo-lista">{resultados.map((item) => <li key={`${item.tipo}-${item.id}`}><Tarjeta item={item} vista={vista} abrir={abrir} /></li>)}</ul>)}
            {datos && ultimaPagina > 1 && <nav className="catalogo-paginacion" aria-label="Paginación del catálogo">
                <button type="button" disabled={paginaVisible <= 1} onClick={() => paginar(paginaVisible - 1)}>Anterior</button>
                <span>Página {paginaVisible} de {ultimaPagina}</span>
                <button type="button" disabled={paginaVisible >= ultimaPagina} onClick={() => paginar(paginaVisible + 1)}>Siguiente</button>
            </nav>}
        </div>}
        {bienvenida && !seleccion && <Bienvenida cerrar={(recordar) => {
            if (recordar) guardarBienvenida(almacen);
            setBienvenida(false);
            requestAnimationFrame(() => marcaCabecera.current?.focus());
        }} />}
    </div>;
}

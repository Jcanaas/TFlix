import React, { useEffect, useRef, useState } from 'react';
import { Icono } from './iconos.jsx';
import { useCuenta } from './comunidad.jsx';
import { asistenteActivado } from './almacen.js';

// Asistente flotante de TFlix: un botón fijo en toda la app (solo con sesión iniciada) que responde con NVIDIA NIM
// a través del servidor. Vive montado en la raíz de la app, así que no se reinicia al cambiar de página.
const almacen = (() => { try { return window.localStorage; } catch { return { getItem: () => null, setItem: () => {} }; } })();
const SUGERENCIAS = ['¿Qué me recomiendas de ciencia ficción?', '¿Qué estrena esta semana?', '¿Qué hacen mis amigos?'];

// Acciones que el asistente puede proponer: [[ficha:pelicula:ID|Título]] o [[ir:peliculas]]. Cualquier otra cosa se muestra como texto.
const ACCION = /\[\[(?:ficha:(pelicula|serie):(\d{1,12})\|([^\]\n]{1,80})|ir:(peliculas|inicio))\]\]/g;
function partirRespuesta(texto) {
    const partes = [];
    let ultimo = 0;
    for (const m of texto.matchAll(ACCION)) {
        if (m.index > ultimo) partes.push(texto.slice(ultimo, m.index));
        partes.push(m[4] ? { tipo: 'ir', destino: m[4] } : { tipo: 'ficha', medio: m[1], id: m[2], titulo: m[3].trim() });
        ultimo = m.index + m[0].length;
    }
    if (ultimo < texto.length) partes.push(texto.slice(ultimo));
    return partes;
}

// Navega dentro de la app sin recargar: la raíz de catálogo escucha popstate.
function irA(ruta) {
    window.history.pushState({ interna: true }, '', ruta);
    window.dispatchEvent(new PopStateEvent('popstate'));
    window.scrollTo({ top: 0 });
}
const RUTA_IR = { peliculas: '/?vista=peliculas', inicio: '/' };

// Robot sonriente del botón: ojos neutros que siguen al ratón y «^ ^» al pasar por encima (decorativo).
function CaraRobot() {
    return <svg className="asistente-cara" viewBox="0 0 44 44" aria-hidden="true" focusable="false">
        <g className="asistente-cara-normal"><rect className="asistente-ojo" x="13.4" y="16.1" width="5.2" height="11.8" rx="2.6" /><rect className="asistente-ojo" x="25.4" y="16.1" width="5.2" height="11.8" rx="2.6" /></g>
        <g className="asistente-cara-feliz"><path d="M12.5 24 Q16.3 16 20.1 24" /><path d="M25.2 24 Q29 16 32.8 24" /></g>
    </svg>;
}

export default function Asistente() {
    const { usuario, solicitar } = useCuenta();
    const [activo, setActivo] = useState(() => asistenteActivado(almacen));
    const [abierto, setAbierto] = useState(false);
    const [mensajes, setMensajes] = useState([]);   // { rol: 'user' | 'assistant', texto }
    const [texto, setTexto] = useState('');
    const [pensando, setPensando] = useState(false);
    const [error, setError] = useState('');
    const registro = useRef(null);
    const campo = useRef(null);
    const lanzador = useRef(null);
    const raiz = useRef(null);
    const [sobreBoton, setSobreBoton] = useState(false);

    useEffect(() => {
        const alCambiar = () => setActivo(asistenteActivado(almacen));
        window.addEventListener('tflix-asistente', alCambiar);
        return () => window.removeEventListener('tflix-asistente', alCambiar);
    }, []);
    useEffect(() => { if (abierto) campo.current?.focus(); }, [abierto]);
    // Los ojos siguen al ratón (solo con puntero fino y sin «reducir movimiento»).
    useEffect(() => {
        if (!window.matchMedia('(hover: hover) and (pointer: fine) and (prefers-reduced-motion: no-preference)').matches) return undefined;
        let marco = 0;
        const mover = (evento) => {
            if (marco) return;
            marco = requestAnimationFrame(() => {
                marco = 0;
                const caja = lanzador.current?.getBoundingClientRect();
                if (!caja) return;
                const dx = evento.clientX - (caja.left + caja.width / 2), dy = evento.clientY - (caja.top + caja.height / 2);
                const distancia = Math.hypot(dx, dy) || 1;
                const k = (Math.min(distancia / 160, 1) * 3) / distancia;
                raiz.current?.style.setProperty('--ojo-x', `${(dx * k).toFixed(2)}px`);
                raiz.current?.style.setProperty('--ojo-y', `${(dy * k).toFixed(2)}px`);
            });
        };
        window.addEventListener('pointermove', mover, { passive: true });
        return () => { window.removeEventListener('pointermove', mover); cancelAnimationFrame(marco); };
    }, []);
    useEffect(() => { if (registro.current) registro.current.scrollTop = registro.current.scrollHeight; }, [mensajes, pensando]);
    useEffect(() => {
        if (!abierto) return undefined;
        const alPulsar = (evento) => { if (evento.key === 'Escape') setAbierto(false); };
        window.addEventListener('keydown', alPulsar);
        return () => window.removeEventListener('keydown', alPulsar);
    }, [abierto]);

    if (!usuario || !activo) return null;

    async function enviar(evento, pregunta = texto) {
        evento?.preventDefault();
        const limpia = pregunta.trim();
        if (!limpia || pensando) return;
        const historial = [...mensajes, { rol: 'user', texto: limpia }].slice(-12);
        setMensajes(historial); setTexto(''); setError(''); setPensando(true);
        try {
            const datos = await solicitar('/asistente', 'POST', { mensajes: historial });
            setMensajes([...historial, { rol: 'assistant', texto: datos.respuesta }]);
        } catch (fallo) {
            setError(fallo.message || 'El asistente no responde ahora mismo.');
        } finally { setPensando(false); }
    }

    return <div ref={raiz} className="asistente-raiz">
        <button ref={lanzador} type="button" className="asistente-boton" aria-expanded={abierto} aria-controls="asistente-panel" onClick={() => setAbierto(!abierto)} aria-label={abierto ? 'Cerrar el asistente' : 'Abrir el asistente'}
            onPointerEnter={(evento) => setSobreBoton(evento.pointerType === 'mouse')} onPointerLeave={() => setSobreBoton(false)} data-sobre={sobreBoton}>
            <span className="asistente-orbe"><CaraRobot /></span>
        </button>
        {abierto && <section id="asistente-panel" className="asistente-panel" role="dialog" aria-label="Asistente de TFlix">
            <header className="asistente-cabecera">
                <strong>Asistente de TFlix</strong>
                <button type="button" className="asistente-cerrar" aria-label="Cerrar el asistente" onClick={() => setAbierto(false)}><Icono nombre="cerrar" /></button>
            </header>
            <div ref={registro} className="asistente-registro" role="log" aria-live="polite">
                {mensajes.length === 0 && <div className="asistente-bienvenida">
                    <p>Pregúntame por películas, series o lo que estrenan esta semana.</p>
                    <div className="asistente-sugerencias">{SUGERENCIAS.map((idea) => <button key={idea} type="button" onClick={() => enviar(null, idea)}>{idea}</button>)}</div>
                </div>}
                {mensajes.map((mensaje, indice) => <p key={indice} className={`asistente-msg asistente-msg-${mensaje.rol === 'user' ? 'usuario' : 'ia'}`}>
                    {mensaje.rol === 'user' ? mensaje.texto : partirRespuesta(mensaje.texto).map((parte, i) => typeof parte === 'string' ? <React.Fragment key={i}>{parte.split(/(\s+)/).map((palabra, k) => /^\s*$/.test(palabra) ? palabra : <span key={k} className="asistente-palabra" style={{ '--pausa': Math.min(k, 40) * 0.03 + 's' }}>{palabra}</span>)}</React.Fragment>
                        : parte.tipo === 'ficha'
                            ? <button key={i} type="button" className="asistente-accion" onClick={() => { setAbierto(false); irA(`/${parte.medio}/${parte.id}`); }}><Icono nombre="reproducir" /> {parte.titulo}</button>
                            : <button key={i} type="button" className="asistente-accion" onClick={() => { setAbierto(false); irA(RUTA_IR[parte.destino]); }}>Ir a {parte.destino === 'peliculas' ? 'Películas' : 'Inicio'}</button>)}
                </p>)}
                {pensando && <p className="asistente-pensando" role="status"><span className="asistente-brillo">Pensando…</span></p>}
                {error && <div className="asistente-aviso" role="alert"><Icono nombre="info" /><span>{error}</span></div>}
            </div>
            <form className="asistente-formulario" onSubmit={enviar}>
                <label htmlFor="asistente-pregunta" className="solo-lectores">Escribe tu pregunta</label>
                <input id="asistente-pregunta" ref={campo} type="text" maxLength={1000} value={texto} placeholder="Escribe tu pregunta…" onChange={(evento) => setTexto(evento.target.value)} />
                <button type="submit" className="boton boton-principal" disabled={pensando || !texto.trim()}>Enviar</button>
            </form>
        </section>}
    </div>;
}

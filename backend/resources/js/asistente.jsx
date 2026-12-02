import React, { useEffect, useRef, useState } from 'react';
import { Icono } from './iconos.jsx';
import { useCuenta } from './comunidad.jsx';
import { asistenteActivado } from './almacen.js';

// Asistente flotante de TFlix: un botón fijo en toda la app (solo con sesión iniciada) que responde con NVIDIA NIM
// a través del servidor. Vive montado en la raíz de la app, así que no se reinicia al cambiar de página.
const almacen = (() => { try { return window.localStorage; } catch { return { getItem: () => null, setItem: () => {} }; } })();
const SUGERENCIAS = ['¿Qué me recomiendas de ciencia ficción?', '¿Qué estrena esta semana?', '¿Qué hacen mis amigos?'];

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

    useEffect(() => {
        const alCambiar = () => setActivo(asistenteActivado(almacen));
        window.addEventListener('tflix-asistente', alCambiar);
        return () => window.removeEventListener('tflix-asistente', alCambiar);
    }, []);
    useEffect(() => { if (abierto) campo.current?.focus(); }, [abierto]);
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

    return <>
        <button type="button" className="asistente-boton" aria-expanded={abierto} aria-controls="asistente-panel" onClick={() => setAbierto(!abierto)} aria-label={abierto ? 'Cerrar el asistente' : 'Abrir el asistente'}>
            <Icono nombre="chat" />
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
                {mensajes.map((mensaje, indice) => <p key={indice} className={`asistente-msg asistente-msg-${mensaje.rol === 'user' ? 'usuario' : 'ia'}`}>{mensaje.texto}</p>)}
                {pensando && <p className="asistente-pensando" role="status">Pensando…</p>}
                {error && <p className="asistente-error" role="alert">{error}</p>}
            </div>
            <form className="asistente-formulario" onSubmit={enviar}>
                <label htmlFor="asistente-pregunta" className="solo-lectores">Escribe tu pregunta</label>
                <input id="asistente-pregunta" ref={campo} type="text" maxLength={1000} value={texto} placeholder="Escribe tu pregunta…" onChange={(evento) => setTexto(evento.target.value)} />
                <button type="submit" className="boton boton-principal" disabled={pensando || !texto.trim()}>Enviar</button>
            </form>
        </section>}
    </>;
}

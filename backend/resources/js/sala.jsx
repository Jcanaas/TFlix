import React, { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Icono } from './iconos.jsx';
import { Avatar, useCuenta } from './comunidad.jsx';
import { ajusteSala, claveItem, colorNombre, posicionEsperada } from './almacen.js';

// «Ver con amigos»: una sala por título. El botón vive entre las acciones de la ficha; la sala (chat, miembros e invitaciones) se pinta como
// una columna a la derecha del vídeo, como en Twitch (se lleva al hueco «destino» de la ficha con un portal). El anfitrión marca dónde va su vídeo y los demás se ajustan si se separan más de 1,5 s;
// cada persona reproduce su propia fuente. Se consulta cada 2 s (ponytail: WebSockets si hiciera falta tiempo real).
const CADA_MS = 2000;
const video = () => document.querySelector('.reproductor video');
const codigoDeLaUrl = () => new URLSearchParams(window.location.search).get('sala');

export default function VerConAmigos({ item, destino, alCambiar }) {
    const { usuario, cargando, solicitar, abrirAcceso } = useCuenta();
    const [codigo, setCodigo] = useState(codigoDeLaUrl);
    const [sala, setSala] = useState(null);
    const [error, setError] = useState('');
    const [amigos, setAmigos] = useState([]);
    const [invitados, setInvitados] = useState([]);
    const [texto, setTexto] = useState('');
    const [busqueda, setBusqueda] = useState('');
    const chatRef = useRef(null);
    const [enlaceManual, setEnlaceManual] = useState('');
    const [enlaceCopiado, setEnlaceCopiado] = useState(false);
    const campoEnlace = useRef(null);
    const ultimo = useRef(0);
    const salaRef = useRef(null);
    salaRef.current = sala;

    const cerrada = (mensaje) => { setSala(null); setCodigo(null); setError(mensaje); setEnlaceManual(''); setEnlaceCopiado(false); window.history.replaceState(window.history.state, '', window.location.pathname); };

    // Entrar (o volver a entrar) cuando hay código en la dirección.
    useEffect(() => {
        if (!codigo || !usuario) return;
        if (!/^[a-z0-9]{8}$/.test(codigo)) { cerrada('El enlace de la sala no es válido. Pide un enlace nuevo al anfitrión.'); return; }
        solicitar(`/salas/${codigo}/unirse`, 'POST').then((vista) => {
            if (vista.clave !== claveItem(item)) { setError('Esta sala es de otro título.'); setCodigo(null); return; }
            ultimo.current = 0;
            setSala({ ...vista, mensajes: vista.mensajes });
            ultimo.current = vista.mensajes.at(-1)?.id ?? 0;
        }).catch((fallo) => cerrada(fallo.message));
    }, [codigo, usuario?.id]);

    // Consulta periódica: estado, miembros y mensajes nuevos; si no soy el anfitrión, me ajusto a su posición.
    useEffect(() => {
        if (!sala) return undefined;
        const reloj = setInterval(async () => {
            try {
                const vista = await solicitar(`/salas/${sala.codigo}?desde=${ultimo.current}`);
                if (vista.mensajes.length) ultimo.current = vista.mensajes.at(-1).id;
                setSala((actual) => (actual ? { ...actual, ...vista, mensajes: [...actual.mensajes, ...vista.mensajes].slice(-100) } : actual));
                const v = video();
                if (!vista.soy_anfitrion && v && v.dataset.tiempo !== undefined) {
                    const ajuste = ajusteSala({ esperada: posicionEsperada(vista.estado), actual: Number(v.dataset.tiempo), pausadoSala: vista.estado.pausado, pausadoLocal: v.paused });
                    if (ajuste.saltarA !== null) window.dispatchEvent(new CustomEvent('tflix:saltar', { detail: ajuste.saltarA }));
                    if (ajuste.accion) Promise.resolve(ajuste.accion === 'pausar' ? v.pause() : v.play()).catch(() => {});
                }
            } catch (fallo) { cerrada('La sala se ha cerrado.'); }
        }, CADA_MS);
        return () => clearInterval(reloj);
    }, [sala?.codigo]);

    // El anfitrión publica su posición y su pausa: al reproducir, pausar o saltar, y cada 2 s mientras tanto.
    useEffect(() => {
        if (!sala?.soy_anfitrion) return undefined;
        const publicar = () => {
            const v = video();
            if (!v || v.dataset.tiempo === undefined) return;
            solicitar(`/salas/${sala.codigo}/estado`, 'PUT', { tiempo: Number(v.dataset.tiempo), pausado: v.paused }).catch(() => {});
        };
        const eventos = ['play', 'pause', 'seeked'];
        eventos.forEach((nombre) => document.addEventListener(nombre, publicar, true));   // los eventos del vídeo no burbujean: se escuchan en captura
        const reloj = setInterval(publicar, CADA_MS);
        return () => { eventos.forEach((nombre) => document.removeEventListener(nombre, publicar, true)); clearInterval(reloj); };
    }, [sala?.codigo, sala?.soy_anfitrion]);

    async function crear() {
        if (cargando) return;   // aún se está comprobando la sesión
        if (!usuario) { abrirAcceso('inicio'); return; }
        setError('');
        try {
            const vista = await solicitar('/salas', 'POST', { clave: claveItem(item), titulo: item.titulo });
            window.history.replaceState(window.history.state, '', `${window.location.pathname}?sala=${vista.codigo}`);
            ultimo.current = 0;
            setCodigo(vista.codigo);
            setSala(vista);
        } catch (fallo) { setError(fallo.message); }
    }
    async function invitar(amigo) {
        try { await solicitar(`/salas/${sala.codigo}/invitar`, 'POST', { amigo_id: amigo.id }); setInvitados((actuales) => [...actuales, amigo.id]); setBusqueda(''); } catch (fallo) { setError(fallo.message); }
    }
    async function enviar(evento) {
        evento.preventDefault();
        const mensaje = texto.trim();
        if (!mensaje) return;
        setTexto('');
        try { await solicitar(`/salas/${sala.codigo}/mensajes`, 'POST', { texto: mensaje }); } catch (fallo) { setError(fallo.message); }
    }
    async function salir() {
        const codigoSala = sala.codigo;
        cerrada('');
        await solicitar(`/salas/${codigoSala}/miembros/yo`, 'DELETE').catch(() => {});
    }
    // Copiar el enlace. Sin portapapeles (p. ej. la app abierta por http en la red local) se enseña el enlace, ya seleccionado, para copiarlo a mano.
    async function copiar() {
        const enlace = `${window.location.origin}${window.location.pathname}?sala=${sala.codigo}`;
        try {
            await navigator.clipboard.writeText(enlace);
            setEnlaceManual(''); setEnlaceCopiado(true); setTimeout(() => setEnlaceCopiado(false), 2000);
        } catch { setEnlaceManual(enlace); }
    }
    useEffect(() => { if (enlaceManual) { campoEnlace.current?.focus(); campoEnlace.current?.select(); } }, [enlaceManual]);
    useEffect(() => { if (sala?.soy_anfitrion) solicitar('/amigos').then((d) => setAmigos(d.amigos)).catch(() => {}); }, [sala?.codigo, sala?.soy_anfitrion]);
    useEffect(() => { alCambiar?.(!!sala); }, [!!sala]);
    useEffect(() => { const chat = chatRef.current; if (chat) chat.scrollTop = chat.scrollHeight; }, [sala?.mensajes.length]);   // el chat va siempre al último mensaje

    if (!sala) return <>
        <button type="button" className="boton boton-secundario" onClick={crear}><Icono nombre="personas" /> Ver con amigos</button>
        {error && <p role="alert" className="catalogo-error sala-error">{error}</p>}
    </>;

    const anfitrion = sala.miembros.find((m) => m.id === sala.anfitrion);
    const dentro = new Set(sala.miembros.map((m) => m.id));
    const consulta = busqueda.trim().toLowerCase();
    const candidatos = amigos.filter((a) => !dentro.has(a.id) && (!consulta || a.name.toLowerCase().includes(consulta))).slice(0, 6);
    const panel = <section className="sala" aria-label="Sala para ver con amigos">
        <header className="sala-cabecera">
            <h2>Sala <small>· {sala.miembros.length} {sala.miembros.length === 1 ? 'persona' : 'personas'}</small></h2>
            <div className="sala-herramientas">
                <button type="button" onClick={salir} aria-label="Salir de la sala" title="Salir de la sala"><Icono nombre="salir" /></button>
            </div>
        </header>
        <p className="sala-estado" role="status">{sala.soy_anfitrion ? 'Eres el anfitrión: todos siguen tu vídeo.' : `Sigues el vídeo de ${anfitrion?.name ?? 'quien creó la sala'}.`}{enlaceCopiado && ' Enlace copiado.'}</p>
        <ul className="sala-miembros" aria-label="Personas en la sala">{sala.miembros.map((m) => <li key={m.id} title={m.id === sala.anfitrion ? `${m.name} · anfitrión` : m.name}>
            <Avatar usuario={m} /><span>{m.name}</span>{m.id === sala.anfitrion && <small>anfitrión</small>}
        </li>)}</ul>
        {sala.soy_anfitrion && <div className="sala-invitar">
            <button type="button" className="sala-copiar" onClick={copiar}><Icono nombre="check" /> {enlaceCopiado ? 'Enlace copiado' : 'Copiar enlace'}</button>
            {enlaceManual && <input ref={campoEnlace} className="sala-enlace" readOnly aria-label="Enlace de la sala" value={enlaceManual} onFocus={(evento) => evento.target.select()} />}
            <label className="catalogo-busqueda"><Icono nombre="buscar" className="busqueda-icono" /><span className="solo-lectores">Buscar un amigo para invitarle</span>
                <input type="search" placeholder="Invitar a un amigo…" value={busqueda} onChange={(evento) => setBusqueda(evento.target.value)} autoComplete="off" />
            </label>
            {(consulta || candidatos.length > 0) && <ul className="sala-candidatos" aria-label="Amigos que se pueden invitar">
                {candidatos.map((a) => <li key={a.id}>
                    <Avatar usuario={a} /><span>{a.name}</span>
                    <button type="button" disabled={invitados.includes(a.id)} onClick={() => invitar(a)} aria-label={invitados.includes(a.id) ? `${a.name} ya está avisado` : `Invitar a ${a.name}`}>{invitados.includes(a.id) ? 'Avisado' : 'Invitar'}</button>
                </li>)}
                {candidatos.length === 0 && <li className="sala-sin-resultados">{amigos.length === 0 ? 'Aún no tienes amigos con quienes compartir sala.' : 'Ningún amigo coincide (o ya están en la sala).'}</li>}
            </ul>}
        </div>}
        {error && <p role="alert" className="catalogo-error">{error}</p>}
        <div className="sala-chat" role="log" aria-label="Chat de la sala" aria-live="polite" ref={chatRef}>
            {sala.mensajes.length === 0 && <p className="sala-chat-vacio">Aún no hay mensajes. Rompe el hielo.</p>}
            {sala.mensajes.map((m) => <p key={m.id}><strong className={`sala-nombre-${colorNombre(m.usuario_id)}`}>{m.nombre}</strong> {m.texto}</p>)}
        </div>
        <form className="sala-formulario" onSubmit={enviar}>
            <label className="solo-lectores" htmlFor="sala-mensaje">Mensaje para la sala</label>
            <input id="sala-mensaje" value={texto} onChange={(evento) => setTexto(evento.target.value)} maxLength="300" placeholder="Escribe un mensaje" autoComplete="off" />
            <button type="submit" disabled={!texto.trim()} aria-label="Enviar mensaje"><Icono nombre="enviar" /></button>
        </form>
    </section>;
    return destino?.current ? createPortal(panel, destino.current) : panel;
}

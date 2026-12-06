import React, { createContext, useContext, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Icono } from './iconos.jsx';
import { alternarVistoLocal, elementoLista, esVistoEn, obtenerLista, obtenerVistos, vaciarLista, vaciarVistos, claveItem, rutaDeClave, textoTamano, textoAviso, rutaAviso, textoContador, textoComentarios, textoMeGusta, esAdminRol, INTERVALO_AVISOS_MS, DURACION_TOAST_MS, maxIdAviso, avisosNuevos, agregarToasts, etiquetaAccionAviso } from './almacen.js';

// Cuenta y reseñas de la comunidad. La sesión se comparte por contexto: el perfil de la cabecera, la ventana de acceso y las reseñas
// del detalle usan el mismo usuario, sin formularios sueltos por la página.
const Cuenta = createContext(null);
export const useCuenta = () => useContext(Cuenta);

const rutaPelicula = (id) => encodeURIComponent(String(id).trim());

// Navega dentro de la app (perfiles, títulos) sin recargar: el catálogo escucha «popstate».
export function navegar(ruta) {
    if (!ruta) return;
    window.history.pushState({ interna: true }, '', ruta);
    window.dispatchEvent(new PopStateEvent('popstate', { state: { interna: true } }));
    window.scrollTo({ top: 0 });
}
export const irATitulo = (clave) => navegar(rutaDeClave(clave));

const navegador = (() => { try { return window.localStorage; } catch { return { getItem: () => null, setItem: () => {} }; } })();

export const iniciales = (nombre) => String(nombre || '?').trim().split(/\s+/).slice(0, 2).map((parte) => parte[0]?.toUpperCase() ?? '').join('') || '?';

export function CuentaProvider({ children }) {
    const token = useRef('');
    const [usuario, setUsuario] = useState(null);
    const [cargando, setCargando] = useState(true);
    const [acceso, setAcceso] = useState(null);   // null | 'inicio' | 'registro'
    const [listas, setListas] = useState([]);
    const [vistosCuenta, setVistosCuenta] = useState([]);
    const [vistosLocales, setVistosLocales] = useState(() => obtenerVistos(navegador));

    async function solicitar(ruta, metodo = 'GET', datos) {
        let respuesta;
        const formulario = datos instanceof FormData;
        try {
            respuesta = await fetch(`/comunidad${ruta}`, {
                method: metodo,
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token.current, ...(datos && !formulario ? { 'Content-Type': 'application/json' } : {}) },
                ...(datos ? { body: formulario ? datos : JSON.stringify(datos) } : {}),
            });
        } catch {
            throw new Error('No se pudo conectar. Comprueba tu conexión e inténtalo de nuevo.');
        }
        const contenido = await respuesta.json().catch(() => ({}));
        if (!respuesta.ok) {
            if (respuesta.status === 401) throw new Error('Inicia sesión para realizar esta acción.');
            if (respuesta.status === 419) throw new Error('La sesión ha caducado. Recarga la página e inténtalo de nuevo.');
            if (respuesta.status === 413) throw new Error('La imagen pesa demasiado: la foto admite hasta 5 MB y el banner hasta 10 MB.');
            if (ruta.startsWith('/salas/') && respuesta.status === 403 && contenido.message) throw new Error(contenido.message);
            if (ruta.startsWith('/salas/') && respuesta.status === 404) throw new Error('La sala ya no existe o el enlace no es válido. Pide un enlace nuevo al anfitrión.');
            if ((respuesta.status === 502 || respuesta.status === 503) && contenido.message) throw new Error(contenido.message);
            if (respuesta.status === 404) throw new Error('No se encontró lo que buscas.');
            if (respuesta.status === 429) throw new Error('Demasiados intentos. Espera un momento y vuelve a intentarlo.');
            if (respuesta.status === 422 && contenido.errors) {
                const campos = contenido.errors;
                if (campos.email) throw new Error('Comprueba el correo electrónico; puede que ya esté registrado.');
                if (campos.avatar) throw new Error('La foto debe ser una imagen JPEG, PNG, WebP o GIF de hasta 5 MB.');
                if (campos.banner) throw new Error('El banner debe ser una imagen JPEG, PNG, WebP o GIF de hasta 10 MB.');
                if (campos.estado) throw new Error('El estado admite como mucho 140 caracteres.');
                if (campos.nombre) throw new Error('El nombre de la lista es obligatorio (máximo 80 caracteres).');
                if (campos.password) throw new Error('Comprueba la contraseña: debe tener al menos 8 caracteres y coincidir con la confirmación.');
                throw new Error('Revisa los campos indicados e inténtalo de nuevo.');
            }
            if (respuesta.status === 422 && contenido.message && contenido.message !== 'Credenciales incorrectas.' && !contenido.errors) throw new Error(contenido.message);
            throw new Error(respuesta.status === 422 && contenido.message === 'Credenciales incorrectas.' ? 'El correo o la contraseña no son correctos.' : 'No se pudo completar la acción. Inténtalo de nuevo.');
        }
        return contenido;
    }

    const renovarToken = async () => { token.current = (await solicitar('/csrf')).csrf_token; };

    useEffect(() => {
        (async () => {
            try {
                await renovarToken();
                setUsuario((await solicitar('/usuario')).usuario);
            } catch {
                setUsuario(null);
            } finally {
                setCargando(false);
            }
        })();
    }, []);

    // Con sesión, las listas viven en la cuenta. Lo que hubiera en «Mi lista» del navegador se copia la primera vez y se vacía.
    useEffect(() => {
        if (!usuario) { setListas([]); return; }
        (async () => {
            try {
                const local = obtenerLista(navegador);
                const respuesta = local.length
                    ? await solicitar('/listas/principal/importar', 'POST', { elementos: local.slice(0, 200).map(elementoLista) })
                    : await solicitar('/listas');
                if (local.length) vaciarLista(navegador);
                setListas(respuesta.listas);
            } catch {
                setListas([]);
            }
        })();
    }, [usuario?.id]);

    // Lo marcado como visto en el navegador se copia a la cuenta al iniciar sesión.
    useEffect(() => {
        if (!usuario) { setVistosCuenta([]); return; }
        (async () => {
            try {
                const local = obtenerVistos(navegador);
                const respuesta = local.length ? await solicitar('/vistos/importar', 'POST', { vistos: local }) : await solicitar('/vistos');
                if (local.length) { vaciarVistos(navegador); setVistosLocales([]); }
                setVistosCuenta(respuesta.vistos);
            } catch {
                setVistosCuenta([]);
            }
        })();
    }, [usuario?.id]);

    const vistos = usuario ? vistosCuenta : vistosLocales;
    const reemplazarLista = (lista) => setListas((actuales) => actuales.map((actual) => (actual.id === lista.id ? lista : actual)));
    const principal = listas.find((lista) => lista.principal) ?? null;

    const valor = {
        usuario, cargando, solicitar, listas, principal, vistos,
        esVisto: (clave, marca = '') => esVistoEn(vistos, clave, marca),
        async alternarVisto(clave, marca = '', deseado = !esVistoEn(vistos, clave, marca)) {
            if (!usuario) { setVistosLocales(alternarVistoLocal(navegador, clave, marca, deseado)); return; }
            await solicitar(`/vistos/${encodeURIComponent(clave)}`, deseado ? 'PUT' : 'DELETE', { marca });
            setVistosCuenta((actuales) => deseado
                ? (esVistoEn(actuales, clave, marca) ? actuales : [{ clave, marca }, ...actuales])
                : actuales.filter((v) => !(v.clave === clave && v.marca === marca)));
        },
        enLista: (item, lista = principal) => !!lista?.elementos.some((elemento) => elemento.clave === claveItem(item)),
        async alternarEnLista(lista, item) {
            const clave = claveItem(item);
            const dentro = lista.elementos.some((elemento) => elemento.clave === clave);
            const respuesta = dentro
                ? await solicitar(`/listas/${lista.id}/elementos/${encodeURIComponent(clave)}`, 'DELETE')
                : await solicitar(`/listas/${lista.id}/elementos`, 'PUT', elementoLista(item));
            reemplazarLista(respuesta.lista);
        },
        async recargarListas() { setListas((await solicitar('/listas')).listas); },
        async invitarAColaborar(lista, usuarioId) {
            await solicitar(`/listas/${lista.id}/colaboradores`, 'POST', { usuario_id: usuarioId });
            setListas((await solicitar('/listas')).listas);
        },
        // Quien creó la lista retira a una persona (o cancela su invitación); cada persona puede salir de la suya.
        async quitarColaborador(lista, usuarioId) {
            await solicitar(`/listas/${lista.id}/colaboradores/${usuarioId}`, 'DELETE');
            setListas((await solicitar('/listas')).listas);
        },
        async crearLista(nombre, descripcion = '') {
            const { lista } = await solicitar('/listas', 'POST', { nombre, descripcion: descripcion || null });
            setListas((actuales) => [...actuales, lista]);
            return lista;
        },
        async renombrarLista(lista, nombre, descripcion = '') {
            reemplazarLista((await solicitar(`/listas/${lista.id}`, 'PATCH', { nombre, descripcion: descripcion || null })).lista);
        },
        async borrarLista(lista) {
            await solicitar(`/listas/${lista.id}`, 'DELETE');
            setListas((actuales) => actuales.filter((actual) => actual.id !== lista.id));
        },
        async actualizarPerfil(formulario) {
            setUsuario((await solicitar('/perfil', 'POST', formulario)).usuario);
        },
        abrirAcceso: (modo = 'inicio') => setAcceso(modo),
        async entrar(datos, modo) {
            const respuesta = await solicitar(modo === 'registro' ? '/registro' : '/inicio', 'POST', datos);
            await renovarToken();   // la sesión se regenera al entrar: el token anterior ya no vale
            setUsuario(respuesta.usuario);
            setAcceso(null);
        },
        async salir() {
            await solicitar('/cierre', 'POST');
            setUsuario(null);
            await renovarToken();
        },
    };

    return <Cuenta.Provider value={valor}>
        {children}
        {acceso && <VentanaAcceso modo={acceso} cambiarModo={setAcceso} cerrar={() => setAcceso(null)} />}
    </Cuenta.Provider>;
}

function VentanaAcceso({ modo, cambiarModo, cerrar }) {
    const { entrar } = useCuenta();
    const [error, setError] = useState('');
    const [ocupado, setOcupado] = useState(false);
    const primero = useRef(null);

    useEffect(() => {
        primero.current?.focus();
        const alTeclear = (evento) => { if (evento.key === 'Escape') cerrar(); };
        document.addEventListener('keydown', alTeclear);
        return () => document.removeEventListener('keydown', alTeclear);
    }, [modo]);

    async function enviar(evento) {
        evento.preventDefault();
        setError('');
        setOcupado(true);
        try {
            await entrar(Object.fromEntries(new FormData(evento.currentTarget)), modo);
        } catch (fallo) {
            setError(fallo.message);
        } finally {
            setOcupado(false);
        }
    }

    const registro = modo === 'registro';
    return <div className="ventana-fondo" onMouseDown={(evento) => { if (evento.target === evento.currentTarget) cerrar(); }}>
        <section className="ventana-acceso" role="dialog" aria-modal="true" aria-labelledby="titulo-acceso">
            <button type="button" className="ventana-cerrar" onClick={cerrar} aria-label="Cerrar"><Icono nombre="cerrar" /></button>
            <p className="marca">TFLIX</p>
            <h2 id="titulo-acceso">{registro ? 'Crea tu cuenta' : 'Inicia sesión'}</h2>
            <p className="acceso-texto">{registro ? 'Guarda tus reseñas y llévalas contigo.' : 'Para escribir reseñas y ver las tuyas.'}</p>
            <form onSubmit={enviar} className="acceso-formulario">
                {registro && <label>Nombre<input ref={primero} name="name" autoComplete="name" maxLength="255" required /></label>}
                <label>Correo electrónico<input ref={registro ? undefined : primero} name="email" type="email" autoComplete="email" maxLength="255" required /></label>
                <label>Contraseña<input name="password" type="password" autoComplete={registro ? 'new-password' : 'current-password'} minLength={registro ? 8 : undefined} required /></label>
                {registro && <label>Repite la contraseña<input name="password_confirmation" type="password" autoComplete="new-password" minLength="8" required /></label>}
                {error && <p role="alert" className="catalogo-error">{error}</p>}
                <button className="boton boton-principal" disabled={ocupado}>{ocupado ? 'Un momento…' : registro ? 'Crear cuenta' : 'Entrar'}</button>
            </form>
            <p className="acceso-cambio">{registro ? '¿Ya tienes cuenta?' : '¿Primera vez en TFlix?'} <button type="button" onClick={() => { setError(''); cambiarModo(registro ? 'inicio' : 'registro'); }}>{registro ? 'Inicia sesión' : 'Crea una cuenta'}</button></p>
        </section>
    </div>;
}

// Foto de perfil, o las iniciales si no hay.
export function Avatar({ usuario, className = '' }) {
    return usuario?.avatar_url
        ? <img className={`perfil-avatar perfil-avatar-foto ${className}`} src={usuario.avatar_url} alt="" />
        : <span className={`perfil-avatar ${className}`} aria-hidden="true">{iniciales(usuario?.name)}</span>;
}

// Campana de avisos (te siguen, un amigo reseña). Se consulta al cargar, al volver a la pestaña y cada dos minutos; sin sesión no se pinta.
export function BotonNotificaciones() {
    const { usuario, solicitar } = useCuenta();
    const [datos, setDatos] = useState({ notificaciones: [], no_leidas: 0 });
    const [abierto, setAbierto] = useState(false);
    const [error, setError] = useState(false);
    const [errorSala, setErrorSala] = useState('');
    const [toasts, setToasts] = useState([]);
    const marco = useRef(null);
    const ultimoId = useRef(null);   // último aviso que el navegador ya conoce; null hasta la primera carga (lo que había antes no sale como toast)

    useEffect(() => {
        if (!usuario) { setDatos({ notificaciones: [], no_leidas: 0 }); setAbierto(false); setToasts([]); ultimoId.current = null; return undefined; }
        let vigente = true;
        const cargar = () => solicitar('/notificaciones').then((respuesta) => {
            if (!vigente) return;
            ultimoId.current = Math.max(ultimoId.current ?? 0, maxIdAviso(respuesta.notificaciones));
            setDatos(respuesta); setError(false);
        }).catch(() => { if (vigente) setError(true); });
        // Sondeo ligero: pregunta solo por lo posterior al último aviso conocido y enseña un toast por cada uno, además de la campana.
        const preguntar = () => {
            if (document.hidden || ultimoId.current === null) return;
            solicitar(`/notificaciones/nuevas?despues=${ultimoId.current}`).then((respuesta) => {
                const nuevos = avisosNuevos(respuesta.notificaciones, ultimoId.current);
                if (!vigente || !nuevos.length) return;
                ultimoId.current = maxIdAviso(nuevos);
                setDatos((actual) => ({ notificaciones: [...nuevos].reverse().concat(actual.notificaciones.filter((a) => !nuevos.some((n) => n.id === a.id))).slice(0, 30), no_leidas: respuesta.no_leidas }));
                setToasts((actuales) => agregarToasts(actuales, nuevos));
            }).catch(() => {});
        };
        cargar();
        const reloj = setInterval(() => { if (!document.hidden) cargar(); }, 120000);
        const rapido = setInterval(preguntar, INTERVALO_AVISOS_MS);
        window.addEventListener('focus', cargar);
        return () => { vigente = false; clearInterval(reloj); clearInterval(rapido); window.removeEventListener('focus', cargar); };
    }, [usuario?.id]);

    useEffect(() => {
        if (!abierto) return undefined;
        let vigente = true;
        solicitar('/notificaciones').then((respuesta) => { if (vigente) { setDatos(respuesta); setError(false); } }).catch(() => { if (vigente) setError(true); });
        const fuera = (evento) => { if (!marco.current?.contains(evento.target)) setAbierto(false); };
        const tecla = (evento) => { if (evento.key === 'Escape') setAbierto(false); };
        document.addEventListener('mousedown', fuera);
        document.addEventListener('keydown', tecla);
        return () => { vigente = false; document.removeEventListener('mousedown', fuera); document.removeEventListener('keydown', tecla); };
    }, [abierto, usuario?.id]);

    if (!usuario) return null;
    const contador = textoContador(datos.no_leidas);

    async function abrirAviso(aviso) {
        setErrorSala('');
        let destino = aviso.tipo === 'invitacion' ? `/perfil/${usuario.id}` : rutaAviso(aviso);
        if (aviso.tipo === 'sala') {   // la sala dice a qué título lleva
            try {
                const sala = await solicitar(`/salas/${aviso.clave}/unirse`, 'POST');
                const ruta = rutaDeClave(sala.clave);
                if (!ruta) throw new Error('No se encontró el título de la sala.');
                destino = `${ruta}?sala=${sala.codigo}`;
            } catch (fallo) { setErrorSala(fallo.message); return; }
        }
        setAbierto(false);
        if (!aviso.leida) {
            setDatos((actual) => ({ notificaciones: actual.notificaciones.map((n) => (n.id === aviso.id ? { ...n, leida: true } : n)), no_leidas: Math.max(0, actual.no_leidas - 1) }));
            solicitar(`/notificaciones/${aviso.id}/leida`, 'PATCH').catch(() => {});
        }
        navegar(destino);
    }
    const quitarToast = (id) => setToasts((actuales) => actuales.filter((t) => t.id !== id));
    async function leerTodas() {
        setDatos((actual) => ({ notificaciones: actual.notificaciones.map((n) => ({ ...n, leida: true })), no_leidas: 0 }));
        solicitar('/notificaciones/leidas', 'POST').catch(() => {});
    }

    return <div className="perfil avisos" ref={marco}>
        <button type="button" className="avisos-boton" onClick={() => setAbierto(!abierto)} aria-haspopup="true" aria-expanded={abierto}
            aria-label={datos.no_leidas ? `Avisos, ${datos.no_leidas} sin leer` : 'Avisos'}>
            <Icono nombre="campana" />
            {contador && <span className="avisos-contador" aria-hidden="true">{contador}</span>}
        </button>
        {abierto && <div className="perfil-menu avisos-panel" role="region" aria-label="Avisos">
            <div className="avisos-cabecera">
                <strong>Avisos</strong>
                <button type="button" onClick={leerTodas} disabled={!datos.no_leidas}>Marcar todo como leído</button>
            </div>
            {error && <p role="alert" className="panel-nota">No se pudieron cargar los avisos.</p>}
            {errorSala && <p role="alert" className="panel-nota">{errorSala}</p>}
            {!error && !datos.notificaciones.length && <p className="panel-nota">Aún no tienes avisos.</p>}
            <ul className="avisos-lista">{datos.notificaciones.map((aviso) => <li key={aviso.id}>
                <button type="button" className={aviso.leida ? '' : 'sin-leer'} onClick={() => abrirAviso(aviso)}>
                    <Avatar usuario={aviso.actor} className="perfil-avatar-pequeno" />
                    <span>{textoAviso(aviso)}{!aviso.leida && <span className="solo-lectores"> (sin leer)</span>}</span>
                </button>
            </li>)}</ul>
        </div>}
        {toasts.length > 0 && createPortal(<div className="toasts" role="region" aria-label="Avisos nuevos">
            {toasts.map((aviso) => <ToastAviso key={aviso.id} aviso={aviso} alAbrir={() => { quitarToast(aviso.id); abrirAviso(aviso); }} alCerrar={() => quitarToast(aviso.id)} />)}
        </div>, document.body)}
    </div>;
}

// Un aviso emergente: se cierra solo a los segundos; al pulsarlo lleva a lo que avisa (y lo marca como leído).
function ToastAviso({ aviso, alAbrir, alCerrar }) {
    useEffect(() => { const t = setTimeout(alCerrar, DURACION_TOAST_MS); return () => clearTimeout(t); }, [aviso.id]);
    return <div className="toast" role="status">
        <button type="button" className="toast-cuerpo" onClick={alAbrir}>
            <Avatar usuario={aviso.actor} className="perfil-avatar-pequeno" />
            <span><strong>{textoAviso(aviso)}</strong><small>{etiquetaAccionAviso(aviso.tipo)}</small></span>
        </button>
        <button type="button" className="toast-cerrar" onClick={alCerrar} aria-label="Cerrar aviso"><Icono nombre="cerrar" /></button>
    </div>;
}

// Perfil arriba a la derecha: botón de acceso sin sesión; con sesión, avatar con iniciales y menú.
export function BotonPerfil({ irAMiLista, irAAjustes }) {
    const { usuario, cargando, abrirAcceso, salir } = useCuenta();
    const [abierto, setAbierto] = useState(false);
    const [almacenamiento, setAlmacenamiento] = useState(false);
    const marco = useRef(null);

    useEffect(() => {
        if (!abierto) return undefined;
        const fuera = (evento) => { if (!marco.current?.contains(evento.target)) setAbierto(false); };
        const tecla = (evento) => { if (evento.key === 'Escape') setAbierto(false); };
        document.addEventListener('mousedown', fuera);
        document.addEventListener('keydown', tecla);
        return () => { document.removeEventListener('mousedown', fuera); document.removeEventListener('keydown', tecla); };
    }, [abierto]);

    if (cargando) return <span className="perfil-avatar perfil-cargando" aria-hidden="true" />;
    if (!usuario) return <button type="button" className="perfil-entrar" aria-label="Iniciar sesión" onClick={() => abrirAcceso('inicio')}><Icono nombre="perfil" /><span className="perfil-entrar-texto">Iniciar sesión</span></button>;

    return <div className="perfil" ref={marco}>
        <button type="button" className="perfil-boton" onClick={() => setAbierto(!abierto)} aria-haspopup="menu" aria-expanded={abierto} aria-label={`Cuenta de ${usuario.name}`}><Avatar usuario={usuario} /></button>
        <div className={`perfil-menu${abierto ? ' perfil-menu-abierto' : ''}`} role="menu" aria-hidden={!abierto} inert={!abierto}>
            <p className="perfil-nombre"><strong>{usuario.name}</strong><span>{usuario.email}</span></p>
            <button type="button" role="menuitem" onClick={() => { setAbierto(false); navegar(`/perfil/${usuario.id}`); }}><Icono nombre="perfil" /> Mi perfil</button>
            <button type="button" role="menuitem" onClick={() => { setAbierto(false); irAMiLista?.(); }}><Icono nombre="check" /> Mi lista</button>
            <button type="button" role="menuitem" onClick={() => { setAbierto(false); irAAjustes?.(); }}><Icono nombre="ajustes" /> Ajustes</button>
            {usuario.puede_administrar && <button type="button" role="menuitem" onClick={() => { setAbierto(false); setAlmacenamiento(true); }}><Icono nombre="info" /> Almacenamiento</button>}
            <button type="button" role="menuitem" onClick={() => { setAbierto(false); salir().catch(() => {}); }}><Icono nombre="salir" /> Cerrar sesión</button>
        </div>
        {almacenamiento && <VentanaAlmacenamiento cerrar={() => setAlmacenamiento(false)} />}
    </div>;
}

// Espacio que ocupa el motor de streaming y limpieza de sus restos (solo administradores). Borra únicamente carpetas del motor
// que ya no pertenecen a ninguna reproducción y llevan un rato sin tocarse.
function VentanaAlmacenamiento({ cerrar }) {
    const { solicitar } = useCuenta();
    const [datos, setDatos] = useState(null);
    const [error, setError] = useState('');
    const [confirmar, setConfirmar] = useState(false);
    const [trabajando, setTrabajando] = useState(false);
    const [resultado, setResultado] = useState('');

    const cargar = () => solicitar('/ajustes/almacenamiento').then((respuesta) => { setDatos(respuesta); setError(''); }).catch((fallo) => setError(fallo.message));
    useEffect(() => { cargar(); }, []);

    async function limpiar() {
        setTrabajando(true); setConfirmar(false); setResultado('');
        try {
            const hecho = await solicitar('/ajustes/almacenamiento/limpiar', 'POST');
            setResultado(hecho.borradas ? `Se liberaron ${textoTamano(hecho.bytes)} (${hecho.borradas} ${hecho.borradas === 1 ? 'carpeta' : 'carpetas'}).` : 'No había nada que borrar.');
            await cargar();
        } catch (fallo) { setError(fallo.message); } finally { setTrabajando(false); }
    }

    return <VentanaMedia cerrar={cerrar} etiqueta="Almacenamiento del motor">
        <div className="almacenamiento">
            <h2>Almacenamiento</h2>
            {error && <p role="alert" className="catalogo-error">{error}</p>}
            {!datos && !error && <p role="status">Midiendo…</p>}
            {datos && <>
                <dl className="almacenamiento-datos">
                    <div><dt>En uso ahora</dt><dd>{textoTamano(datos.activas.bytes)}<small>{datos.activas.carpetas} {datos.activas.carpetas === 1 ? 'reproducción' : 'reproducciones'}</small></dd></div>
                    <div><dt>Restos antiguos</dt><dd>{textoTamano(datos.inactivas.bytes)}<small>{datos.inactivas.carpetas} {datos.inactivas.carpetas === 1 ? 'carpeta' : 'carpetas'}</small></dd></div>
                    <div><dt>Se pueden borrar</dt><dd>{textoTamano(datos.eliminables.bytes)}<small>{datos.eliminables.carpetas} {datos.eliminables.carpetas === 1 ? 'carpeta' : 'carpetas'}</small></dd></div>
                </dl>
                <p className="panel-nota">Solo se borran restos del motor que ya no se están viendo y llevan más de {Math.round(datos.minimo_segundos / 60)} minutos sin usarse. Lo que estás viendo no se toca.</p>
                {resultado && <p role="status">{resultado}</p>}
                {!confirmar
                    ? <button type="button" className="boton-reproducir" disabled={trabajando || datos.eliminables.carpetas === 0} onClick={() => setConfirmar(true)}><Icono nombre="papelera" /> {trabajando ? 'Borrando…' : 'Borrar restos'}</button>
                    : <div className="almacenamiento-confirmar" role="group" aria-label="Confirmar el borrado">
                        <span>¿Borrar {textoTamano(datos.eliminables.bytes)} de restos? No se puede deshacer.</span>
                        <button type="button" className="boton-reproducir" onClick={limpiar}>Sí, borrar</button>
                        <button type="button" onClick={() => setConfirmar(false)}>Cancelar</button>
                    </div>}
            </>}
        </div>
    </VentanaMedia>;
}

export function Estrellas({ valor, cambiar, tamano = '' }) {
    return <span className={`estrellas ${tamano}`} role={cambiar ? 'radiogroup' : 'img'} aria-label={cambiar ? 'Puntuación' : `${valor} de 5`}>
        {[1, 2, 3, 4, 5].map((n) => (cambiar
            ? <button key={n} type="button" role="radio" aria-checked={valor === n} aria-label={`${n} de 5`} onClick={() => cambiar(n)}><Icono nombre="estrella" relleno={n <= valor} /></button>
            : <Icono key={n} nombre="estrella" relleno={n <= Math.round(valor)} />))}
    </span>;
}

// Texto de una reseña: si un administrador la ha marcado como spoiler se esconde tras un botón.
export function TextoResena({ texto, spoiler, clase = 'resena-texto' }) {
    const [visible, setVisible] = useState(false);
    if (!spoiler || visible) return <p className={clase}>{spoiler && <span className="etiqueta-spoiler">Spoiler</span>}{texto}</p>;
    return <p className="resena-spoiler"><Icono nombre="info" /> Esta reseña tiene spoilers. <button type="button" onClick={() => setVisible(true)}>Mostrar</button></p>;
}

// «Me gusta» y comentarios de una reseña. Leer es público; para escribir hay que iniciar sesión y solo se borra lo propio.
function InteraccionResena({ resena, actualizar }) {
    const { usuario, solicitar, abrirAcceso } = useCuenta();
    const [abierto, setAbierto] = useState(false);
    const [comentarios, setComentarios] = useState(null);
    const [texto, setTexto] = useState('');
    const [error, setError] = useState('');
    const [ocupado, setOcupado] = useState(false);
    const aplicar = (totales) => actualizar({ me_gusta: totales.me_gusta, yo_me_gusta: totales.yo_me_gusta, comentarios: totales.comentarios });

    const cargar = () => solicitar(`/resenas/${resena.id}/comentarios`).then((datos) => setComentarios(datos.comentarios)).catch((fallo) => { setError(fallo.message); setComentarios([]); });
    useEffect(() => { if (abierto && comentarios === null) cargar(); }, [abierto]);

    async function alternarMeGusta() {
        if (!usuario) { abrirAcceso('inicio'); return; }
        setError('');
        try { aplicar(await solicitar(`/resenas/${resena.id}/me-gusta`, resena.yo_me_gusta ? 'DELETE' : 'PUT')); } catch (fallo) { setError(fallo.message); }
    }
    async function comentar(evento) {
        evento.preventDefault();
        setOcupado(true); setError('');
        try {
            aplicar(await solicitar(`/resenas/${resena.id}/comentarios`, 'POST', { texto }));
            setTexto('');
            await cargar();
        } catch (fallo) { setError(fallo.message); } finally { setOcupado(false); }
    }
    async function borrar(id) {
        setError('');
        try { aplicar(await solicitar(`/comentarios/${id}`, 'DELETE')); await cargar(); } catch (fallo) { setError(fallo.message); }
    }

    return <div className="resena-interaccion">
        <div className="resena-interaccion-botones">
            <button type="button" aria-pressed={resena.yo_me_gusta === true} onClick={alternarMeGusta}><Icono nombre="corazon" relleno={resena.yo_me_gusta === true} /> {textoMeGusta(resena.me_gusta)}</button>
            <button type="button" aria-expanded={abierto} onClick={() => setAbierto(!abierto)}>{textoComentarios(resena.comentarios)}</button>
        </div>
        {error && <p role="alert" className="catalogo-error">{error}</p>}
        {abierto && <div className="comentarios">
            {comentarios === null && <p role="status" className="panel-nota">Cargando comentarios…</p>}
            {comentarios?.length === 0 && <p className="panel-nota">Todavía no hay comentarios.</p>}
            <ul className="comentarios-lista">{(comentarios ?? []).map((comentario) => <li key={comentario.id}>
                <Avatar usuario={comentario.usuario} className="perfil-avatar-pequeno" />
                <p><button type="button" className="enlace-perfil" onClick={() => navegar(`/perfil/${comentario.usuario.id}`)}>{comentario.usuario.name}</button> {comentario.texto}</p>
                {(comentario.mio || esAdminRol(usuario?.rol)) && <button type="button" className="comentario-borrar" onClick={() => borrar(comentario.id)} aria-label={comentario.mio ? 'Borrar mi comentario' : `Eliminar el comentario de ${comentario.usuario.name}`}><Icono nombre="papelera" /></button>}
            </li>)}</ul>
            {usuario ? <form className="comentario-formulario" onSubmit={comentar}>
                <label className="solo-lectores" htmlFor={`comentario-${resena.id}`}>Tu comentario</label>
                <textarea id={`comentario-${resena.id}`} value={texto} onChange={(evento) => setTexto(evento.target.value)} maxLength="500" rows="2" placeholder="Escribe un comentario" required />
                <div><small>{texto.length}/500</small><button className="boton boton-principal" disabled={ocupado || !texto.trim()}>Comentar</button></div>
            </form> : <button type="button" className="boton boton-secundario" onClick={() => abrirAcceso('inicio')}>Inicia sesión para comentar</button>}
        </div>}
    </div>;
}

// «Recomendar a un amigo»: elige entre tus amigos (seguimiento mutuo) y le llega un aviso con el título.
export function RecomendarAmigo({ item }) {
    const { usuario, solicitar, abrirAcceso } = useCuenta();
    const [abierto, setAbierto] = useState(false);
    const [amigos, setAmigos] = useState(null);
    const [enviados, setEnviados] = useState([]);
    const [error, setError] = useState('');
    const marco = useRef(null);

    useEffect(() => {
        if (!abierto) return undefined;
        const fuera = (evento) => { if (!marco.current?.contains(evento.target)) setAbierto(false); };
        const tecla = (evento) => { if (evento.key === 'Escape') setAbierto(false); };
        document.addEventListener('mousedown', fuera);
        document.addEventListener('keydown', tecla);
        return () => { document.removeEventListener('mousedown', fuera); document.removeEventListener('keydown', tecla); };
    }, [abierto]);

    function abrir() {
        if (!usuario) { abrirAcceso('inicio'); return; }
        setAbierto(!abierto);
        if (!abierto) solicitar('/amigos').then((datos) => setAmigos(datos.amigos)).catch((fallo) => { setAmigos([]); setError(fallo.message); });
    }
    async function enviar(amigo) {
        setError('');
        try {
            await solicitar('/recomendaciones', 'POST', { clave: claveItem(item), titulo: item.titulo, amigo_id: amigo.id });
            setEnviados((actuales) => [...actuales, amigo.id]);
        } catch (fallo) { setError(fallo.message); }
    }

    return <div className="anadir-lista" ref={marco}>
        <button type="button" className="boton boton-secundario boton-icono" aria-haspopup="dialog" aria-expanded={abierto} aria-label="Recomendar a un amigo" title="Recomendar a un amigo" onClick={abrir}><Icono nombre="enviar" /></button>
        {abierto && <div className="anadir-lista-menu" role="dialog" aria-label="Recomendar a un amigo">
            <p className="anadir-lista-titulo">Recomendar a…</p>
            {amigos === null && <p role="status" className="anadir-lista-vacio">Cargando amigos…</p>}
            {amigos?.length === 0 && !error && <p className="anadir-lista-vacio">Aún no tienes amigos. Sigue a alguien y que te siga de vuelta.</p>}
            {amigos?.map((amigo) => <button key={amigo.id} type="button" className="recomendar-amigo" disabled={enviados.includes(amigo.id)} onClick={() => enviar(amigo)}>
                <Avatar usuario={amigo} className="perfil-avatar-pequeno" /><span>{amigo.name}</span>{enviados.includes(amigo.id) && <span className="recomendar-enviado"><Icono nombre="check" /> Enviado</span>}
            </button>)}
            {error && <p role="alert" className="catalogo-error">{error}</p>}
        </div>}
    </div>;
}

// Reseñas de un título, en su página de detalle. «clave» identifica el título en la comunidad (catálogo, tipo e ID).
export function Resenas({ clave, titulo = null, poster = null }) {
    const { usuario, solicitar, abrirAcceso } = useCuenta();
    const [lista, setLista] = useState(null);
    const [error, setError] = useState('');
    const [editando, setEditando] = useState(false);
    const [puntuacion, setPuntuacion] = useState(5);
    const [ocupado, setOcupado] = useState(false);

    async function cargar() {
        try { setLista((await solicitar(`/peliculas/${rutaPelicula(clave)}/resenas`)).resenas); } catch (fallo) { setError(fallo.message); setLista([]); }
    }
    useEffect(() => { cargar(); }, [clave]);

    const mia = usuario && lista?.find((resena) => resena.usuario_id === usuario.id);
    async function moderar(resena, accion) {
        setError('');
        if (accion === 'borrar' && !window.confirm(`¿Eliminar la reseña de ${resena.usuario_nombre}? Se borran también sus comentarios y no se puede deshacer.`)) return;
        try {
            if (accion === 'borrar') await solicitar(`/resenas/${resena.id}`, 'DELETE');
            else await solicitar(`/resenas/${resena.id}/spoiler`, resena.spoiler ? 'DELETE' : 'PUT');
            await cargar();
        } catch (fallo) { setError(fallo.message); }
    }
    const media = lista?.length ? lista.reduce((suma, resena) => suma + resena.puntuacion, 0) / lista.length : 0;

    async function guardar(evento) {
        evento.preventDefault();
        setOcupado(true); setError('');
        try {
            await solicitar(`/peliculas/${rutaPelicula(clave)}/resena`, 'PUT', { ...Object.fromEntries(new FormData(evento.currentTarget)), puntuacion, pelicula_titulo: titulo, pelicula_poster: poster });
            setEditando(false);
            await cargar();
        } catch (fallo) { setError(fallo.message); } finally { setOcupado(false); }
    }
    async function borrar() {
        setOcupado(true); setError('');
        try { await solicitar(`/peliculas/${rutaPelicula(clave)}/resena`, 'DELETE'); await cargar(); } catch (fallo) { setError(fallo.message); } finally { setOcupado(false); }
    }

    return <section className="resenas" aria-labelledby="titulo-resenas">
        <div className="resenas-cabecera">
            <h4 id="titulo-resenas">Reseñas</h4>
            {lista?.length > 0 && <span className="resenas-media"><Estrellas valor={media} /> {media.toFixed(1).replace('.', ',')} · {lista.length} {lista.length === 1 ? 'reseña' : 'reseñas'}</span>}
        </div>
        {error && <p role="alert" className="catalogo-error">{error}</p>}
        {!usuario && <div className="resenas-cta"><p>¿La has visto? Cuéntale a los demás qué te ha parecido.</p><button type="button" className="boton boton-secundario" onClick={() => abrirAcceso('inicio')}>Inicia sesión para opinar</button></div>}
        {usuario && !editando && <button type="button" className="boton boton-secundario" onClick={() => { setPuntuacion(mia?.puntuacion ?? 5); setEditando(true); }}>{mia ? 'Editar mi reseña' : 'Escribir una reseña'}</button>}
        {usuario && editando && <form className="resena-formulario" onSubmit={guardar}>
            <Estrellas valor={puntuacion} cambiar={setPuntuacion} tamano="estrellas-grandes" />
            <label>Titular<input name="titulo" maxLength="255" defaultValue={mia?.titulo ?? ''} placeholder="Resúmela en una frase" required /></label>
            <label>Tu reseña<textarea name="texto" maxLength="5000" defaultValue={mia?.texto ?? ''} placeholder="Sin destripar el final" required /></label>
            <div className="resena-acciones">
                <button className="boton boton-principal" disabled={ocupado}>Publicar</button>
                <button type="button" className="boton boton-secundario" onClick={() => setEditando(false)}>Cancelar</button>
                {mia && <button type="button" className="resena-borrar" disabled={ocupado} onClick={borrar}>Borrar mi reseña</button>}
            </div>
        </form>}
        {lista === null ? <p className="resenas-vacio" role="status">Cargando reseñas…</p>
            : lista.length === 0 ? <p className="resenas-vacio">Todavía nadie ha opinado. ¡Sé el primero!</p>
                : <ul className="resenas-lista">{lista.map((resena) => <li key={resena.id}>
                    <button type="button" className="perfil-boton" onClick={() => navegar(`/perfil/${resena.usuario_id}`)} aria-label={`Perfil de ${resena.usuario_nombre}`}><Avatar usuario={{ name: resena.usuario_nombre, avatar_url: resena.usuario_avatar }} className="perfil-avatar-pequeno" /></button>
                    <div>
                        <p className="resena-autor"><button type="button" className="enlace-perfil" onClick={() => navegar(`/perfil/${resena.usuario_id}`)}>{resena.usuario_nombre}</button><Estrellas valor={resena.puntuacion} /></p>
                        <p className="resena-titulo">{resena.titulo}</p>
                        <TextoResena texto={resena.texto} spoiler={resena.spoiler} />
                        {esAdminRol(usuario?.rol) && <div className="resena-moderacion" role="group" aria-label={`Moderar la reseña de ${resena.usuario_nombre}`}>
                            <button type="button" onClick={() => moderar(resena, 'spoiler')}>{resena.spoiler ? 'Quitar spoiler' : 'Marcar como spoiler'}</button>
                            <button type="button" className="peligro" onClick={() => moderar(resena, 'borrar')}>Eliminar reseña</button>
                        </div>}
                        <InteraccionResena resena={resena} actualizar={(cambio) => setLista((actual) => actual.map((r) => (r.id === resena.id ? { ...r, ...cambio } : r)))} />
                    </div>
                </li>)}</ul>}
    </section>;
}

// «Añadir a una lista»: casillas con las listas propias (menos «Mi lista», que tiene su botón) y crear una nueva al vuelo.
export function AnadirALista({ item }) {
    const { usuario, listas, enLista, alternarEnLista, crearLista, abrirAcceso } = useCuenta();
    const [abierto, setAbierto] = useState(false);
    const [error, setError] = useState('');
    const marco = useRef(null);

    useEffect(() => {
        if (!abierto) return undefined;
        const fuera = (evento) => { if (!marco.current?.contains(evento.target)) setAbierto(false); };
        const tecla = (evento) => { if (evento.key === 'Escape') setAbierto(false); };
        document.addEventListener('mousedown', fuera);
        document.addEventListener('keydown', tecla);
        return () => { document.removeEventListener('mousedown', fuera); document.removeEventListener('keydown', tecla); };
    }, [abierto]);

    const intentar = (accion) => accion().then(() => setError('')).catch((fallo) => setError(fallo.message));
    const otras = listas.filter((lista) => !lista.principal);

    return <div className="anadir-lista" ref={marco}>
        <button type="button" className="boton boton-secundario boton-icono" aria-haspopup="dialog" aria-expanded={abierto} aria-label="Añadir a una lista" title="Añadir a una lista"
            onClick={() => (usuario ? setAbierto(!abierto) : abrirAcceso('inicio'))}><Icono nombre="lista" /></button>
        {abierto && <div className="anadir-lista-menu" role="dialog" aria-label="Añadir a una lista">
            <p className="anadir-lista-titulo">Guardar en…</p>
            {otras.length === 0 && <p className="anadir-lista-vacio">Aún no tienes otras listas.</p>}
            {otras.map((lista) => <label key={lista.id}><input type="checkbox" checked={enLista(item, lista)} onChange={() => intentar(() => alternarEnLista(lista, item))} /> {lista.nombre}{lista.rol === 'colaborador' ? ` (de ${lista.propietario.name})` : ''}</label>)}
            <form onSubmit={(evento) => {
                evento.preventDefault();
                const campo = evento.currentTarget.elements.nombre;
                const nombre = campo.value.trim();
                if (!nombre) return;
                intentar(async () => { const lista = await crearLista(nombre); await alternarEnLista(lista, item); campo.value = ''; });
            }}>
                <input name="nombre" maxLength="80" placeholder="Nueva lista" aria-label="Nombre de la nueva lista" />
                <button type="submit" aria-label="Crear lista"><Icono nombre="mas" /></button>
            </form>
            {error && <p role="alert" className="catalogo-error">{error}</p>}
        </div>}
    </div>;
}

// Ventana con un vídeo o una imagen a tamaño grande (tráilers y galería de la ficha).
export function VentanaMedia({ cerrar, etiqueta, children }) {
    useEffect(() => {
        const tecla = (evento) => { if (evento.key === 'Escape') cerrar(); };
        document.addEventListener('keydown', tecla);
        return () => document.removeEventListener('keydown', tecla);
    }, []);
    return <div className="ventana-fondo" onMouseDown={(evento) => { if (evento.target === evento.currentTarget) cerrar(); }}>
        <section className="ventana-media" role="dialog" aria-modal="true" aria-label={etiqueta}>
            <button type="button" className="ventana-cerrar" onClick={cerrar} aria-label="Cerrar"><Icono nombre="cerrar" /></button>
            {children}
        </section>
    </div>;
}

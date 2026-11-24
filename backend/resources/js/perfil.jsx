import React, { useEffect, useRef, useState } from 'react';
import { Icono } from './iconos.jsx';
import { Avatar, Estrellas, TextoResena, irATitulo, navegar, useCuenta } from './comunidad.jsx';
import { textoColaboradores, alturaBanner, BANNER_ALTO, urlPosterPequeno, permisosSobre, etiquetaRol } from './almacen.js';


// Página de perfil (/perfil/ID): banner, foto, estado, cifras, seguir y pestañas con listas, amigos, seguidores, seguidos y reseñas.
// Todo es público; quien mira su propio perfil además lo edita y gestiona sus listas aquí.
const PESTANAS = [['listas', 'Listas'], ['amigos', 'Amigos'], ['seguidores', 'Seguidores'], ['siguiendo', 'Siguiendo'], ['resenas', 'Reseñas']];

export default function Perfil({ id, abrir, Tarjeta }) {
    const { usuario, solicitar, abrirAcceso, listas: misListas } = useCuenta();
    const [estado, setEstado] = useState({ cargando: true });
    const [pestana, setPestana] = useState('listas');
    const [editando, setEditando] = useState(false);
    const [ocupado, setOcupado] = useState(false);
    const [error, setError] = useState('');

    async function cargar() {
        try { setEstado({ perfil: (await solicitar(`/usuarios/${id}`)).perfil }); } catch (fallo) { setEstado({ error: fallo.message }); }
    }
    useEffect(() => { setEstado({ cargando: true }); setPestana('listas'); setEditando(false); cargar(); }, [id, usuario?.id]);
    // Las listas propias se editan con el contexto de la cuenta: al cambiar, se vuelve a pedir el perfil.
    useEffect(() => { if (estado.perfil?.relacion.propio) cargar(); }, [misListas]);

    const perfil = estado.perfil;
    if (estado.cargando) return <div className="perfil-pagina"><div className="esqueleto perfil-banner" aria-hidden="true" /><p role="status" className="solo-lectores">Cargando perfil…</p></div>;
    if (estado.error) return <div className="perfil-pagina estado-vacio"><p role="alert" className="catalogo-error">{estado.error}</p></div>;

    const { propio, lo_sigo: loSigo, me_sigue: meSigue } = perfil.relacion;
    async function alternarSeguir() {
        if (!usuario) { abrirAcceso('inicio'); return; }
        setOcupado(true); setError('');
        try { await solicitar(`/usuarios/${perfil.id}/seguir`, loSigo ? 'DELETE' : 'PUT'); await cargar(); } catch (fallo) { setError(fallo.message); } finally { setOcupado(false); }
    }
    const permisos = permisosSobre(usuario, perfil);   // qué puede hacer quien mira sobre esta persona (el servidor lo vuelve a comprobar)
    async function administrar(accion) {
        setOcupado(true); setError('');
        try {
            if (accion === 'eliminar') {
                if (!window.confirm(`¿Eliminar la cuenta de ${perfil.name}? Se borran sus reseñas, comentarios y listas y no se puede deshacer.`)) return;
                await solicitar(`/admin/usuarios/${perfil.id}`, 'DELETE');
                navegar('/');
                return;
            }
            await solicitar(`/admin/usuarios/${perfil.id}/admin`, accion === 'hacer-admin' ? 'PUT' : 'DELETE');
            await cargar();
        } catch (fallo) { setError(fallo.message); } finally { setOcupado(false); }
    }
    const cuenta = { listas: perfil.listas.length, amigos: perfil.amigos.length, seguidores: perfil.seguidores.length, siguiendo: perfil.siguiendo.length, resenas: perfil.resenas.length };

    return <div className="perfil-pagina">
        <div className="perfil-banner" style={{ height: `${alturaBanner(perfil.banner_alto)}vh` }}>{perfil.banner_url && <img src={perfil.banner_url} alt="" />}</div>
        <section className="perfil-ficha" aria-label={`Perfil de ${perfil.name}`}>
            <Avatar usuario={perfil} className="perfil-avatar-grande" />
            <div className="perfil-datos">
                <h1>{perfil.name}{etiquetaRol(perfil.rol) && <span className="perfil-rol">{etiquetaRol(perfil.rol)}</span>}</h1>
                {perfil.estado && <p className="perfil-estado">{perfil.estado}</p>}
                <p className="perfil-cifras">
                    <button type="button" onClick={() => setPestana('seguidores')}><strong>{cuenta.seguidores}</strong> seguidores</button>
                    <button type="button" onClick={() => setPestana('siguiendo')}><strong>{cuenta.siguiendo}</strong> siguiendo</button>
                    <button type="button" onClick={() => setPestana('amigos')}><strong>{cuenta.amigos}</strong> amigos</button>
                </p>
            </div>
            <div className="perfil-acciones">
                {loSigo && meSigue && <span className="perfil-insignia"><Icono nombre="personas" /> Amigos</span>}
                {!loSigo && meSigue && <span className="perfil-insignia">Te sigue</span>}
                {propio
                    ? <button type="button" className="boton boton-secundario" onClick={() => setEditando(true)}><Icono nombre="editar" /> Editar perfil</button>
                    : <button type="button" className={`boton ${loSigo ? 'boton-secundario' : 'boton-principal'}`} disabled={ocupado} onClick={alternarSeguir}>
                        {loSigo ? <><Icono nombre="check" /> Siguiendo</> : <><Icono nombre="mas" /> {meSigue ? 'Seguir también' : 'Seguir'}</>}
                    </button>}
            </div>
            {error && <p role="alert" className="catalogo-error">{error}</p>}
            {(permisos.eliminar || permisos.cambiarRol) && <div className="perfil-admin" role="group" aria-label={`Administración de ${perfil.name}`}>
                <strong><Icono nombre="ajustes" /> Administración</strong>
                {permisos.cambiarRol && <button type="button" className="boton boton-secundario" disabled={ocupado} onClick={() => administrar(perfil.rol === 'admin' ? 'quitar-admin' : 'hacer-admin')}>{perfil.rol === 'admin' ? 'Quitar administrador' : 'Hacer administrador'}</button>}
                <button type="button" className="boton boton-secundario" disabled title="Próximamente: hará falta un servicio de correo">Restablecer contraseña · próximamente</button>
                {permisos.eliminar && <button type="button" className="boton boton-peligro" disabled={ocupado} onClick={() => administrar('eliminar')}><Icono nombre="papelera" /> Eliminar usuario</button>}
            </div>}
        </section>

        <nav className="perfil-pestanas" aria-label="Secciones del perfil">
            {PESTANAS.map(([clave, nombre]) => <button key={clave} type="button" aria-pressed={pestana === clave} onClick={() => setPestana(clave)}>{nombre} <span>{cuenta[clave]}</span></button>)}
        </nav>

        <div className="perfil-contenido">
            {pestana === 'listas' && <Listas perfil={perfil} propio={propio} abrir={abrir} Tarjeta={Tarjeta} />}
            {pestana === 'amigos' && <>
                {propio && <BuscarPersonas />}
                <Personas lista={perfil.amigos} vacio={propio ? 'Aún no tienes amigos. Cuando alguien a quien sigues te siga también, aparecerá aquí.' : 'Todavía no tiene amigos en TFlix.'} />
            </>}
            {pestana === 'seguidores' && <Personas lista={perfil.seguidores} vacio="Nadie le sigue todavía." />}
            {pestana === 'siguiendo' && <Personas lista={perfil.siguiendo} vacio="No sigue a nadie todavía." />}
            {pestana === 'resenas' && (perfil.resenas.length ? <ul className="resenas-perfil">{perfil.resenas.map((resena) => {
                const poster = urlPosterPequeno(resena.pelicula_poster);
                const titulo = resena.pelicula_titulo || 'Título sin nombre';
                return <li key={resena.id} className="resena-perfil">
                    <button type="button" className="resena-perfil-poster" onClick={() => irATitulo(resena.pelicula_id)} aria-label={`Ver ${titulo}`}>
                        {poster ? <img src={poster} alt="" loading="lazy" /> : <span className="resena-perfil-sin-poster" aria-hidden="true">{titulo}</span>}
                    </button>
                    <div className="resena-perfil-cuerpo">
                        <button type="button" className="resena-perfil-titulo" onClick={() => irATitulo(resena.pelicula_id)}>{titulo}</button>
                        <Estrellas valor={resena.puntuacion} />
                        <p className="resena-titulo">{resena.titulo}</p>
                        <TextoResena texto={resena.texto} spoiler={resena.spoiler} />
                    </div>
                </li>;
            })}</ul> : <p className="resenas-vacio">Todavía no ha escrito reseñas.</p>)}
        </div>
        {editando && <EditarPerfil cerrar={() => setEditando(false)} alGuardar={() => { setEditando(false); cargar(); }} />}
    </div>;
}

function Personas({ lista, vacio }) {
    if (!lista.length) return <p className="resenas-vacio">{vacio}</p>;
    return <ul className="personas">{lista.map((persona) => <li key={persona.id}>
        <button type="button" onClick={() => navegar(`/perfil/${persona.id}`)}>
            <Avatar usuario={persona} />
            <span><strong>{persona.name}</strong>{persona.estado && <small>{persona.estado}</small>}</span>
        </button>
    </li>)}</ul>;
}

function BuscarPersonas() {
    const { solicitar } = useCuenta();
    const [texto, setTexto] = useState('');
    const [resultados, setResultados] = useState(null);

    useEffect(() => {
        const consulta = texto.trim();
        if (consulta.length < 2) { setResultados(null); return undefined; }
        const temporizador = setTimeout(() => {
            solicitar(`/usuarios?q=${encodeURIComponent(consulta)}`).then((datos) => setResultados(datos.usuarios)).catch(() => setResultados([]));
        }, 300);
        return () => clearTimeout(temporizador);
    }, [texto]);

    return <div className="buscar-personas">
        <label className="catalogo-busqueda"><Icono nombre="buscar" className="busqueda-icono" /><span className="solo-lectores">Buscar personas</span>
            <input type="search" placeholder="Busca a tus amigos por su nombre" value={texto} onChange={(evento) => setTexto(evento.target.value)} />
        </label>
        {resultados && <Personas lista={resultados} vacio="Nadie se llama así en TFlix." />}
    </div>;
}

// Invitaciones pendientes para colaborar en listas de otras personas (solo en el perfil propio).
function Invitaciones() {
    const { solicitar, recargarListas } = useCuenta();
    const [invitaciones, setInvitaciones] = useState([]);
    const [error, setError] = useState('');
    const cargar = () => solicitar('/invitaciones').then((datos) => setInvitaciones(datos.invitaciones)).catch(() => setInvitaciones([]));
    useEffect(() => { cargar(); }, []);
    async function responder(invitacion, aceptar) {
        setError('');
        try {
            await solicitar(aceptar ? `/invitaciones/${invitacion.lista_id}/aceptar` : `/invitaciones/${invitacion.lista_id}`, aceptar ? 'POST' : 'DELETE');
            await Promise.all([cargar(), aceptar ? recargarListas() : Promise.resolve()]);
        } catch (fallo) { setError(fallo.message); cargar(); }
    }
    if (!invitaciones.length && !error) return null;
    return <section className="invitaciones" aria-label="Invitaciones a listas">
        <h2>Invitaciones</h2>
        {error && <p role="alert" className="catalogo-error">{error}</p>}
        <ul>{invitaciones.map((invitacion) => <li key={invitacion.lista_id}>
            <Avatar usuario={invitacion.propietario} className="perfil-avatar-pequeno" />
            <p><strong>{invitacion.propietario.name}</strong> te invita a colaborar en «{invitacion.nombre}»</p>
            <button type="button" className="boton boton-principal" onClick={() => responder(invitacion, true)}>Aceptar</button>
            <button type="button" className="boton boton-secundario" onClick={() => responder(invitacion, false)}>Rechazar</button>
        </li>)}</ul>
    </section>;
}

// Quién colabora en una lista propia: invitar (por búsqueda de nombre), ver quién falta por aceptar y retirar a alguien.
function Colaboradores({ lista }) {
    const { solicitar, invitarAColaborar, quitarColaborador } = useCuenta();
    const [texto, setTexto] = useState('');
    const [resultados, setResultados] = useState([]);
    const [error, setError] = useState('');
    const intentar = (accion) => accion().then(() => setError('')).catch((fallo) => setError(fallo.message));

    useEffect(() => {
        const consulta = texto.trim();
        if (consulta.length < 2) { setResultados([]); return undefined; }
        const temporizador = setTimeout(() => {
            solicitar(`/usuarios?q=${encodeURIComponent(consulta)}`).then((datos) => setResultados(datos.usuarios)).catch(() => setResultados([]));
        }, 300);
        return () => clearTimeout(temporizador);
    }, [texto]);

    const miembros = new Set(lista.colaboradores.map((c) => c.id));
    const candidatos = resultados.filter((u) => u.id !== lista.propietario.id && !miembros.has(u.id));
    return <div className="colaboradores" role="group" aria-label={`Colaboradores de ${lista.nombre}`}>
        {error && <p role="alert" className="catalogo-error">{error}</p>}
        {lista.colaboradores.length === 0 && <p className="panel-nota">Nadie más colabora todavía.</p>}
        <ul>{lista.colaboradores.map((c) => <li key={c.id}>
            <Avatar usuario={c} className="perfil-avatar-pequeno" />
            <span className="colaborador-nombre">{c.name}{c.estado === 'pendiente' && <small> · invitación pendiente</small>}</span>
            <button type="button" className="boton-icono-suelto" aria-label={c.estado === 'pendiente' ? `Cancelar la invitación a ${c.name}` : `Quitar a ${c.name} de ${lista.nombre}`} onClick={() => intentar(() => quitarColaborador(lista, c.id))}><Icono nombre="cerrar" /></button>
        </li>)}</ul>
        <label className="catalogo-busqueda"><Icono nombre="buscar" className="busqueda-icono" /><span className="solo-lectores">Buscar a quién invitar</span>
            <input type="search" placeholder="Invitar por nombre" value={texto} onChange={(evento) => setTexto(evento.target.value)} />
        </label>
        {candidatos.length > 0 && <ul className="colaboradores-candidatos">{candidatos.map((u) => <li key={u.id}>
            <Avatar usuario={u} className="perfil-avatar-pequeno" />
            <span className="colaborador-nombre">{u.name}</span>
            <button type="button" className="boton boton-secundario" onClick={() => intentar(async () => { await invitarAColaborar(lista, u.id); setTexto(''); })}>Invitar</button>
        </li>)}</ul>}
    </div>;
}

function Listas({ perfil, propio, abrir, Tarjeta }) {
    const { listas: misListas, usuario, crearLista, renombrarLista, borrarLista, alternarEnLista, quitarColaborador } = useCuenta();
    const [renombrando, setRenombrando] = useState(null);
    const [gestionando, setGestionando] = useState(null);
    const [error, setError] = useState('');
    // En el perfil propio se usan las listas de la cuenta (ya al día); en uno ajeno, las que trae el perfil.
    const listas = propio && misListas.length ? misListas : perfil.listas;
    const intentar = (accion) => accion().then(() => setError('')).catch((fallo) => setError(fallo.message));

    return <div className="perfil-listas">
        {error && <p role="alert" className="catalogo-error">{error}</p>}
        {propio && <Invitaciones />}
        {propio && <form className="nueva-lista" onSubmit={(evento) => {
            evento.preventDefault();
            const formulario = evento.currentTarget;
            const nombre = formulario.elements.nombre.value.trim();
            if (nombre) intentar(async () => { await crearLista(nombre, formulario.elements.descripcion.value.trim()); formulario.reset(); });
        }}>
            <input name="nombre" maxLength="80" placeholder="Nombre de la nueva lista (p. ej. Favoritas de terror)" aria-label="Nombre de la nueva lista" required />
            <input name="descripcion" maxLength="500" placeholder="Descripción (opcional)" aria-label="Descripción de la nueva lista" />
            <button type="submit" className="boton boton-principal"><Icono nombre="mas" /> Crear lista</button>
        </form>}
        {listas.map((lista) => <section key={lista.id} className="perfil-lista" aria-label={lista.nombre}>
            {renombrando === lista.id ? <form className="nueva-lista" onSubmit={(evento) => {
                evento.preventDefault();
                const formulario = evento.currentTarget;
                intentar(async () => { await renombrarLista(lista, formulario.elements.nombre.value.trim(), formulario.elements.descripcion.value.trim()); setRenombrando(null); });
            }}>
                <input name="nombre" maxLength="80" defaultValue={lista.nombre} aria-label="Nombre de la lista" required />
                <input name="descripcion" maxLength="500" defaultValue={lista.descripcion ?? ''} aria-label="Descripción de la lista" />
                <button type="submit" className="boton boton-principal">Guardar</button>
                <button type="button" className="boton boton-secundario" onClick={() => setRenombrando(null)}>Cancelar</button>
            </form> : <div className="perfil-lista-cabecera">
                <h2>{lista.nombre} <span>{lista.elementos.length}</span></h2>
                {(lista.colaboradores?.length > 0 || lista.rol === 'colaborador') && <span className="lista-compartida"><Icono nombre="personas" /> {lista.rol === 'colaborador' ? `De ${lista.propietario.name}` : 'Compartida'}{textoColaboradores(lista.colaboradores) && ` · con ${textoColaboradores(lista.colaboradores)}`}</span>}
                {propio && lista.rol === 'colaborador' && <button type="button" className="boton boton-secundario" onClick={() => { if (window.confirm(`¿Salir de la lista «${lista.nombre}»?`)) intentar(() => quitarColaborador(lista, usuario.id)); }}>Salir de la lista</button>}
                {propio && !lista.principal && lista.rol !== 'colaborador' && <>
                    <button type="button" className="boton-icono-suelto" aria-label={`Colaboradores de ${lista.nombre}`} aria-expanded={gestionando === lista.id} title="Colaboradores" onClick={() => setGestionando(gestionando === lista.id ? null : lista.id)}><Icono nombre="personas" /></button>
                    <button type="button" className="boton-icono-suelto" aria-label={`Renombrar ${lista.nombre}`} title="Renombrar" onClick={() => setRenombrando(lista.id)}><Icono nombre="editar" /></button>
                    <button type="button" className="boton-icono-suelto" aria-label={`Borrar ${lista.nombre}`} title="Borrar lista" onClick={() => { if (window.confirm(`¿Borrar la lista «${lista.nombre}»? No se puede deshacer.`)) intentar(() => borrarLista(lista)); }}><Icono nombre="papelera" /></button>
                </>}
            </div>}
            {propio && gestionando === lista.id && lista.rol !== 'colaborador' && <Colaboradores lista={lista} />}
            {lista.descripcion && renombrando !== lista.id && <p className="perfil-lista-descripcion">{lista.descripcion}</p>}
            {lista.elementos.length ? <ul className="catalogo-lista">{lista.elementos.map((elemento) => <li key={elemento.clave} className="perfil-lista-elemento">
                <Tarjeta item={elemento} vista="milista" abrir={abrir} />
                {propio && <button type="button" className="quitar-de-lista" aria-label={`Quitar ${elemento.titulo} de ${lista.nombre}`} onClick={() => intentar(() => alternarEnLista(lista, elemento))}><Icono nombre="cerrar" /></button>}
            </li>)}</ul> : <p className="resenas-vacio">{propio ? 'Lista vacía. Añade títulos desde su ficha.' : 'Lista vacía.'}</p>}
        </section>)}
    </div>;
}

// Editar foto, banner (imagen o GIF), nombre y estado. Vista previa local antes de subir.
function EditarPerfil({ cerrar, alGuardar }) {
    const { usuario, actualizarPerfil } = useCuenta();
    const [avatar, setAvatar] = useState({ archivo: null, quitar: false, vista: usuario.avatar_url });
    const [banner, setBanner] = useState({ archivo: null, quitar: false, vista: usuario.banner_url });
    const [alto, setAlto] = useState(alturaBanner(usuario.banner_alto));
    const [estadoTexto, setEstadoTexto] = useState(usuario.estado ?? '');
    const [error, setError] = useState('');
    const [ocupado, setOcupado] = useState(false);
    const primero = useRef(null);

    useEffect(() => {
        primero.current?.focus();
        const tecla = (evento) => { if (evento.key === 'Escape') cerrar(); };
        document.addEventListener('keydown', tecla);
        return () => document.removeEventListener('keydown', tecla);
    }, []);
    useEffect(() => () => { [avatar.vista, banner.vista].forEach((url) => { if (url?.startsWith('blob:')) URL.revokeObjectURL(url); }); }, [avatar.vista, banner.vista]);

    const elegir = (fijar, maximo) => (evento) => {
        const archivo = evento.target.files?.[0];
        if (!archivo) return;
        if (archivo.size > maximo * 1024 * 1024) { setError(`La imagen pesa demasiado (máximo ${maximo} MB).`); return; }
        setError('');
        fijar({ archivo, quitar: false, vista: URL.createObjectURL(archivo) });
    };

    async function guardar(evento) {
        evento.preventDefault();
        const datos = new FormData();
        datos.set('name', evento.currentTarget.elements.name.value);
        datos.set('estado', estadoTexto);
        datos.set('banner_alto', String(alto));
        if (avatar.archivo) datos.set('avatar', avatar.archivo); else if (avatar.quitar) datos.set('quitar_avatar', '1');
        if (banner.archivo) datos.set('banner', banner.archivo); else if (banner.quitar) datos.set('quitar_banner', '1');
        setOcupado(true); setError('');
        try { await actualizarPerfil(datos); alGuardar(); } catch (fallo) { setError(fallo.message); } finally { setOcupado(false); }
    }

    const tipos = 'image/jpeg,image/png,image/webp,image/gif';
    return <div className="ventana-fondo" onMouseDown={(evento) => { if (evento.target === evento.currentTarget) cerrar(); }}>
        <section className="ventana-acceso ventana-perfil" role="dialog" aria-modal="true" aria-labelledby="titulo-editar-perfil">
            <button type="button" className="ventana-cerrar" onClick={cerrar} aria-label="Cerrar"><Icono nombre="cerrar" /></button>
            <h2 id="titulo-editar-perfil">Editar perfil</h2>
            <form onSubmit={guardar} className="acceso-formulario">
                <div className="editar-banner" style={{ height: `calc(var(--sp-8) * ${(alto * 5 / BANNER_ALTO.normal).toFixed(2)})` }}>
                    {banner.vista ? <img src={banner.vista} alt="Vista previa del banner" /> : <span className="editar-banner-vacio">Sin banner</span>}
                    <div className="editar-imagen-botones">
                        <label className="boton boton-secundario"><Icono nombre="camara" /> {banner.vista ? 'Cambiar banner' : 'Añadir banner'}<input type="file" accept={tipos} className="solo-lectores" onChange={elegir(setBanner, 10)} /></label>
                        {banner.vista && <button type="button" className="boton boton-secundario" onClick={() => setBanner({ archivo: null, quitar: true, vista: null })}>Quitar</button>}
                    </div>
                </div>
                <label className="editar-altura">Altura del banner <small>{alto <= 28 ? 'baja' : alto >= 50 ? 'alta' : 'media'}</small>
                    <input type="range" min={BANNER_ALTO.min} max={BANNER_ALTO.max} step="2" value={alto} onChange={(evento) => setAlto(Number(evento.target.value))} aria-valuetext={`${alto}% de la altura de la pantalla`} />
                </label>
                <div className="editar-avatar">
                    <Avatar usuario={{ name: usuario.name, avatar_url: avatar.vista }} className="perfil-avatar-grande" />
                    <div className="editar-imagen-botones">
                        <label className="boton boton-secundario"><Icono nombre="camara" /> {avatar.vista ? 'Cambiar foto' : 'Añadir foto'}<input type="file" accept={tipos} className="solo-lectores" onChange={elegir(setAvatar, 5)} /></label>
                        {avatar.vista && <button type="button" className="boton boton-secundario" onClick={() => setAvatar({ archivo: null, quitar: true, vista: null })}>Quitar</button>}
                    </div>
                </div>
                <p className="acceso-texto">Imagen o GIF animado: JPEG, PNG, WebP o GIF. Foto hasta 5 MB, banner hasta 10 MB.</p>
                <label>Nombre<input ref={primero} name="name" maxLength="255" defaultValue={usuario.name} required /></label>
                <label>Estado <small>{estadoTexto.length}/140</small><input name="estado" maxLength="140" value={estadoTexto} onChange={(evento) => setEstadoTexto(evento.target.value)} placeholder="¿Qué estás viendo?" /></label>
                {error && <p role="alert" className="catalogo-error">{error}</p>}
                <button className="boton boton-principal" disabled={ocupado}>{ocupado ? 'Guardando…' : 'Guardar cambios'}</button>
            </form>
        </section>
    </div>;
}

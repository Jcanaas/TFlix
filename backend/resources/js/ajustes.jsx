import React, { useEffect, useState } from 'react';
import { Icono } from './iconos.jsx';
import { Avatar, navegar, useCuenta } from './comunidad.jsx';
import { asistenteActivado, esAdminRol, etiquetaRol, guardarAsistenteActivado, guardarListasInicio, leerListasInicio, permisosSobre, urlPosterPequeno } from './almacen.js';

// Ajustes de la cuenta. «Inicio»: qué listas salen como filas bajo la portada. «Administración» (solo administradores): buscar usuarios,
// designar administradores (superadmin), eliminar cuentas y la película destacada (superadmin).
const almacen = (() => { try { return window.localStorage; } catch { return { getItem: () => null, setItem: () => {} }; } })();

// Interruptor del asistente flotante (solo con sesión iniciada, como el propio asistente).
function AjustesAsistente() {
    const [activo, setActivo] = useState(() => asistenteActivado(almacen));
    return <section className="ajustes-seccion" aria-labelledby="ajustes-asistente">
        <h3 id="ajustes-asistente">Asistente</h3>
        <p className="panel-nota">Un botón flotante para pedir recomendaciones, ver estrenos y seguir lo que hacen tus amigos. Se ve en toda la app.</p>
        <label className="asistente-interruptor"><input type="checkbox" checked={activo} onChange={(evento) => { setActivo(evento.target.checked); guardarAsistenteActivado(almacen, evento.target.checked); }} /> Mostrar el asistente</label>
    </section>;
}

function AjustesInicio({ usuario, listas }) {
    const [seleccion, setSeleccion] = useState(() => leerListasInicio(almacen, usuario.id));
    const marcadas = Array.isArray(seleccion) ? seleccion : listas.filter((l) => l.principal).map((l) => l.id);
    const alternar = (id) => {
        const ids = marcadas.includes(id) ? marcadas.filter((x) => x !== id) : [...marcadas, id];
        guardarListasInicio(almacen, usuario.id, ids);
        setSeleccion(ids);
    };
    return <section className="ajustes-seccion" aria-labelledby="ajustes-listas">
        <h3 id="ajustes-listas">Listas en el inicio</h3>
        <p className="panel-nota">Elige qué listas quieres ver como filas debajo de la portada. Una lista vacía no se muestra. Los cambios se aplican al momento y se guardan en este navegador.</p>
        <fieldset>
            <legend className="solo-lectores">Listas que se muestran en el inicio</legend>
            {listas.map((lista) => <label key={lista.id}>
                <input type="checkbox" checked={marcadas.includes(lista.id)} onChange={() => alternar(lista.id)} />
                <span>{lista.nombre}{lista.rol === 'colaborador' && <small> · de {lista.propietario.name}</small>}</span>
                <small>{lista.elementos.length} {lista.elementos.length === 1 ? 'título' : 'títulos'}</small>
            </label>)}
        </fieldset>
    </section>;
}

function AjustesAdministracion({ usuario }) {
    const { solicitar } = useCuenta();
    const [texto, setTexto] = useState('');
    const [usuarios, setUsuarios] = useState(null);
    const [error, setError] = useState('');
    const [destacada, setDestacada] = useState(undefined);   // undefined: cargando · null: automática · {id, titulo}
    const [version, setVersion] = useState(0);
    const [textoPeli, setTextoPeli] = useState('');
    const [peliculas, setPeliculas] = useState(null);
    const superadmin = usuario.rol === 'superadmin';

    useEffect(() => {
        const consulta = texto.trim();
        if (consulta.length < 2) { setUsuarios(null); return undefined; }
        const temporizador = setTimeout(() => {
            solicitar(`/admin/usuarios?q=${encodeURIComponent(consulta)}`).then((datos) => { setUsuarios(datos.usuarios); setError(''); }).catch((fallo) => { setUsuarios([]); setError(fallo.message); });
        }, 300);
        return () => clearTimeout(temporizador);
    }, [texto, version]);

    useEffect(() => {
        if (!superadmin) return;
        solicitar('/destacada').then(async (datos) => {
            if (!datos.destacada) { setDestacada(null); return; }
            const detalle = await fetch(`/catalogo/detalle/pelicula/${datos.destacada.id}`, { headers: { Accept: 'application/json' } }).then((r) => (r.ok ? r.json() : null)).catch(() => null);
            setDestacada({ id: datos.destacada.id, titulo: typeof detalle?.titulo === 'string' ? detalle.titulo : `Película ${datos.destacada.id}` });
        }).catch(() => setDestacada(null));
    }, [superadmin, version]);

    async function accion(fila, que) {
        setError('');
        if (que === 'eliminar' && !window.confirm(`¿Eliminar la cuenta de ${fila.name}? Se borran sus reseñas, comentarios y listas y no se puede deshacer.`)) return;
        try {
            if (que === 'eliminar') await solicitar(`/admin/usuarios/${fila.id}`, 'DELETE');
            else await solicitar(`/admin/usuarios/${fila.id}/admin`, que === 'hacer-admin' ? 'PUT' : 'DELETE');
            setVersion((v) => v + 1);
        } catch (fallo) { setError(fallo.message); }
    }
    // Buscador de películas para elegir la destacada (solo películas de TMDB).
    useEffect(() => {
        const consulta = textoPeli.trim();
        if (!superadmin || consulta.length < 2) { setPeliculas(null); return undefined; }
        const controlador = new AbortController();
        const temporizador = setTimeout(() => {
            fetch(`/catalogo/buscar?${new URLSearchParams({ consulta })}`, { headers: { Accept: 'application/json' }, signal: controlador.signal })
                .then((r) => (r.ok ? r.json() : Promise.reject(new Error('No se pudo buscar.'))))
                .then((datos) => setPeliculas((datos.resultados ?? []).filter((p) => p.tipo === 'pelicula' && p.catalogo !== 'anime').slice(0, 12)))
                .catch((fallo) => { if (fallo.name !== 'AbortError') { setPeliculas([]); setError(fallo.message); } });
        }, 300);
        return () => { clearTimeout(temporizador); controlador.abort(); };
    }, [textoPeli, superadmin]);
    async function destacar(pelicula) {
        setError('');
        try { await solicitar('/admin/destacada', 'PUT', { id: Number(pelicula.id) }); setDestacada({ id: pelicula.id, titulo: pelicula.titulo }); } catch (fallo) { setError(fallo.message); }
    }
    async function quitarDestacada() {
        try { await solicitar('/admin/destacada', 'DELETE'); setDestacada(null); } catch (fallo) { setError(fallo.message); }
    }

    return <>
        <section className="ajustes-seccion" aria-labelledby="ajustes-usuarios">
            <h3 id="ajustes-usuarios">Usuarios</h3>
            <p className="panel-nota">Busca por nombre o correo. {superadmin ? 'Como superadmin puedes designar administradores.' : 'Los administradores pueden eliminar cuentas de usuarios.'}</p>
            <label className="catalogo-busqueda"><Icono nombre="buscar" className="busqueda-icono" /><span className="solo-lectores">Buscar usuarios</span>
                <input type="search" placeholder="Nombre o correo (mínimo 2 letras)" value={texto} onChange={(evento) => setTexto(evento.target.value)} />
            </label>
            {error && <p role="alert" className="catalogo-error">{error}</p>}
            {usuarios && usuarios.length === 0 && !error && <p className="panel-nota">No hay nadie con ese nombre o correo.</p>}
            {usuarios?.length > 0 && <ul className="admin-usuarios">{usuarios.map((fila) => {
                const permisos = permisosSobre(usuario, fila);
                return <li key={fila.id}>
                    <Avatar usuario={fila} className="perfil-avatar-pequeno" />
                    <span className="admin-usuario-datos"><button type="button" className="enlace-perfil" onClick={() => navegar(`/perfil/${fila.id}`)}>{fila.name}</button><small>{fila.email}</small></span>
                    {etiquetaRol(fila.rol) && <span className="perfil-rol">{etiquetaRol(fila.rol)}</span>}
                    {permisos.cambiarRol && <button type="button" className="boton boton-secundario" onClick={() => accion(fila, fila.rol === 'admin' ? 'quitar-admin' : 'hacer-admin')}>{fila.rol === 'admin' ? 'Quitar administrador' : 'Hacer administrador'}</button>}
                    {permisos.eliminar && <button type="button" className="boton boton-peligro" onClick={() => accion(fila, 'eliminar')} aria-label={`Eliminar a ${fila.name}`}><Icono nombre="papelera" /> Eliminar</button>}
                </li>;
            })}</ul>}
            <p className="panel-nota">Restablecer contraseñas: próximamente (hará falta configurar un servicio de correo).</p>
        </section>
        {superadmin && <section className="ajustes-seccion" aria-labelledby="ajustes-destacada">
            <h3 id="ajustes-destacada">Película destacada del inicio</h3>
            <p className="panel-nota">{destacada === undefined ? 'Cargando…' : destacada ? <>Ahora mismo: <strong>{destacada.titulo}</strong>.</> : 'Ahora mismo es automática: la primera película popular con póster.'} Busca otra para cambiarla.</p>
            {destacada && <button type="button" className="boton boton-secundario" onClick={quitarDestacada}>Volver a la automática</button>}
            <label className="catalogo-busqueda"><Icono nombre="buscar" className="busqueda-icono" /><span className="solo-lectores">Buscar una película para destacarla</span>
                <input type="search" placeholder="Busca una película (mínimo 2 letras)" value={textoPeli} onChange={(evento) => setTextoPeli(evento.target.value)} />
            </label>
            {peliculas && peliculas.length === 0 && <p className="panel-nota">No hay películas con ese nombre.</p>}
            {peliculas?.length > 0 && <ul className="admin-usuarios">{peliculas.map((p) => {
                const poster = urlPosterPequeno(p.poster);
                const esta = String(destacada?.id) === String(p.id);
                return <li key={p.id}>
                    {poster ? <img className="admin-poster" src={poster} alt="" loading="lazy" /> : <span className="admin-poster admin-poster-vacio" aria-hidden="true" />}
                    <span className="admin-usuario-datos"><strong>{p.titulo}</strong><small>{p.fecha_estreno ? p.fecha_estreno.slice(0, 4) : 'Sin fecha'}</small></span>
                    <button type="button" className="boton boton-secundario" disabled={esta} aria-label={esta ? `${p.titulo} ya es la destacada` : `Destacar ${p.titulo} en el inicio`} onClick={() => destacar(p)}>{esta ? 'Destacada' : 'Destacar'}</button>
                </li>;
            })}</ul>}
        </section>}
    </>;
}

export default function Ajustes({ volver }) {
    const { usuario, cargando, listas, abrirAcceso } = useCuenta();
    const [pestana, setPestana] = useState('inicio');

    if (cargando) return <div className="ajustes" aria-busy="true"><div className="esqueleto social-esqueleto" aria-hidden="true" /></div>;
    if (!usuario) return <div className="ajustes">
        <header className="ajustes-cabecera"><h2>Ajustes</h2></header>
        <div className="social-vacio">
            <Icono nombre="ajustes" />
            <h3>Inicia sesión para ajustar TFlix</h3>
            <p>Tus ajustes van con tu cuenta.</p>
            <button type="button" className="boton boton-principal" onClick={() => abrirAcceso('inicio')}>Iniciar sesión</button>
        </div>
    </div>;

    const PESTANAS = [['inicio', 'Inicio'], ...(esAdminRol(usuario.rol) ? [['admin', 'Administración']] : [])];
    return <div className="ajustes">
        <header className="ajustes-cabecera">
            <button type="button" className="detalle-volver" onClick={volver}><Icono nombre="atras" /> Volver</button>
            <h2>Ajustes</h2>
        </header>
        <nav className="perfil-pestanas ajustes-pestanas" aria-label="Secciones de ajustes">
            {PESTANAS.map(([clave, nombre]) => <button key={clave} type="button" aria-pressed={pestana === clave} onClick={() => setPestana(clave)}>{nombre}</button>)}
        </nav>
        {pestana === 'inicio' && <AjustesInicio usuario={usuario} listas={listas} />}
        {pestana === 'inicio' && <AjustesAsistente />}
        {pestana === 'admin' && esAdminRol(usuario.rol) && <AjustesAdministracion usuario={usuario} />}
    </div>;
}

import React, { useEffect, useState } from 'react';
import { Icono } from './iconos.jsx';
import { Avatar, Estrellas, TextoResena, navegar, useCuenta } from './comunidad.jsx';
import { FILTROS_ACTIVIDAD, agruparActividad, filtrarActividad, rutaDeClave, tiempoRelativo, urlPosterPequeno } from './almacen.js';

// Directorio de todas las cuentas de TFlix: búsqueda por nombre, paginación y botón de seguir.
function Directorio() {
    const { usuario, solicitar } = useCuenta();
    const [texto, setTexto] = useState('');
    const [pagina, setPagina] = useState(1);
    const [datos, setDatos] = useState(null);   // { usuarios, total, paginas }
    const [error, setError] = useState('');
    const [ocupado, setOcupado] = useState(null);

    useEffect(() => { setPagina(1); }, [texto]);
    useEffect(() => {
        let vigente = true;
        setError('');
        const temporizador = setTimeout(() => {
            solicitar(`/directorio?pagina=${pagina}${texto.trim() ? `&q=${encodeURIComponent(texto.trim())}` : ''}`)
                .then((respuesta) => { if (vigente) setDatos(respuesta); })
                .catch((fallo) => { if (vigente) setError(fallo.message); });
        }, texto ? 300 : 0);
        return () => { vigente = false; clearTimeout(temporizador); };
    }, [texto, pagina, usuario?.id]);

    async function alternarSeguir(persona) {
        setOcupado(persona.id);
        try {
            await solicitar(`/usuarios/${persona.id}/seguir`, persona.siguiendo ? 'DELETE' : 'PUT');
            setDatos((actual) => ({ ...actual, usuarios: actual.usuarios.map((u) => (u.id === persona.id ? { ...u, siguiendo: !u.siguiendo } : u)) }));
        } catch (fallo) { setError(fallo.message); } finally { setOcupado(null); }
    }

    return <section className="directorio" aria-label="Todas las personas de TFlix">
        <form className="directorio-buscar" role="search" onSubmit={(evento) => evento.preventDefault()}>
            <label htmlFor="directorio-consulta" className="solo-lectores">Buscar personas por nombre</label>
            <Icono nombre="buscar" />
            <input id="directorio-consulta" type="search" placeholder="Buscar personas por nombre" value={texto} maxLength={60} onChange={(evento) => setTexto(evento.target.value)} />
        </form>
        <p role="status" className="social-subtitulo">{datos ? (datos.total === 0 ? 'No hay nadie con ese nombre.' : `${datos.total} ${datos.total === 1 ? 'persona' : 'personas'} en TFlix.`) : 'Cargando personas…'}</p>
        {error && <p className="catalogo-error" role="alert">{error}</p>}
        {datos && datos.usuarios.length > 0 && <ul className="directorio-lista">{datos.usuarios.map((persona) => <li key={persona.id}>
            <button type="button" className="directorio-persona" onClick={() => navegar(`/perfil/${persona.id}`)} aria-label={`Perfil de ${persona.name}`}>
                <Avatar usuario={persona} />
                <span><strong>{persona.name}</strong>{persona.estado && <small>{persona.estado}</small>}</span>
            </button>
            {persona.es_yo
                ? <span className="directorio-yo">Tú</span>
                : <button type="button" className={`boton ${persona.siguiendo ? 'boton-secundario' : 'boton-principal'}`} aria-pressed={persona.siguiendo} disabled={ocupado === persona.id} onClick={() => alternarSeguir(persona)}>{persona.siguiendo ? 'Siguiendo' : 'Seguir'}</button>}
        </li>)}</ul>}
        {datos && datos.paginas > 1 && <nav className="directorio-paginas" aria-label="Páginas">
            <button type="button" className="boton boton-secundario" disabled={pagina <= 1} onClick={() => setPagina(pagina - 1)}>Anterior</button>
            <span>Página {datos.pagina} de {datos.paginas}</span>
            <button type="button" className="boton boton-secundario" disabled={pagina >= datos.paginas} onClick={() => setPagina(pagina + 1)}>Siguiente</button>
        </nav>}
    </section>;
}

// Pestaña «Social»: lo que han hecho tus amigos (reseñas y títulos que guardan en sus listas), agrupado por días, y la lista de tus amigos.
// Amigos = personas que te siguen y a las que sigues.
export default function Social({ abrir }) {
    const { usuario, cargando, solicitar, abrirAcceso } = useCuenta();
    const [datos, setDatos] = useState(null);   // { actividad, amigos }
    const [error, setError] = useState('');
    const [filtro, setFiltro] = useState('todo');
    const [intento, setIntento] = useState(0);
    const [vista, setVista] = useState('actividad');   // actividad | personas

    useEffect(() => {
        if (!usuario) { setDatos(null); return undefined; }
        let vigente = true;
        setError('');
        Promise.all([solicitar('/actividad'), solicitar('/amigos')])
            .then(([actividad, amigos]) => { if (vigente) setDatos({ actividad: actividad.actividad, amigos: amigos.amigos }); })
            .catch((fallo) => { if (vigente) setError(fallo.message); });
        return () => { vigente = false; };
    }, [usuario?.id, intento]);

    if (cargando) return <div className="social" aria-busy="true"><p role="status" className="solo-lectores">Cargando…</p><div className="esqueleto social-esqueleto" aria-hidden="true" /></div>;

    if (!usuario) return <div className="social">
        <header className="social-cabecera"><h2>Social</h2></header>
        <div className="social-vacio">
            <Icono nombre="personas" />
            <h3>Mira qué ven tus amigos</h3>
            <p>Inicia sesión para ver sus reseñas, lo que guardan en sus listas y descubrir qué ver juntos.</p>
            <button type="button" className="boton boton-principal" onClick={() => abrirAcceso('inicio')}>Iniciar sesión</button>
        </div>
    </div>;

    const abrirTitulo = (suceso) => {
        const [, tipo, id] = suceso.clave.match(/^(?:tmdb|anime)-(pelicula|serie)-(.+)$/) ?? [];
        if (abrir && id) abrir({ id, tipo, catalogo: suceso.clave.startsWith('anime') ? 'anime' : 'tmdb', titulo: suceso.titulo ?? 'un título' });
        else navegar(rutaDeClave(suceso.clave));
    };
    const grupos = datos ? agruparActividad(filtrarActividad(datos.actividad, filtro)) : [];
    const sinAmigos = datos && datos.amigos.length === 0;

    return <div className="social">
        <header className="social-cabecera">
            <div>
                <h2>Social</h2>
                <p className="social-subtitulo">{vista === 'personas' ? 'Todas las personas que usan TFlix.' : 'Lo último de tus amigos en TFlix.'}</p>
            </div>
            <div className="catalogo-controles catalogo-tipos" role="group" aria-label="Sección de Social">
                <button type="button" aria-pressed={vista === 'actividad'} onClick={() => setVista('actividad')}>Actividad</button>
                <button type="button" aria-pressed={vista === 'personas'} onClick={() => setVista('personas')}>Personas</button>
            </div>
        </header>
        {vista === 'personas' && <Directorio />}
        {vista === 'actividad' && <div className="catalogo-controles catalogo-tipos" role="group" aria-label="Tipo de actividad">
            {FILTROS_ACTIVIDAD.map(([clave, nombre]) => <button key={clave} type="button" aria-pressed={filtro === clave} onClick={() => setFiltro(clave)}>{nombre}</button>)}
        </div>}

        {vista === 'actividad' && error && <div className="social-vacio" role="alert"><p className="catalogo-error">{error}</p><button type="button" className="boton boton-secundario" onClick={() => setIntento(intento + 1)}>Volver a intentar</button></div>}
        {vista === 'actividad' && !error && !datos && <div className="esqueleto social-esqueleto" aria-hidden="true"><p role="status" className="solo-lectores">Cargando la actividad…</p></div>}

        {vista === 'actividad' && datos && <div className="social-contenido">
            <div className="social-feed">
                {sinAmigos && <div className="social-vacio">
                    <Icono nombre="personas" />
                    <h3>Aquí verás a tus amigos</h3>
                    <p>Sigue a alguien y, cuando te siga de vuelta, sois amigos: sus reseñas y listas aparecerán en esta pestaña.</p>
                    <button type="button" className="boton boton-principal" onClick={() => navegar(`/perfil/${usuario.id}`)}>Buscar personas en mi perfil</button>
                </div>}
                {!sinAmigos && grupos.length === 0 && <div className="social-vacio">
                    <Icono nombre="lista" />
                    <h3>{filtro === 'todo' ? 'Todo tranquilo por ahora' : 'Nada de este tipo todavía'}</h3>
                    <p>{filtro === 'todo' ? 'Tus amigos aún no han reseñado ni guardado nada. Cuando lo hagan, saldrá aquí.' : 'Prueba con otro filtro.'}</p>
                </div>}
                {grupos.map((grupo) => <section key={grupo.titulo} className="social-grupo" aria-label={grupo.titulo}>
                    <h3>{grupo.titulo}</h3>
                    <ul>{grupo.items.map((suceso, indice) => {
                        const poster = urlPosterPequeno(suceso.poster);
                        const titulo = suceso.titulo ?? 'un título';
                        return <li key={`${suceso.tipo}-${suceso.clave}-${suceso.usuario.id}-${indice}`} className="social-tarjeta">
                            <button type="button" className="social-poster" onClick={() => abrirTitulo(suceso)} aria-label={`Ver ${titulo}`} disabled={!rutaDeClave(suceso.clave)}>
                                {poster ? <img src={poster} alt="" loading="lazy" /> : <span aria-hidden="true">{titulo}</span>}
                            </button>
                            <div className="social-cuerpo">
                                <p className="social-quien">
                                    <button type="button" className="perfil-boton" onClick={() => navegar(`/perfil/${suceso.usuario.id}`)} aria-label={`Perfil de ${suceso.usuario.name}`}><Avatar usuario={suceso.usuario} className="perfil-avatar-pequeno" /></button>
                                    <span>
                                        <button type="button" className="enlace-perfil" onClick={() => navegar(`/perfil/${suceso.usuario.id}`)}>{suceso.usuario.name}</button>
                                        {suceso.tipo === 'resena' ? ' ha reseñado' : ' ha guardado'}
                                    </span>
                                    <time className="social-hace" dateTime={suceso.fecha}>{tiempoRelativo(suceso.fecha)}</time>
                                </p>
                                <button type="button" className="social-titulo" onClick={() => abrirTitulo(suceso)} disabled={!rutaDeClave(suceso.clave)}>{titulo}</button>
                                {suceso.tipo === 'resena'
                                    ? <><Estrellas valor={suceso.puntuacion} />{suceso.texto && <TextoResena texto={suceso.texto} spoiler={suceso.spoiler} clase="social-texto" />}</>
                                    : <p className="social-lista"><Icono nombre="lista" /> en «{suceso.lista}»</p>}
                            </div>
                        </li>;
                    })}</ul>
                </section>)}
            </div>

            <aside className="social-amigos" aria-label="Tus amigos">
                <h3>Tus amigos <span>{datos.amigos.length}</span></h3>
                {datos.amigos.length > 0 && <ul>{datos.amigos.map((amigo) => <li key={amigo.id}>
                    <button type="button" onClick={() => navegar(`/perfil/${amigo.id}`)}><Avatar usuario={amigo} className="perfil-avatar-pequeno" /><span>{amigo.name}</span></button>
                </li>)}</ul>}
                <button type="button" className="boton boton-secundario" onClick={() => navegar(`/perfil/${usuario.id}`)}><Icono nombre="buscar" /> Buscar personas</button>
            </aside>
        </div>}
    </div>;
}

import React, { useEffect, useState } from 'react';
import { Icono } from './iconos.jsx';
import { Avatar, Estrellas, TextoResena, navegar, useCuenta } from './comunidad.jsx';
import { FILTROS_ACTIVIDAD, agruparActividad, filtrarActividad, rutaDeClave, tiempoRelativo, urlPosterPequeno } from './almacen.js';

// Pestaña «Social»: lo que han hecho tus amigos (reseñas y títulos que guardan en sus listas), agrupado por días, y la lista de tus amigos.
// Amigos = personas que te siguen y a las que sigues.
export default function Social({ abrir }) {
    const { usuario, cargando, solicitar, abrirAcceso } = useCuenta();
    const [datos, setDatos] = useState(null);   // { actividad, amigos }
    const [error, setError] = useState('');
    const [filtro, setFiltro] = useState('todo');
    const [intento, setIntento] = useState(0);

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
                <p className="social-subtitulo">Lo último de tus amigos en TFlix.</p>
            </div>
            <div className="catalogo-controles catalogo-tipos" role="group" aria-label="Tipo de actividad">
                {FILTROS_ACTIVIDAD.map(([clave, nombre]) => <button key={clave} type="button" aria-pressed={filtro === clave} onClick={() => setFiltro(clave)}>{nombre}</button>)}
            </div>
        </header>

        {error && <div className="social-vacio" role="alert"><p className="catalogo-error">{error}</p><button type="button" className="boton boton-secundario" onClick={() => setIntento(intento + 1)}>Volver a intentar</button></div>}
        {!error && !datos && <div className="esqueleto social-esqueleto" aria-hidden="true"><p role="status" className="solo-lectores">Cargando la actividad…</p></div>}

        {datos && <div className="social-contenido">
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

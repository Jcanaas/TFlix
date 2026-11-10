import React, { useEffect, useRef, useState } from 'react';

const rutaPelicula = (id) => encodeURIComponent(String(id).trim());

export default function Comunidad() {
    const token = useRef('');
    const [usuario, setUsuario] = useState(null);
    const [iniciando, setIniciando] = useState(true);
    const [ocupado, setOcupado] = useState(false);
    const [mensaje, setMensaje] = useState('');
    const [error, setError] = useState('');
    const [modo, setModo] = useState('inicio');
    const [id, setId] = useState('');
    const [idConsultado, setIdConsultado] = useState('');
    const [resenas, setResenas] = useState([]);
    const [favoritos, setFavoritos] = useState([]);

    async function solicitar(ruta, metodo = 'GET', datos) {
        let respuesta;
        try {
            respuesta = await fetch(`/comunidad${ruta}`, {
                method: metodo,
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token.current, ...(datos ? { 'Content-Type': 'application/json' } : {}) },
                ...(datos ? { body: JSON.stringify(datos) } : {}),
            });
        } catch {
            throw new Error('No se pudo conectar. Comprueba tu conexión e inténtalo de nuevo.');
        }
        const contenido = await respuesta.json().catch(() => ({}));
        if (!respuesta.ok) {
            if (respuesta.status === 401) throw new Error('Inicia sesión para realizar esta acción.');
            if (respuesta.status === 419) throw new Error('La sesión ha caducado. Recarga la página e inténtalo de nuevo.');
            if (respuesta.status === 429) throw new Error('Demasiados intentos. Espera un momento y vuelve a intentarlo.');
            if (respuesta.status === 422 && contenido.errors) {
                const campos = contenido.errors;
                if (campos.email) throw new Error('Comprueba el correo electrónico; puede que ya esté registrado.');
                if (campos.password) throw new Error('Comprueba la contraseña: debe tener al menos 8 caracteres y coincidir con la confirmación.');
                throw new Error('Revisa los campos indicados e inténtalo de nuevo.');
            }
            throw new Error(respuesta.status === 422 && contenido.message === 'Credenciales incorrectas.' ? contenido.message : 'No se pudo completar la acción. Inténtalo de nuevo.');
        }
        return contenido;
    }

    async function renovarToken() {
        token.current = (await solicitar('/csrf')).csrf_token;
    }

    async function cargarFavoritos() {
        setFavoritos((await solicitar('/favoritos')).favoritos);
    }

    useEffect(() => {
        async function iniciar() {
            try {
                await renovarToken();
                const actual = (await solicitar('/usuario')).usuario;
                setUsuario(actual);
                if (actual) await cargarFavoritos();
            } catch (fallo) {
                setError(fallo.message);
            } finally {
                setIniciando(false);
            }
        }
        iniciar();
    }, []);

    async function ejecutar(accion) {
        setError('');
        setMensaje('');
        setOcupado(true);
        try { await accion(); } catch (fallo) { setError(fallo.message); } finally { setOcupado(false); }
    }

    function autenticar(evento) {
        evento.preventDefault();
        const formulario = evento.currentTarget;
        const datos = Object.fromEntries(new FormData(formulario));
        ejecutar(async () => {
            const respuesta = await solicitar(modo === 'registro' ? '/registro' : '/inicio', 'POST', datos);
            setUsuario(respuesta.usuario);
            formulario.reset();
            setMensaje('Has iniciado sesión.');
            await cargarFavoritos();
        });
    }

    function cerrarSesion() {
        ejecutar(async () => {
            await solicitar('/cierre', 'POST');
            setUsuario(null);
            setFavoritos([]);
            setMensaje('Has cerrado sesión.');
            await renovarToken();
        });
    }

    async function cargarResenas(pelicula) {
        const resultado = await solicitar(`/peliculas/${rutaPelicula(pelicula)}/resenas`);
        setResenas(resultado.resenas);
        setIdConsultado(pelicula);
    }

    function consultar(evento) {
        evento.preventDefault();
        ejecutar(() => cargarResenas(id.trim()));
    }

    function publicar(evento) {
        evento.preventDefault();
        const formulario = evento.currentTarget;
        const datos = Object.fromEntries(new FormData(formulario));
        ejecutar(async () => {
            await solicitar(`/peliculas/${rutaPelicula(id)}/resena`, 'PUT', datos);
            formulario.reset();
            await cargarResenas(id.trim());
            setMensaje('Reseña guardada.');
        });
    }

    function eliminarResena() {
        ejecutar(async () => {
            await solicitar(`/peliculas/${rutaPelicula(id)}/resena`, 'DELETE');
            await cargarResenas(id.trim());
            setMensaje('Reseña eliminada.');
        });
    }

    function guardarFavorito(evento) {
        evento.preventDefault();
        const formulario = evento.currentTarget;
        const datos = Object.fromEntries(new FormData(formulario));
        ejecutar(async () => {
            await solicitar(`/favoritos/${rutaPelicula(id)}`, 'PUT', datos);
            formulario.reset();
            await cargarFavoritos();
            setMensaje('Favorito guardado.');
        });
    }

    function eliminarFavorito(pelicula) {
        ejecutar(async () => {
            await solicitar(`/favoritos/${rutaPelicula(pelicula)}`, 'DELETE');
            await cargarFavoritos();
            setMensaje('Favorito eliminado.');
        });
    }

    return <div className="comunidad">
        <p>Introduce el identificador y el título de una película para compartir reseñas y guardar favoritos.</p>
        {error && <p className="comunidad-error" role="alert">{error}</p>}
        <p className="comunidad-estado" role="status">{mensaje}</p>
        {iniciando ? <p>Cargando comunidad…</p> : <>
            {usuario ? <div className="comunidad-panel"><p>Has iniciado sesión como <strong>{usuario.name}</strong>.</p><button type="button" onClick={cerrarSesion} disabled={ocupado}>Cerrar sesión</button></div> :
                <div className="comunidad-panel">
                    <h3>{modo === 'inicio' ? 'Iniciar sesión' : 'Crear cuenta'}</h3>
                    <form onSubmit={autenticar} className="comunidad-formulario">
                        {modo === 'registro' && <label>Nombre<input name="name" autoComplete="name" maxLength="255" required /></label>}
                        <label>Correo electrónico<input name="email" type="email" autoComplete="email" maxLength="255" required /></label>
                        <label>Contraseña<input name="password" type="password" autoComplete={modo === 'registro' ? 'new-password' : 'current-password'} minLength={modo === 'registro' ? 8 : undefined} required /></label>
                        {modo === 'registro' && <label>Repite la contraseña<input name="password_confirmation" type="password" autoComplete="new-password" minLength="8" required /></label>}
                        <button disabled={ocupado}>{modo === 'inicio' ? 'Entrar' : 'Registrarme'}</button>
                    </form>
                    <button type="button" className="comunidad-secundario" disabled={ocupado} onClick={() => { setModo(modo === 'inicio' ? 'registro' : 'inicio'); setError(''); }}>{modo === 'inicio' ? 'Crear una cuenta' : 'Ya tengo cuenta'}</button>
                </div>}
            <div className="comunidad-panel">
                <h3>Reseñas de una película</h3>
                <form onSubmit={consultar} className="comunidad-formulario">
                    <label>Identificador de película<input value={id} onChange={(evento) => { setId(evento.target.value); setIdConsultado(''); setResenas([]); }} maxLength="100" pattern="[A-Za-z0-9_.-]+" title="Usa letras, números, puntos, guiones o guiones bajos." disabled={ocupado} required /></label>
                    <p>Usa letras, números, puntos, guiones o guiones bajos.</p>
                    <button disabled={ocupado || !id.trim()}>Ver reseñas</button>
                </form>
                {idConsultado && <div><h3>Reseñas para {idConsultado}</h3>{resenas.length ? <ul className="comunidad-lista">{resenas.map((resena) => <li key={resena.id}><strong>{resena.titulo}</strong><p>{resena.usuario_nombre} · {resena.puntuacion}/5</p><p>{resena.texto}</p></li>)}</ul> : <p>Todavía no hay reseñas para este identificador.</p>}</div>}
                {usuario && <>
                    <form onSubmit={publicar} className="comunidad-formulario">
                        <h3>Publicar o actualizar mi reseña</h3>
                        <label>Título de la película<input name="titulo" maxLength="255" required /></label>
                        <label>Puntuación<select name="puntuacion" defaultValue="5"><option value="1">1 de 5</option><option value="2">2 de 5</option><option value="3">3 de 5</option><option value="4">4 de 5</option><option value="5">5 de 5</option></select></label>
                        <label>Tu reseña<textarea name="texto" maxLength="5000" required /></label>
                        <button disabled={ocupado || !id.trim()}>Guardar reseña</button>
                        <button type="button" className="comunidad-secundario" disabled={ocupado || !id.trim()} onClick={eliminarResena}>Eliminar mi reseña</button>
                    </form>
                    <form onSubmit={guardarFavorito} className="comunidad-formulario">
                        <h3>Guardar película en favoritos</h3>
                        <label>Título de la película<input name="titulo" maxLength="255" required /></label>
                        <button disabled={ocupado || !id.trim()}>Guardar favorito</button>
                    </form>
                </>}
                {!usuario && <p>Inicia sesión para publicar reseñas y guardar favoritos.</p>}
            </div>
            {usuario && <div className="comunidad-panel"><h3>Mis favoritos</h3>{favoritos.length ? <ul className="comunidad-lista">{favoritos.map((favorito) => <li key={favorito.id}><strong>{favorito.titulo}</strong><p>Identificador: {favorito.pelicula_id}</p><button type="button" className="comunidad-secundario" disabled={ocupado} onClick={() => eliminarFavorito(favorito.pelicula_id)}>Eliminar favorito <span className="solo-lectores">{favorito.titulo}</span></button></li>)}</ul> : <p>Aún no tienes favoritos.</p>}</div>}
        </>}
    </div>;
}

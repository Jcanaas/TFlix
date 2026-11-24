import React, { useEffect, useState } from 'react';
import { Icono } from './iconos.jsx';
import { urlFoto } from './almacen.js';

// Ficha de una persona del cine (/persona/ID): reparto o dirección, con su filmografía. Se distingue de los perfiles de usuario
// por la foto redonda y la insignia de su oficio; su pestaña «Recomienda» enseña las películas que recomienda.
const fechaLarga = (iso) => { const f = new Date(`${iso}T12:00:00`); return Number.isNaN(f.getTime()) ? iso : f.toLocaleDateString('es-ES', { day: 'numeric', month: 'long', year: 'numeric' }); };
const OFICIO = { reparto: 'Reparto', direccion: 'Dirección' };

export function FotoPersona({ persona, className = '' }) {
    const foto = urlFoto(persona.foto);
    return foto
        ? <img className={`foto-persona ${className}`} src={foto} alt="" loading="lazy" />
        : <span className={`foto-persona foto-persona-vacia ${className}`} aria-hidden="true"><Icono nombre="perfil" /></span>;
}

export default function Persona({ id, abrir, Tarjeta, ir }) {
    const [estado, setEstado] = useState({ cargando: true });
    const [pestana, setPestana] = useState(null);
    const [intento, setIntento] = useState(0);

    useEffect(() => {
        const controlador = new AbortController();
        setEstado({ cargando: true }); setPestana(null);
        window.scrollTo({ top: 0 });
        fetch(`/catalogo/persona/${encodeURIComponent(id)}`, { headers: { Accept: 'application/json' }, signal: controlador.signal })
            .then(async (respuesta) => {
                const datos = await respuesta.json().catch(() => null);
                if (!respuesta.ok) throw new Error(datos?.error || 'No se pudo cargar la ficha.');
                if (!datos || typeof datos.nombre !== 'string' || !Array.isArray(datos.actuacion) || !Array.isArray(datos.direccion)) throw new Error('La respuesta de la ficha no es válida.');
                setEstado({ datos });
                setPestana(datos.rol === 'direccion' && datos.direccion.length ? 'direccion' : datos.actuacion.length ? 'actuacion' : 'direccion');
            })
            .catch((error) => { if (error.name !== 'AbortError') setEstado({ error: error instanceof TypeError ? 'No se pudo conectar con el catálogo.' : error.message }); });
        return () => controlador.abort();
    }, [id, intento]);

    if (estado.cargando) return <div className="persona-pagina" aria-busy="true"><p role="status" className="solo-lectores">Cargando ficha…</p><div className="esqueleto ventana-esqueleto" aria-hidden="true" /></div>;
    if (estado.error) return <div className="persona-pagina estado-vacio"><p role="alert" className="catalogo-error">{estado.error}</p><button type="button" onClick={() => setIntento(intento + 1)}>Volver a intentar</button></div>;

    const { datos } = estado;
    const recomienda = datos.recomendaciones?.peliculas?.length ? datos.recomendaciones : null;
    const secciones = [['actuacion', 'Ha actuado en', datos.actuacion], ['direccion', 'Ha dirigido', datos.direccion], ['recomienda', 'Recomienda', recomienda?.peliculas ?? []]].filter(([, , lista]) => lista.length);
    const lista = pestana === 'recomienda' ? recomienda.peliculas : pestana === 'direccion' ? datos.direccion : datos.actuacion;
    return <div className="persona-pagina">
        <button type="button" className="detalle-volver" onClick={ir.volver}><Icono nombre="atras" /> Volver</button>
        <section className="persona-ficha" aria-label={`Ficha de ${datos.nombre}`}>
            <FotoPersona persona={datos} className="foto-persona-grande" />
            <div className="persona-datos">
                <p className="persona-oficio">{OFICIO[datos.rol] ?? 'Reparto'}</p>
                <h1>{datos.nombre}</h1>
                <p className="meta">{[datos.nacimiento && `Nació el ${fechaLarga(datos.nacimiento)}`, datos.lugar_nacimiento].filter(Boolean).join(' · ')}</p>
                {datos.biografia && <p className="persona-biografia">{datos.biografia}</p>}
            </div>
        </section>
        {secciones.length > 1 && <nav className="perfil-pestanas persona-pestanas" aria-label="Filmografía">
            {secciones.map(([clave, nombre, items]) => <button key={clave} type="button" aria-pressed={pestana === clave} onClick={() => setPestana(clave)}>{nombre} <span>{items.length}</span></button>)}
        </nav>}
        {secciones.length === 1 && <h2 className="persona-titulo">{secciones[0][1]} <span>{secciones[0][2].length}</span></h2>}
        {lista.length ? <ul className="catalogo-lista">{lista.map((titulo) => <li key={`${titulo.tipo}-${titulo.id}`}>
            <Tarjeta item={titulo} vista="inicio" abrir={abrir} />
            {titulo.personaje && <p className="credito-personaje">como {titulo.personaje}</p>}
        </li>)}</ul> : <p className="resenas-vacio">TMDB no tiene títulos para esta persona.</p>}
    </div>;
}

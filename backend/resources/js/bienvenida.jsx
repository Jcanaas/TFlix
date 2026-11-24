import React, { useEffect, useRef, useState } from 'react';
import { Icono } from './iconos.jsx';

const pasos = [
    ['reproducir', 'Te damos la bienvenida', 'TFlix te ayuda a encontrar películas y series, elegir una fuente y empezar a ver sin descargar el vídeo entero.'],
    ['buscar', 'Encuentra qué ver', 'Escribe el nombre de una película o serie en el buscador. En las series puedes elegir la temporada y el episodio.'],
    ['info', 'Elige una fuente', 'Una fuente es una opción para reproducir el mismo título. Puedes elegir el idioma o probar otra si tarda en arrancar. Usa solo contenido que tengas autorización para reproducir.'],
];

export default function Bienvenida({ cerrar }) {
    const [paso, setPaso] = useState(0);
    const [noVolver, setNoVolver] = useState(true);
    const ventana = useRef(null);
    const pasoRef = useRef(null);
    useEffect(() => {
        const dialogo = ventana.current;
        dialogo.showModal();
        return () => dialogo.close();
    }, []);
    useEffect(() => { pasoRef.current?.focus(); }, [paso]);

    const [icono, titulo, texto] = pasos[paso];
    const ultimo = paso === pasos.length - 1;
    return <dialog ref={ventana} className="bienvenida" aria-labelledby="bienvenida-titulo" aria-describedby="bienvenida-texto" onCancel={(evento) => { evento.preventDefault(); cerrar(noVolver); }}>
        <div className="bienvenida-contenido">
            <div className="bienvenida-encabezado"><span className="marca" aria-label="TFlix">TFLIX</span><span className="bienvenida-paso">Paso {paso + 1} de {pasos.length}</span></div>
            <span className="bienvenida-icono" aria-hidden="true"><Icono nombre={icono} /></span>
            <h2 id="bienvenida-titulo" ref={pasoRef} tabIndex={-1}>{titulo}</h2>
            <p id="bienvenida-texto">{texto}</p>
            <label className="bienvenida-recordar"><input type="checkbox" checked={noVolver} onChange={(evento) => setNoVolver(evento.target.checked)} /> No volver a mostrar</label>
            <div className="bienvenida-acciones">
                <button type="button" className="boton boton-secundario" onClick={() => cerrar(noVolver)}>Saltar guía</button>
                <div>
                    {paso > 0 && <button type="button" className="boton boton-secundario" onClick={() => setPaso(paso - 1)}>Atrás</button>}
                    <button type="button" className="boton boton-principal" onClick={() => ultimo ? cerrar(noVolver) : setPaso(paso + 1)}>{ultimo ? 'Empezar' : 'Siguiente'}</button>
                </div>
            </div>
        </div>
    </dialog>;
}

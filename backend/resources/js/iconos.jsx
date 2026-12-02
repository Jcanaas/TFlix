import React from 'react';

// Iconos de la interfaz: trazos de 24×24 que heredan el color del texto (currentColor), para que encajen con los tokens del diseño
// en vez de los emojis del sistema, que cambian de aspecto en cada equipo.
const TRAZOS = {
    chat: <path d="M4 5.5h16v10.5H9.5L5 20v-4H4z" />,
    musica: <><path d="M9 18V5l11-2v13" /><circle cx="6.5" cy="18" r="2.5" /><circle cx="17.5" cy="16" r="2.5" /></>,
    reproducir: <path d="M7 4.5v15l12.5-7.5z" fill="currentColor" stroke="none" />,
    pausa: <><rect x="6" y="4.5" width="4" height="15" rx="1" fill="currentColor" stroke="none" /><rect x="14" y="4.5" width="4" height="15" rx="1" fill="currentColor" stroke="none" /></>,
    siguiente: <><path d="M5 5v14l10-7z" fill="currentColor" stroke="none" /><path d="M18.5 5v14" /></>,
    subtitulos: <><rect x="2.5" y="5" width="19" height="14" rx="2.5" /><path d="M10.5 10.2a2.3 2.3 0 1 0 0 3.6M18 10.2a2.3 2.3 0 1 0 0 3.6" /></>,
    volumen: <><path d="M4 9.5v5h3.5L12 18.5v-13L7.5 9.5z" fill="currentColor" /><path d="M15.5 9a4 4 0 0 1 0 6M18 6.5a7.5 7.5 0 0 1 0 11" /></>,
    silencio: <><path d="M4 9.5v5h3.5L12 18.5v-13L7.5 9.5z" fill="currentColor" /><path d="M16 9.5l5 5M21 9.5l-5 5" /></>,
    pantalla: <path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5" />,
    salirPantalla: <path d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5" />,
    info: <><circle cx="12" cy="12" r="9" /><path d="M12 11v5.5M12 7.5v.5" /></>,
    cerrar: <path d="M6 6l12 12M18 6L6 18" />,
    check: <path d="M5 12.5l4.5 4.5L19 7.5" />,
    mas: <path d="M12 5v14M5 12h14" />,
    buscar: <><circle cx="10.5" cy="10.5" r="6" /><path d="M15 15l5 5" /></>,
    atras: <path d="M15 5l-7 7 7 7" />,
    estrella: <path d="M12 3.8l2.5 5.2 5.7.8-4.1 4 1 5.6-5.1-2.7-5.1 2.7 1-5.6-4.1-4 5.7-.8z" />,
    perfil: <><circle cx="12" cy="8.5" r="3.8" /><path d="M4.5 20a7.5 7.5 0 0 1 15 0" /></>,
    salir: <><path d="M14 4h4.5A1.5 1.5 0 0 1 20 5.5v13a1.5 1.5 0 0 1-1.5 1.5H14" /><path d="M10 8l-4 4 4 4M6 12h10" /></>,
    filtro: <path d="M4 6h16M7 12h10M10 18h4" />,
    ojo: <><path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12z" /><circle cx="12" cy="12" r="3" /></>,
    lista: <path d="M4 6h11M4 12h11M4 18h7M18 15v6M15 18h6" />,
    editar: <path d="M4 20h4L19 9l-4-4L4 16zM13.5 6.5l4 4" />,
    papelera: <path d="M4 7h16M9 7V4.5h6V7M6.5 7l1 13h9l1-13M10 11v5M14 11v5" />,
    camara: <><path d="M3.5 8.5A1.5 1.5 0 0 1 5 7h2.5L9 5h6l1.5 2H19a1.5 1.5 0 0 1 1.5 1.5v9A1.5 1.5 0 0 1 19 19H5a1.5 1.5 0 0 1-1.5-1.5z" /><circle cx="12" cy="13" r="3.5" /></>,
    corazon: <path d="M12 20.5S3.5 15.3 3.5 9.2A4.7 4.7 0 0 1 12 6.6a4.7 4.7 0 0 1 8.5 2.6C20.5 15.3 12 20.5 12 20.5z" />,
    enviar: <path d="M21 4L3 11l7 3 3 7zM10 14l11-10" />,
    ajustes: <><circle cx="12" cy="12" r="3" /><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z" /></>,
    campana: <path d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 2h-15zM10 20.5a2 2 0 0 0 4 0" />,
    personas: <><circle cx="9" cy="8.5" r="3.3" /><path d="M2.5 19.5a6.5 6.5 0 0 1 13 0M16 5.4a3.3 3.3 0 0 1 0 6.3M18.5 14a6.5 6.5 0 0 1 3 5.5" /></>,
};

export function Icono({ nombre, relleno = false, className = '', titulo }) {
    const trazo = TRAZOS[nombre];
    if (!trazo) return null;
    return <svg className={`icono icono-${nombre}${className ? ` ${className}` : ''}`} viewBox="0 0 24 24" fill={relleno ? 'currentColor' : 'none'} stroke="currentColor"
        strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden={titulo ? undefined : 'true'} role={titulo ? 'img' : undefined} focusable="false">
        {titulo && <title>{titulo}</title>}
        {trazo}
    </svg>;
}

export const nombresIconos = Object.keys(TRAZOS);

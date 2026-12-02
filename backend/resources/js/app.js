import React from 'react';
import { createRoot } from 'react-dom/client';
import { CuentaProvider } from './comunidad.jsx';
import Catalogo from './catalogo.jsx';
import Asistente from './asistente.jsx';

const catalogo = document.getElementById('aplicacion-catalogo');
if (catalogo) createRoot(catalogo).render(React.createElement(CuentaProvider, null, React.createElement(React.Fragment, null, React.createElement(Catalogo), React.createElement(Asistente))));

// Instalable como app: el service worker solo guarda recursos estáticos públicos (ver public/sw.js).
if ('serviceWorker' in navigator && window.isSecureContext) {
    const registrar = () => { navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {}); };
    if (document.readyState === 'complete') registrar();
    else window.addEventListener('load', registrar);
}

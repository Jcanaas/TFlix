import React from 'react';
import { createRoot } from 'react-dom/client';
import Comunidad from './comunidad.jsx';
import Catalogo from './catalogo.jsx';

const contenedor = document.getElementById('aplicacion-comunidad');
if (contenedor) createRoot(contenedor).render(React.createElement(Comunidad));

const catalogo = document.getElementById('aplicacion-catalogo');
if (catalogo) createRoot(catalogo).render(React.createElement(Catalogo));

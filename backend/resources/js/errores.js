const comunes = {
    429: { texto: 'Hay demasiadas solicitudes. Espera un minuto y vuelve a intentarlo.', reintento: true },
    502: { texto: 'El servicio no responde. Espera un momento y vuelve a intentarlo.', reintento: true },
    503: { texto: 'El servicio no está disponible ahora. Inténtalo más tarde.', reintento: true },
};

const noEncontrado = { texto: 'No se encontró lo que buscas. Vuelve atrás y elige otro resultado.', reintento: false };

export function falloCatalogo(estado, mensaje, porDefecto, seccion = 'catalogo') {
    if (estado === 404) return noEncontrado;
    if (estado === 503 && mensaje === 'El catálogo no está configurado.') {
        return { texto: 'Falta la clave del catálogo: TFlix no puede mostrar películas y series hasta que quien lo administra la configure.', reintento: false };
    }
    if (estado === 503 && seccion === 'fuentes' && /problema de configuración del servidor/i.test(mensaje)) {
        return { texto: mensaje, reintento: false };
    }
    return comunes[estado] ?? { texto: conInstruccion(mensaje || porDefecto, 'Vuelve a intentarlo.'), reintento: true };
}

export function conInstruccion(texto, instruccion) {
    return `${texto.trim().replace(/[.?!]?$/, '.')} ${instruccion}`;
}

export function mensajeError(error, porDefecto) {
    if (error instanceof TypeError) return 'No se pudo conectar. Comprueba tu conexión y vuelve a intentarlo.';
    return error.message || porDefecto;
}

const reproduccion = {
    404: 'Esta fuente ya no está disponible. Busca las fuentes de nuevo y elige otra.',
    409: 'Ya hay una reproducción en marcha en esta sesión. Detenla antes de empezar otra.',
    413: 'Esta fuente es demasiado grande para reproducirla. Prueba otra fuente.',
    422: 'La solicitud de reproducción no es válida. Busca las fuentes de nuevo y elige otra.',
    503: 'El servicio de reproducción está detenido o sin configurar. Avisa a quien administra TFlix.',
};

export const falloReproduccion = (estado, texto = '') => reproduccion[estado] ?? comunes[estado]?.texto
    ?? conInstruccion(texto || 'No se pudo iniciar la reproducción.', 'Prueba otra fuente o vuelve a intentarlo.');

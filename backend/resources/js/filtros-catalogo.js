export const generosPeliculas = [
    [28, 'Acción'], [12, 'Aventura'], [16, 'Animación'], [878, 'Ciencia ficción'], [35, 'Comedia'], [80, 'Crimen'],
    [99, 'Documental'], [18, 'Drama'], [10751, 'Familia'], [14, 'Fantasía'], [36, 'Historia'], [9648, 'Misterio'],
    [10402, 'Música'], [10749, 'Romance'], [53, 'Suspense'], [27, 'Terror'], [10752, 'Bélica'], [37, 'Wéstern'], [10770, 'Película de TV'],
];

export const anioMaximo = () => new Date().getFullYear() + 5;

export function leerFiltros(parametros) {
    const genero = parametros.get('genero') ?? '';
    const anio = parametros.get('anio') ?? '';
    const nota = parametros.get('nota') ?? '';
    return {
        genero: generosPeliculas.some(([id]) => String(id) === genero) ? genero : '',
        anio: /^\d{4}$/.test(anio) && Number(anio) >= 1888 && Number(anio) <= anioMaximo() ? anio : '',
        nota: /^\d{1,2}(\.\d+)?$/.test(nota) && Number(nota) <= 10 ? String(Number(nota)) : '',
    };
}

export function parametrosPeliculas(filtros, pagina) {
    const parametros = new URLSearchParams();
    if (pagina > 1) parametros.set('pagina', String(pagina));
    for (const [campo, valor] of Object.entries(filtros)) if (valor !== '') parametros.set(campo, valor);
    return parametros;
}

export function leerVistaPeliculas(busqueda) {
    const parametros = new URLSearchParams(busqueda);
    const pagina = parametros.get('pagina') ?? '';
    return { activa: parametros.get('vista') === 'peliculas', pagina: /^\d{1,3}$/.test(pagina) && Number(pagina) >= 1 && Number(pagina) <= 500 ? Number(pagina) : 1, filtros: leerFiltros(parametros) };
}

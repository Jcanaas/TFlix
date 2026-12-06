// Lógica pura de «Mi lista», «Seguir viendo» y utilidades de reproducción. El almacenamiento se inyecta (localStorage en el navegador).
const LISTA = 'tflix.milista';
const PROGRESO = 'tflix.progreso';
const BIENVENIDA = 'tflix.bienvenida';
const MAXIMO = 100;

export const claveItem = (item) => `${item.catalogo === 'anime' ? 'anime' : 'tmdb'}-${item.tipo}-${item.id}`;

// Lo guardado puede estar manipulado: solo se aceptan elementos con la forma esperada.
const valido = (item) => !!item && typeof item === 'object'
    && /^[A-Za-z0-9_-]+$/.test(String(item.id ?? '')) && ['pelicula', 'serie'].includes(item.tipo)
    && typeof item.titulo === 'string' && item.titulo.trim() !== '';
const limpio = (item) => ({ id: item.id, tipo: item.tipo, catalogo: item.catalogo === 'anime' ? 'anime' : 'tmdb', titulo: item.titulo, poster: typeof item.poster === 'string' ? item.poster : null, fecha_estreno: typeof item.fecha_estreno === 'string' ? item.fecha_estreno : null });

function leer(almacen, clave, porDefecto) {
    try { const valor = JSON.parse(almacen.getItem(clave)); return valor ?? porDefecto; } catch { return porDefecto; }
}
function escribir(almacen, clave, valor) {
    try { almacen.setItem(clave, JSON.stringify(valor)); return true; } catch { return false; }
}

export const debeMostrarBienvenida = (almacen) => leer(almacen, BIENVENIDA, false) !== true;
export const guardarBienvenida = (almacen) => escribir(almacen, BIENVENIDA, true);

export function obtenerLista(almacen) {
    const lista = leer(almacen, LISTA, []);
    return Array.isArray(lista) ? lista.filter(valido).map(limpio) : [];
}

export const enLista = (almacen, item) => obtenerLista(almacen).some((x) => claveItem(x) === claveItem(item));

// Añade o quita; devuelve true si el título queda en la lista.
export function alternarLista(almacen, item) {
    const lista = obtenerLista(almacen);
    const clave = claveItem(item);
    const resto = lista.filter((x) => claveItem(x) !== clave);
    if (resto.length !== lista.length) { escribir(almacen, LISTA, resto); return false; }
    escribir(almacen, LISTA, [limpio(item), ...lista].slice(0, MAXIMO));
    return true;
}

const entradas = (almacen) => {
    const mapa = leer(almacen, PROGRESO, {});
    return mapa && typeof mapa === 'object' && !Array.isArray(mapa) ? mapa : {};
};

// entrada: { item, temporada, episodio, tiempo, duracion } en segundos; se guarda con la fecha actual.
export function guardarProgreso(almacen, entrada, ahora = Date.now()) {
    if (!valido(entrada.item) || !Number.isFinite(entrada.tiempo) || entrada.tiempo < 0) return;
    const mapa = entradas(almacen);
    mapa[claveItem(entrada.item)] = { item: limpio(entrada.item), temporada: String(entrada.temporada ?? ''), episodio: String(entrada.episodio ?? ''), tiempo: Math.floor(entrada.tiempo), duracion: Number.isFinite(entrada.duracion) ? Math.floor(entrada.duracion) : 0, actualizado: ahora };
    const recientes = Object.entries(mapa).sort((a, b) => (b[1].actualizado || 0) - (a[1].actualizado || 0)).slice(0, 50);
    escribir(almacen, PROGRESO, Object.fromEntries(recientes));
}

export const obtenerProgreso = (almacen, item) => {
    const e = entradas(almacen)[claveItem(item)];
    return e && valido(e.item) && Number.isFinite(e.tiempo) ? e : null;
};

export const quitarProgreso = (almacen, item, episodioVisto = null) => {
    const mapa = entradas(almacen);
    const clave = claveItem(item);
    const entrada = mapa[clave];
    if (!entrada || (episodioVisto && (entrada.temporada !== String(episodioVisto.temporada) || entrada.episodio !== String(episodioVisto.episodio)))) return;
    delete mapa[clave];
    escribir(almacen, PROGRESO, mapa);
};

export const debeMarcarseVisto = (tiempo, duracion) => Number.isFinite(tiempo) && Number.isFinite(duracion) && duracion > 0 && tiempo / duracion >= 0.9;

// Lo que aún se puede seguir viendo: más de 10 s vistos y menos del 90 %; lo último primero.
export function seguirViendo(almacen) {
    return Object.values(entradas(almacen))
        .filter((e) => e && valido(e.item) && e.tiempo > 10 && !debeMarcarseVisto(e.tiempo, e.duracion))
        .sort((a, b) => (b.actualizado || 0) - (a.actualizado || 0));
}

// Vídeo HEVC/H.265 (el navegador no suele decodificarlo y convertirlo cuesta mucha CPU) y 4K (descarga enorme).
const VIDEO_PESADO = /(?:^|[^A-Za-z0-9])(?:HEVC|[xh]\.?265)(?![A-Za-z0-9])/i;
const CUATRO_K = /(?:^|[^A-Za-z0-9])(?:2160p|4K|UHD)(?![A-Za-z0-9])/i;
const coste = (nombre) => (audioIncompatible(nombre) ? 1 : 0) + (VIDEO_PESADO.test(nombre ?? '') ? 2 : 0) + (CUATRO_K.test(nombre ?? '') ? 1 : 0);

// Las fuentes llegan ordenadas (castellano primero, luego semillas y calidad). «Ver ahora» elige en castellano si hay alguna
// y, dentro de ese grupo, la que menos conversión necesita en el navegador (audio compatible, sin HEVC, sin 4K); a igual
// coste manda el orden de la lista. «excluir» son referencias ya probadas.
export function mejorFuente(fuentes, excluir = []) {
    if (!Array.isArray(fuentes)) return null;
    const candidatas = fuentes.filter((f) => f && typeof f.referencia === 'string' && f.referencia.trim() && !excluir.includes(f.referencia));
    const enCastellano = candidatas.filter((f) => f.idioma === 'castellano');
    return (enCastellano.length ? enCastellano : candidatas).reduce((mejor, f) => (mejor === null || coste(f.nombre) < coste(mejor.nombre) ? f : mejor), null);
}

export const siguienteEpisodio = (episodios, actual) => (Array.isArray(episodios)
    ? episodios.filter((e) => e && Number.isInteger(e.numero) && e.numero > Number(actual)).sort((a, b) => a.numero - b.numero)[0] ?? null : null);

// Clave de YouTube del tráiler solo si es segura de incrustar. Arranca mudo (requisito de autoplay) y con la API de mensajes
// activa para poder quitar el silencio sin recargar y saber cuándo está sonando. Sin controles, anotaciones ni teclado.
export const urlTrailer = (clave, origen = '') => (typeof clave === 'string' && /^[A-Za-z0-9_-]{6,20}$/.test(clave)
    ? `https://www.youtube-nocookie.com/embed/${clave}?autoplay=1&mute=1&controls=0&disablekb=1&fs=0&iv_load_policy=3&modestbranding=1&rel=0&playsinline=1&enablejsapi=1${/^https?:\/\/[A-Za-z0-9.:[\]-]+$/.test(origen) ? `&origin=${encodeURIComponent(origen)}` : ''}` : null);

// Estado del reproductor de YouTube en un mensaje de su API (1 = reproduciendo, 0 = terminado, 2 = pausa...); null si no es de estado.
export function estadoYoutube(datos) {
    let mensaje = datos;
    if (typeof datos === 'string') { try { mensaje = JSON.parse(datos); } catch { return null; } }
    if (!mensaje || typeof mensaje !== 'object') return null;
    const estado = mensaje.event === 'onStateChange' ? mensaje.info : mensaje.event === 'infoDelivery' ? mensaje.info?.playerState : undefined;
    return Number.isInteger(estado) ? estado : null;
}

// Tiempo del tráiler en un mensaje «infoDelivery» de YouTube ({tiempo, duracion}, cada uno o null): llegan por separado.
export function tiempoYoutube(datos) {
    let mensaje = datos;
    if (typeof datos === 'string') { try { mensaje = JSON.parse(datos); } catch { return { tiempo: null, duracion: null }; } }
    const info = mensaje?.event === 'infoDelivery' && mensaje.info && typeof mensaje.info === 'object' ? mensaje.info : {};
    const numero = (valor) => (typeof valor === 'number' && Number.isFinite(valor) && valor >= 0 ? valor : null);
    return { tiempo: numero(info.currentTime), duracion: numero(info.duration) || null };
}

// YouTube enseña su título, su logo y sus botones al arrancar, en pausa y en los últimos segundos (pantalla final y vuelta
// al principio): el tráiler solo se deja ver sonando, pasados los 3 primeros segundos y lejos del final.
// El reproductor de YouTube pinta un botón de pausa en el centro los primeros segundos: el tráiler no se enseña hasta que se apaga.
export const INICIO_TRAILER = 5;
export const trailerVisible = ({ estado, tiempo, duracion }) => estado === 1 && typeof tiempo === 'number' && tiempo >= INICIO_TRAILER
    && !(typeof duracion === 'number' && duracion > 0 && duracion - tiempo < 4);

// Fuentes cuyo audio (AC3, E-AC3, DTS, TrueHD) no suena en los navegadores: se dejan para el final.
const AUDIO_INCOMPATIBLE = /(?:^|[^A-Za-z0-9])(?:E-?AC-?3|AC-?3|DDP|DD\+|DD[257]\.?[01]|DTS(?:-?HD)?|TrueHD|Atmos)(?![A-Za-z])/i;
export const audioIncompatible = (nombre) => typeof nombre === 'string' && AUDIO_INCOMPATIBLE.test(nombre);

export const urlFondo = (fondo) => (typeof fondo === 'string' && /^\/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)$/i.test(fondo)
    ? `https://image.tmdb.org/t/p/w1280${fondo}` : null);

const IDIOMAS = { spa: 'Español', es: 'Español', esp: 'Español', eng: 'Inglés', en: 'Inglés', fre: 'Francés', fra: 'Francés', ger: 'Alemán', deu: 'Alemán', ita: 'Italiano', por: 'Portugués', jpn: 'Japonés', kor: 'Coreano', chi: 'Chino', zho: 'Chino', rus: 'Ruso', cat: 'Catalán', und: 'Idioma sin indicar', '': 'Idioma sin indicar' };
const LATINO = /latino|latam|\blat\b|mexic|argentin/i;

// Texto de una pista de audio para el selector: «Castellano · AC3 5.1 (Castellano 5.1)».
export function etiquetaPista(pista) {
    const titulo = typeof pista.titulo === 'string' ? pista.titulo : '';
    const idioma = IDIOMAS[(pista.idioma || '').toLowerCase()] ?? (pista.idioma || 'Idioma sin indicar').toUpperCase();
    const nombre = idioma === 'Español' ? (LATINO.test(titulo) ? 'Español latino' : 'Castellano') : idioma;
    const canales = { 1: '1.0', 2: '2.0', 6: '5.1', 8: '7.1' }[pista.canales] ?? (Number.isInteger(pista.canales) ? `${pista.canales} canales` : '');
    const formato = [String(pista.codec || '').toUpperCase(), canales].filter(Boolean).join(' ');
    const extra = titulo && titulo.toLowerCase() !== nombre.toLowerCase() && !/^castellano\b/i.test(titulo) ? ` (${titulo})` : '';
    return `${nombre}${formato ? ` · ${formato}` : ''}${extra}`;
}

// Índice de la mejor pista en castellano (español que no se anuncia como latino), o null si no hay.
export function pistaCastellano(pistas) {
    if (!Array.isArray(pistas)) return null;
    const espanolas = pistas.filter((p) => p && ['spa', 'es', 'esp'].includes((p.idioma || '').toLowerCase()));
    return (espanolas.find((p) => !LATINO.test(p.titulo || '')) ?? null)?.indice ?? null;
}

// Cadenas de códec (RFC 6381) de cada audio que ffprobe nombra; los que no están (DTS, TrueHD…) no los reproduce ningún navegador.
const CODEC_AUDIO = { aac: 'mp4a.40.2', mp3: 'mp3', opus: 'opus', vorbis: 'vorbis', flac: 'flac', ac3: 'ac-3', eac3: 'ec-3' };

// ¿Puede este navegador decodificar el audio? «puedeReproducir» es audio.canPlayType: así Safari acepta AC3 y Chrome no.
export function codecAudioSoportado(codec, puedeReproducir) {
    const cadena = CODEC_AUDIO[String(codec || '').toLowerCase()];
    if (!cadena || typeof puedeReproducir !== 'function') return false;
    try { return puedeReproducir(`audio/mp4; codecs="${cadena}"`) !== ''; } catch { return false; }
}

// Qué audio pedir al convertir tras conocer las pistas: la del castellano si no es la primera; si no, la primera
// cuando su códec no suena en este navegador. null = reproducir directo (sin convertir).
export function audioAConvertir(pistas, puedeReproducir) {
    if (!Array.isArray(pistas) || !pistas.length) return null;
    const castellano = pistaCastellano(pistas);
    if (castellano !== null && castellano !== 0) return castellano;
    const elegida = pistas.find((p) => p.indice === (castellano ?? 0)) ?? pistas[0];
    return codecAudioSoportado(elegida.codec, puedeReproducir) ? null : elegida.indice;
}

// ── Subtítulos ──────────────────────────────────────────────────────────────

const VENTANA_SUBS = 180;   // debe coincidir con el motor

// «00:13.000» o «01:02:03.5» → segundos (null si no es un tiempo WebVTT).
const tiempoVtt = (texto) => {
    const m = /^(?:(\d+):)?(\d{1,2}):(\d{2})[.,](\d{1,3})$/.exec(texto);
    return m ? Number(m[1] ?? 0) * 3600 + Number(m[2]) * 60 + Number(m[3]) + Number(m[4].padEnd(3, '0')) / 1000 : null;
};

// WebVTT → [{ inicio, fin, texto }] en segundos. Ignora cabecera, NOTE/STYLE/REGION, identificadores y ajustes tras la flecha.
export function parsearVtt(texto) {
    if (typeof texto !== 'string') return [];
    const cues = [];
    for (const bloque of texto.replace(/\r\n?/g, '\n').split(/\n{2,}/)) {
        const lineas = bloque.split('\n');
        const i = lineas.findIndex((linea) => linea.includes('-->'));
        if (i < 0 || i > 1 || /^(NOTE|STYLE|REGION)\b/.test(lineas[0])) continue;
        const [desde, resto] = lineas[i].split('-->').map((parte) => parte.trim());
        const inicio = tiempoVtt(desde);
        const fin = tiempoVtt((resto ?? '').split(/\s+/)[0]);
        const cuerpo = lineas.slice(i + 1).join('\n').trim();
        if (inicio === null || fin === null || fin <= inicio || cuerpo === '' || /^[mn]\s+-?\d+(?:\.\d+)?\s+-?\d+(?:\.\d+)?(?:\s+(?:[lbspcmn]|-?\d+(?:\.\d+)?))*$/i.test(cuerpo)) continue;   // descarta los dibujos vectoriales de ASS («m 0 0 l 10 0»), que ffmpeg deja como texto
        cues.push({ inicio, fin, texto: cuerpo });
    }
    return cues;
}

// Cues con tiempos del archivo → tiempos del vídeo que se está viendo, que arranca en «origen» (segundo del archivo).
// Descarta los que ya terminaron antes de ese origen; el resto no puede empezar antes de 0.
export function cuesRelativos(cues, origen) {
    return cues.map((c) => ({ ...c, inicio: Math.max(0, c.inicio - origen), fin: c.fin - origen })).filter((c) => c.fin > 0 && c.fin > c.inicio);
}

export const claveCue = (c) => `${Math.round(c.inicio * 100)}|${c.texto}`;   // para no añadir dos veces el mismo cue entre ventanas solapadas

// Inicio de la ventana de subtítulos que cubre el segundo «t» del archivo (cada una abarca 190 s, con 10 s de margen por delante
// para los cues que cruzan el borde). Se piden la de «t» y la de «t + 45 s» para que no falten datos al cambiar de ventana.
export const ventanaSubs = (t) => Math.max(0, Math.floor(t / VENTANA_SUBS) * VENTANA_SUBS - 10);
export const ventanasNecesarias = (t) => [...new Set([ventanaSubs(t), ventanaSubs(t + 45)])];

export function etiquetaSubtitulo(pista) {
    const idioma = IDIOMAS[(pista.idioma || '').toLowerCase()] ?? (pista.idioma || 'Idioma sin indicar').toUpperCase();
    const titulo = typeof pista.titulo === 'string' ? pista.titulo.trim() : '';
    const nombre = idioma === 'Español' ? (LATINO.test(titulo) ? 'Español latino' : 'Castellano') : idioma;
    const extra = titulo && titulo.toLowerCase() !== nombre.toLowerCase() ? ` (${titulo})` : '';
    return `${nombre}${pista.forzado ? ' · forzados' : ''}${extra}${pista.texto ? '' : ' · imagen (recodifica el vídeo)'}`;
}

// Subtítulos que se activan solos: con audio en español, solo los «forzados» en español (los de partes habladas en otro idioma);
// con audio en otro idioma, los completos en castellano. Nunca los de imagen. null = ninguno.
export function subtituloPorDefecto(subtitulos, idiomaAudio) {
    if (!Array.isArray(subtitulos)) return null;
    const espanol = subtitulos.filter((p) => p && p.texto && ['spa', 'es', 'esp'].includes((p.idioma || '').toLowerCase()));
    const castellano = espanol.filter((p) => !LATINO.test(p.titulo || ''));
    if (['spa', 'es', 'esp'].includes((idiomaAudio || '').toLowerCase())) return (espanol.find((p) => p.forzado) ?? null)?.indice ?? null;
    return (castellano.find((p) => !p.forzado) ?? castellano[0] ?? null)?.indice ?? null;
}

// ── Subtítulos de OpenSubtitles: desfase manual por subtítulo ───────────────────
const DESFASES = 'tflix.desfases';
const MAX_DESFASE = 120;   // segundos

export function desfaseSub(almacen, id) {
    const mapa = leer(almacen, DESFASES, {});
    const v = mapa && typeof mapa === 'object' ? mapa[String(id)] : 0;
    return Number.isFinite(v) ? Math.max(-MAX_DESFASE, Math.min(MAX_DESFASE, v)) : 0;
}

// Guarda el desfase (segundos, a décimas, entre ±120) que corrige un subtítulo de otra release; 0 lo borra.
export function guardarDesfaseSub(almacen, id, segundos) {
    const mapa = leer(almacen, DESFASES, {});
    const limpio = mapa && typeof mapa === 'object' && !Array.isArray(mapa) ? mapa : {};
    const v = Math.round(Math.max(-MAX_DESFASE, Math.min(MAX_DESFASE, Number(segundos) || 0)) * 10) / 10;
    if (v === 0) delete limpio[String(id)]; else limpio[String(id)] = v;
    escribir(almacen, DESFASES, Object.fromEntries(Object.entries(limpio).slice(-100)));
    return v;
}

// Adelanta (+) o retrasa (−) todos los cues «segundos»; el resultado nunca queda por debajo de 0 de inicio.
export const desplazarCues = (cues, segundos) => (segundos ? cues.map((c) => ({ ...c, inicio: c.inicio + segundos, fin: c.fin + segundos })).filter((c) => c.fin > 0) : cues);

export const textoDesfase = (segundos) => (segundos === 0 ? 'sin desfase' : `${segundos > 0 ? '+' : '−'}${Math.abs(segundos).toFixed(1).replace('.', ',')} s`);

// «Castellano · Inception.2010.1080p… · de confianza · 1,2k»; «de confianza» = subido por un usuario de confianza, 2.ª línea: parecido con la fuente que suena.
export function etiquetaOnline(r) {
    const n = Number(r.descargas) || 0;
    const descargas = n >= 1000 ? `${(n / 1000).toFixed(1).replace('.', ',')}k` : String(n);
    const parecido = Number.isFinite(r.afinidad) && r.afinidad >= 60 ? ' · mismo lanzamiento' : '';
    const descargasTexto = n > 0 ? ` · ${descargas} descargas` : '';
    const nombre = r.idioma === 'latino' ? 'Español latino' : 'Castellano';
    return `${nombre} · ${String(r.release || 'sin nombre').slice(0, 60)}${r.confiable ? ' · de confianza' : ''}${r.oidos ? ' · para sordos' : ''}${r.ia ? ' · traducción IA' : ''}${descargasTexto}${parecido}`;
}

// ¿Hay que buscar y poner subtítulos online solos? Solo si no hay ya unos incrustados que se activen, la fuente no es en español
// (castellano o latino) y el audio que suena tampoco lo es. Con idiomas desconocidos se asume que sí hacen falta (lo habitual:
// versión original), porque quitarlos es un clic y no verlos puede dejar al usuario sin entender nada.
export function debeSubtitularSolo({ idiomaFuente, idiomaAudio, hayPorDefecto, yaElegido, forzarOnline = false }) {
    if (yaElegido) return false;
    if (forzarOnline) return true;
    if (hayPorDefecto) return false;
    if (['castellano', 'latino'].includes(idiomaFuente)) return false;
    return !['spa', 'es', 'esp'].includes(String(idiomaAudio || '').toLowerCase());
}

// Entre los resultados, el que se pone solo: el primero de Stremio (sin cuota) en castellano y marcado «seguro» por el servidor (su nombre
// lleva el episodio pedido o, en películas, el año); null si no hay: un subtítulo de otro episodio sería peor que ninguno. OpenSubtitles, a mano.
export const subtituloAutomatico = (resultados) => (Array.isArray(resultados)
    ? resultados.find((r) => r && r.fuente === 'stremio' && r.idioma === 'castellano' && r.seguro === true && typeof r.id === 'string') ?? null : null);

// Filtros del selector de fuentes: valores distintos de un campo (idioma, calidad) y fuentes que cumplen los elegidos ('' = todos).
const valorCampo = (fuente, campo) => (typeof fuente?.[campo] === 'string' ? fuente[campo].trim().toLowerCase() : '');
export const opcionesFiltro = (fuentes, campo) => [...new Set((fuentes ?? []).map((fuente) => valorCampo(fuente, campo)).filter(Boolean))].sort();
export const filtrarFuentes = (fuentes, { idioma = '', calidad = '' } = {}) => (fuentes ?? [])
    .filter((fuente) => (!idioma || valorCampo(fuente, 'idioma') === idioma) && (!calidad || valorCampo(fuente, 'calidad') === calidad));

// Una línea por fuente en el desplegable: calidad · idioma · nombre recortado.
export const etiquetaFuente = (fuente) => [fuente?.calidad, fuente?.idioma, String(fuente?.nombre || 'sin nombre').replace(/\s+/g, ' ').slice(0, 70)]
    .filter((parte) => typeof parte === 'string' && parte.trim()).join(' · ');

export function etiquetaLlana(fuente) {
    const calidad = valorCampo(fuente, 'calidad');
    const nombre = fuente?.nombre ?? '';
    if (CUATRO_K.test(`${calidad} ${nombre}`)) return 'Calidad muy alta';
    if (calidad === '1080p' || /\b1080p\b/i.test(nombre)) return 'Buena calidad de imagen';
    if (calidad === '720p' || /\b720p\b/i.test(nombre)) return 'Calidad media de imagen';
    if (['480p', 'sd'].includes(calidad) || /\b480p\b/i.test(nombre)) return 'Calidad básica de imagen';
    return 'Calidad sin confirmar';
}

export const fuentePuedeTardar = (fuente) => Number.isInteger(fuente?.semillas) && fuente.semillas >= 0 && fuente.semillas < 5;

export function vaciarLista(almacen) { escribir(almacen, LISTA, []); }

// Título de una lista guardada en la cuenta, con lo que el servidor acepta (un póster o fecha raros se mandan vacíos, no rompen la copia).
const POSTER_LISTA = /^(\/[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)|https:\/\/media\.kitsu\.(io|app)\/[A-Za-z0-9_./-]+)$/i;
export const elementoLista = (item) => ({
    clave: claveItem(item),
    titulo: String(item.titulo).slice(0, 255),
    poster: typeof item.poster === 'string' && item.poster.length <= 255 && POSTER_LISTA.test(item.poster) ? item.poster : null,
    fecha_estreno: typeof item.fecha_estreno === 'string' && /^\d{4}(-\d{2}(-\d{2})?)?$/.test(item.fecha_estreno) ? item.fecha_estreno : null,
});

// «tmdb-pelicula-27205» → «/pelicula/27205»; «anime-serie-7442» → «/anime/serie/7442»; null si no es una clave válida.
export function rutaDeClave(clave) {
    const m = typeof clave === 'string' && clave.match(/^(tmdb|anime)-(pelicula|serie)-([A-Za-z0-9_-]+)$/);
    if (!m) return null;
    return m[1] === 'anime' ? `/anime/${m[2]}/${m[3]}` : `/${m[2]}/${m[3]}`;
}

// Foto de una persona del catálogo (TMDB): solo rutas «/archivo.jpg»; null si no hay o es rara.
export const urlFoto = (foto) => (typeof foto === 'string' && /^\/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)$/i.test(foto) ? `https://image.tmdb.org/t/p/w185${foto}` : null);

// «148» → «2 h 28 min»; «45» → «45 min»; null si no hay duración.
export const textoDuracion = (minutos) => (Number.isInteger(minutos) && minutos > 0 ? (minutos >= 60 ? `${Math.floor(minutos / 60)} h${minutos % 60 ? ` ${minutos % 60} min` : ''}` : `${minutos} min`) : null);

// «Visto»: películas y episodios marcados. marca '' = el título entero; 'T1E3' = un episodio. Sin sesión se guardan en el navegador.
const VISTOS = 'tflix.vistos';
export const marcaEpisodio = (temporada, episodio) => `T${temporada}E${episodio}`;
const vistoValido = (v) => !!v && typeof v === 'object' && /^(tmdb|anime)-(pelicula|serie)-[A-Za-z0-9_-]{1,80}$/.test(String(v.clave)) && /^(|T\d{1,3}E\d{1,4})$/.test(String(v.marca ?? ''));
export function obtenerVistos(almacen) {
    const lista = leer(almacen, VISTOS, []);
    return Array.isArray(lista) ? lista.filter(vistoValido).map((v) => ({ clave: v.clave, marca: v.marca ?? '' })) : [];
}
export const esVistoEn = (vistos, clave, marca = '') => vistos.some((v) => v.clave === clave && v.marca === marca);
// Devuelve la lista nueva (y la guarda): quita la marca si ya estaba, la pone si no.
export function alternarVistoLocal(almacen, clave, marca = '', deseado) {
    const vistos = obtenerVistos(almacen);
    const nuevo = { clave, marca };
    const existente = esVistoEn(vistos, clave, marca);
    if (!vistoValido(nuevo) || deseado === existente) return vistos;
    const nuevos = existente ? vistos.filter((v) => !(v.clave === clave && v.marca === marca)) : [nuevo, ...vistos].slice(0, 500);
    escribir(almacen, VISTOS, nuevos);
    return nuevos;
}
export const vaciarVistos = (almacen) => escribir(almacen, VISTOS, []);

// Visitas con separador de miles en castellano: 1234 → «1.234».
export const textoVisitas = (visitas) => (Number.isInteger(visitas) && visitas >= 0 ? `${visitas.toLocaleString('es-ES', { useGrouping: true })}${visitas === 1 ? ' visita' : ' visitas'}` : null);

// Texto del próximo episodio de una serie: «T3 · E4 «Llega» el 1 de diciembre» (sin fecha, solo el número).
export function textoProximo(proximo) {
    if (!proximo || !Number.isInteger(proximo.temporada) || !Number.isInteger(proximo.episodio)) return null;
    const base = `T${proximo.temporada} · E${proximo.episodio}${proximo.nombre ? ` «${proximo.nombre}»` : ''}`;
    const fecha = proximo.fecha && /^\d{4}-\d{2}-\d{2}$/.test(proximo.fecha) ? new Date(`${proximo.fecha}T12:00:00`) : null;
    return fecha && !Number.isNaN(fecha.getTime()) ? `${base} el ${fecha.toLocaleDateString('es-ES', { day: 'numeric', month: 'long' })}` : base;
}

// Salto de intro (series) y de créditos. Sin marcas verificadas se usa un salto fijo para la intro; los créditos solo se ofrecen
// con marcas {inicio, fin} conocidas del episodio, nunca por suposición. Devuelve {tipo, destino} o null si no hay un destino válido.
export const INTRO_SALTO = 85;
const MARGEN_SALTO = 5;
const segundo = (valor) => typeof valor === 'number' && Number.isFinite(valor) && valor >= 0;
export function ventanaSaltar({ tiempo, duracion, serie, marcas = null }) {
    if (!serie || !segundo(tiempo) || !segundo(duracion) || duracion <= 0) return null;
    const valida = (inicio, fin) => segundo(inicio) && segundo(fin) && inicio < fin && fin <= duracion;
    const creditos = marcas?.creditos;
    if (creditos && valida(creditos.inicio, creditos.fin) && tiempo >= creditos.inicio && creditos.fin - tiempo > MARGEN_SALTO) return { tipo: 'creditos', destino: creditos.fin };
    const intro = marcas?.intro;
    if (intro) return valida(intro.inicio, intro.fin) && tiempo >= intro.inicio && intro.fin - tiempo > MARGEN_SALTO ? { tipo: 'intro', destino: intro.fin } : null;
    if (duracion > INTRO_SALTO * 2 && tiempo < INTRO_SALTO - MARGEN_SALTO) return { tipo: 'intro', destino: INTRO_SALTO };
    return null;
}

// ── Ajustes recordados por serie: audio, subtítulos y sincronía ─────────────────
// Se guardan por identidad de la pista (idioma, título y, en subtítulos, tipo y «forzado»), no por posición: el orden de las pistas
// cambia de un episodio a otro. Solo series; si en el siguiente episodio no hay pista equivalente se usa el comportamiento normal.
const PREFERENCIAS = 'tflix.preferencias';
const MAX_PREFERENCIAS = 100;
const texto = (valor) => (typeof valor === 'string' ? valor.trim().slice(0, 120) : '');
const idiomaDe = (valor) => texto(valor).toLowerCase();

const limpiaPista = (pista) => (pista && typeof pista === 'object' ? { idioma: idiomaDe(pista.idioma), titulo: texto(pista.titulo).toLowerCase(), forzado: pista.forzado === true } : null);

export function preferenciasSerie(almacen, item) {
    const vacio = { audio: null, subtitulo: null, desfase: 0 };
    if (!item || item.tipo !== 'serie') return vacio;
    const mapa = leer(almacen, PREFERENCIAS, {});
    const guardado = mapa && typeof mapa === 'object' && !Array.isArray(mapa) ? mapa[claveItem(item)] : null;
    if (!guardado || typeof guardado !== 'object') return vacio;
    const sub = guardado.subtitulo;
    const subtitulo = sub === 'ninguno' || sub === 'online' ? sub
        : sub && typeof sub === 'object' && ['texto', 'imagen'].includes(sub.tipo) ? { tipo: sub.tipo, ...limpiaPista(sub) } : null;
    const desfase = Number.isFinite(guardado.desfase) ? Math.max(-MAX_DESFASE, Math.min(MAX_DESFASE, guardado.desfase)) : 0;
    return { audio: limpiaPista(guardado.audio), subtitulo, desfase };
}

// «cambio» admite audio (pista del motor), subtitulo ('ninguno', 'online' o {tipo, pista}) y desfase (segundos). Devuelve lo guardado.
export function guardarPreferenciaSerie(almacen, item, cambio) {
    if (!item || item.tipo !== 'serie' || !cambio) return preferenciasSerie(almacen, item);
    const actual = preferenciasSerie(almacen, item);
    const siguiente = { ...actual };
    if ('audio' in cambio) siguiente.audio = limpiaPista(cambio.audio);
    if ('subtitulo' in cambio) {
        const sub = cambio.subtitulo;
        siguiente.subtitulo = sub === 'ninguno' || sub === 'online' ? sub : sub?.pista ? { tipo: sub.tipo === 'imagen' ? 'imagen' : 'texto', ...limpiaPista(sub.pista) } : null;
    }
    if ('desfase' in cambio) siguiente.desfase = Math.round(Math.max(-MAX_DESFASE, Math.min(MAX_DESFASE, Number(cambio.desfase) || 0)) * 10) / 10;
    const mapa = leer(almacen, PREFERENCIAS, {});
    const limpio = mapa && typeof mapa === 'object' && !Array.isArray(mapa) ? mapa : {};
    const clave = claveItem(item);
    delete limpio[clave];
    limpio[clave] = siguiente;   // la última usada queda al final: al recortar se pierden las más antiguas
    escribir(almacen, PREFERENCIAS, Object.fromEntries(Object.entries(limpio).slice(-MAX_PREFERENCIAS)));
    return siguiente;
}

// Índice de la pista de «candidatas» equivalente a la guardada: mismo idioma y título; si no, mismo idioma sin ser latino cuando la guardada no lo es.
// null = no hay equivalente (se usa el comportamiento normal).
export function pistaEquivalente(candidatas, guardada, { texto: soloTexto = false } = {}) {
    if (!guardada || !Array.isArray(candidatas)) return null;
    const mismas = candidatas.filter((p) => p && Number.isInteger(p.indice) && idiomaDe(p.idioma) === guardada.idioma && (!soloTexto || p.texto) && (p.forzado === true) === guardada.forzado);
    const titulo = (p) => texto(p.titulo).toLowerCase();
    const exacta = mismas.find((p) => titulo(p) === guardada.titulo);
    if (exacta) return exacta.indice;
    const latinaGuardada = LATINO.test(guardada.titulo);
    return (mismas.find((p) => LATINO.test(titulo(p)) === latinaGuardada) ?? null)?.indice ?? null;
}

// Audio con el que arrancar: el equivalente al recordado (null = el primero, si suena en este navegador); sin equivalente, la regla de siempre.
export function audioInicial(pistas, preferencia, puedeReproducir) {
    const recordado = pistaEquivalente(pistas, preferencia);
    if (recordado === null) return audioAConvertir(pistas, puedeReproducir);
    const primera = pistas[0];
    return recordado === primera.indice && codecAudioSoportado(primera.codec, puedeReproducir) ? null : recordado;
}

// ── Velocidad de reproducción y miniaturas de la barra ──────────────────────────
export const VELOCIDADES = [0.75, 1, 1.25, 1.5, 1.75, 2];
const VELOCIDAD = 'tflix.velocidad';
export const velocidadGuardada = (almacen) => { const v = leer(almacen, VELOCIDAD, 1); return VELOCIDADES.includes(v) ? v : 1; };
export const guardarVelocidad = (almacen, v) => { const valida = VELOCIDADES.includes(v) ? v : 1; escribir(almacen, VELOCIDAD, valida); return valida; };
export const textoVelocidad = (v) => `${String(v).replace('.', ',')}×`;

// Debe coincidir con el motor: tiras de 12 fotogramas de 160×90, uno cada 10 s, por ventana de 2 minutos.
export const MINIATURA = { ventana: 120, cada: 10, ancho: 160, alto: 90 };
export function posicionMiniatura(segundo, duracion) {
    if (!Number.isFinite(segundo) || !Number.isFinite(duracion) || duracion <= 0) return null;
    const t = Math.max(0, Math.min(segundo, duracion));
    const ventana = Math.floor(t / MINIATURA.ventana);
    if (ventana > 719) return null;
    return { ventana, columna: Math.min(MINIATURA.ventana / MINIATURA.cada - 1, Math.floor((t - ventana * MINIATURA.ventana) / MINIATURA.cada)) };
}

// Tamaño en bytes como texto llano en castellano: «0 B», «8 KB», «1,5 GB».
export function textoTamano(bytes) {
    if (!Number.isFinite(bytes) || bytes < 0) return '—';
    const unidades = ['B', 'KB', 'MB', 'GB', 'TB'];
    let valor = bytes;
    let i = 0;
    while (valor >= 1024 && i < unidades.length - 1) { valor /= 1024; i++; }
    const texto = i === 0 || valor >= 100 ? String(Math.round(valor)) : valor.toFixed(1).replace(/\.0$/, '').replace('.', ',');
    return `${texto} ${unidades[i]}`;
}

// ── Avisos de la comunidad ─────────────────────────────────────────────────────
export const textoAviso = (aviso) => {
    const nombre = aviso?.actor?.name || 'Alguien';
    if (aviso?.tipo === 'seguidor') return `${nombre} te ha empezado a seguir`;
    if (aviso?.tipo === 'resena') return `${nombre} ha reseñado «${aviso.titulo || 'un título'}»`;
    if (aviso?.tipo === 'recomendacion') return `${nombre} te recomienda «${aviso.titulo || 'un título'}»`;
    if (aviso?.tipo === 'sala') return `${nombre} te invita a ver «${aviso.titulo || 'un título'}» juntos`;
    if (aviso?.tipo === 'invitacion') return `${nombre} te ha invitado a la lista «${aviso.titulo || 'sin nombre'}»`;
    return `${nombre} ha hecho algo nuevo`;
};
// Adónde lleva un aviso: el perfil de quien te sigue, o el título reseñado (si la clave no es válida, el perfil de quien lo reseñó).
export const rutaAviso = (aviso) => {
    const perfil = Number.isSafeInteger(aviso?.actor?.id) ? `/perfil/${aviso.actor.id}` : null;
    if (['resena', 'recomendacion'].includes(aviso?.tipo) && typeof aviso.clave === 'string') return rutaDeClave(aviso.clave) ?? perfil;
    return perfil;
};
export const textoContador = (n) => (!Number.isSafeInteger(n) || n <= 0 ? '' : n > 9 ? '9+' : String(n));

export const textoComentarios = (n) => (!Number.isSafeInteger(n) || n <= 0 ? 'Comentar' : n === 1 ? '1 comentario' : `${n} comentarios`);
export const textoMeGusta = (n) => (!Number.isSafeInteger(n) || n <= 0 ? 'Me gusta' : `Me gusta · ${n}`);

// Quién aparece como colaborador de una lista: «Ana y Beto», «Ana, Beto y 2 más»; vacío si no hay.
export function textoColaboradores(colaboradores) {
    const nombres = (Array.isArray(colaboradores) ? colaboradores : []).filter((c) => c?.estado === 'aceptada' && c.name).map((c) => c.name);
    if (!nombres.length) return '';
    if (nombres.length === 1) return nombres[0];
    if (nombres.length === 2) return `${nombres[0]} y ${nombres[1]}`;
    const resto = nombres.length - 2;
    return `${nombres[0]}, ${nombres[1]} y ${resto} más`;
}

// ── Salas para ver con amigos ──────────────────────────────────────────────────
export const UMBRAL_SALA = 1.5;   // segundos de diferencia que se toleran antes de saltar a la posición del anfitrión

// Dónde debería ir ahora el vídeo del anfitrión. Los dos relojes (actualizado, ahora) son del servidor, así que no depende del reloj local.
export function posicionEsperada(estado) {
    if (!estado || !Number.isFinite(estado.tiempo)) return null;
    if (estado.pausado) return estado.tiempo;
    const pasado = Number.isFinite(estado.ahora) && Number.isFinite(estado.actualizado) ? Math.max(0, (estado.ahora - estado.actualizado) / 1000) : 0;
    return estado.tiempo + pasado;
}

// Qué hacer para seguir al anfitrión: saltar solo si la diferencia pasa del umbral y poner en pausa o en marcha como él.
export function ajusteSala({ esperada, actual, pausadoSala, pausadoLocal, umbral = UMBRAL_SALA }) {
    if (!Number.isFinite(esperada) || !Number.isFinite(actual)) return { saltarA: null, accion: null };
    return {
        saltarA: Math.abs(esperada - actual) > umbral ? Math.max(0, esperada) : null,
        accion: pausadoSala === pausadoLocal ? null : pausadoSala ? 'pausar' : 'reproducir',
    };
}

// Altura del banner del perfil en % de la ventana: entre 20 y 60, y 38 (la de siempre) si no hay valor.
export const BANNER_ALTO = { min: 20, max: 60, normal: 38 };
export const alturaBanner = (valor) => (Number.isFinite(Number(valor)) && valor !== null && valor !== '' ? Math.min(BANNER_ALTO.max, Math.max(BANNER_ALTO.min, Math.round(Number(valor)))) : BANNER_ALTO.normal);

// ── Social: actividad de los amigos ────────────────────────────────────────────
// Póster de TMDB («/archivo.jpg») o de Kitsu; null si no es una dirección válida.
export const urlPosterPequeno = (poster) => (typeof poster === 'string' && /^\/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)$/i.test(poster) ? `https://image.tmdb.org/t/p/w185${poster}`
    : typeof poster === 'string' && /^https:\/\/media\.kitsu\.(?:io|app)\/[A-Za-z0-9_./-]+$/i.test(poster) ? poster : null);

// El servidor manda «2026-11-24 12:00:00» (UTC) o una fecha ISO. Devuelve milisegundos o null.
const instante = (fecha) => {
    if (typeof fecha !== 'string') return null;
    const texto = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(fecha) ? `${fecha.replace(' ', 'T')}Z` : fecha;
    const ms = Date.parse(texto);
    return Number.isNaN(ms) ? null : ms;
};

// «ahora mismo», «hace 5 min», «hace 3 h», «ayer», «hace 4 días» y, pasada una semana, «12 de octubre».
export function tiempoRelativo(fecha, ahora = Date.now()) {
    const ms = instante(fecha);
    if (ms === null) return '';
    const segundos = Math.max(0, Math.floor((ahora - ms) / 1000));
    if (segundos < 60) return 'ahora mismo';
    if (segundos < 3600) return `hace ${Math.floor(segundos / 60)} min`;
    if (segundos < 86400) return `hace ${Math.floor(segundos / 3600)} h`;
    const dias = Math.floor(segundos / 86400);
    if (dias === 1) return 'ayer';
    if (dias < 7) return `hace ${dias} días`;
    const f = new Date(ms);
    const mismoAnio = f.getFullYear() === new Date(ahora).getFullYear();
    return f.toLocaleDateString('es-ES', { day: 'numeric', month: 'long', ...(mismoAnio ? {} : { year: 'numeric' }) });
}

export const FILTROS_ACTIVIDAD = [['todo', 'Todo'], ['resena', 'Reseñas'], ['lista', 'Listas']];
export const filtrarActividad = (actividad, filtro) => (Array.isArray(actividad) ? actividad.filter((s) => s && (filtro === 'todo' || s.tipo === filtro)) : []);

// Agrupa la actividad (ya ordenada, lo más nuevo primero) en «Hoy», «Ayer», «Esta semana» y «Antes», sin dejar grupos vacíos.
export function agruparActividad(actividad, ahora = Date.now()) {
    const dia = (ms) => { const f = new Date(ms); return Date.UTC(f.getFullYear(), f.getMonth(), f.getDate()) / 86400000; };
    const hoy = dia(ahora);
    const grupos = [['Hoy'], ['Ayer'], ['Esta semana'], ['Antes']].map(([titulo]) => ({ titulo, items: [] }));
    for (const suceso of Array.isArray(actividad) ? actividad : []) {
        const ms = instante(suceso?.fecha);
        const dias = ms === null ? 99 : hoy - dia(ms);
        grupos[dias <= 0 ? 0 : dias === 1 ? 1 : dias < 7 ? 2 : 3].items.push(suceso);
    }
    return grupos.filter((g) => g.items.length);
}

// ── Listas que salen en el inicio ──────────────────────────────────────────────
// Se guardan en este navegador, por cuenta: {idCuenta: [idLista, …]}. Sin elección, solo «Mi lista» (como siempre).
const LISTAS_INICIO = 'tflix.listasInicio';
export function leerListasInicio(almacen, usuarioId) {
    const mapa = leer(almacen, LISTAS_INICIO, {});
    const ids = mapa && typeof mapa === 'object' && !Array.isArray(mapa) ? mapa[String(usuarioId)] : null;
    return Array.isArray(ids) ? ids.filter((id) => Number.isSafeInteger(id)) : null;
}
export function guardarListasInicio(almacen, usuarioId, ids) {
    const mapa = leer(almacen, LISTAS_INICIO, {});
    const limpio = mapa && typeof mapa === 'object' && !Array.isArray(mapa) ? mapa : {};
    limpio[String(usuarioId)] = [...new Set((Array.isArray(ids) ? ids : []).filter((id) => Number.isSafeInteger(id)))];
    escribir(almacen, LISTAS_INICIO, Object.fromEntries(Object.entries(limpio).slice(-20)));
}
// Qué listas se pintan en el inicio y en qué orden (el de la cuenta): las elegidas que existan y tengan títulos; sin elección, «Mi lista».
export function listasParaInicio(listas, seleccion) {
    const todas = Array.isArray(listas) ? listas : [];
    const elegidas = Array.isArray(seleccion) ? todas.filter((l) => seleccion.includes(l.id)) : todas.filter((l) => l.principal);
    return elegidas.filter((l) => Array.isArray(l.elementos) && l.elementos.length > 0);
}

// ── Roles y moderación ─────────────────────────────────────────────────────────
// Roles que manda el servidor: «usuario», «admin» y «superadmin». Aquí solo se decide qué botones enseñar; el servidor vuelve a comprobarlo.
export const esAdminRol = (rol) => rol === 'admin' || rol === 'superadmin';
export const etiquetaRol = (rol) => ({ superadmin: 'Superadmin', admin: 'Administrador' }[rol] ?? null);
export function permisosSobre(yo, objetivo) {
    if (!yo || !objetivo || yo.id === objetivo.id) return { eliminar: false, cambiarRol: false };
    const superadmin = yo.rol === 'superadmin';
    return {
        eliminar: esAdminRol(yo.rol) && objetivo.rol !== 'superadmin' && (objetivo.rol !== 'admin' || superadmin),
        cambiarRol: superadmin && objetivo.rol !== 'superadmin',
    };
}

// Cada persona del chat tiene siempre el mismo color (uno de cuatro, según su id), como en Twitch.
export const colorNombre = (id) => (Number.isSafeInteger(id) ? Math.abs(id) % 4 : 0);

// ── Toasts de avisos instantáneos ──────────────────────────────────────────────
export const INTERVALO_AVISOS_MS = 4000;   // cada cuánto se pregunta por avisos nuevos (solo con la pestaña a la vista)
export const DURACION_TOAST_MS = 6000;
export const MAX_TOASTS = 3;
export const maxIdAviso = (avisos) => (Array.isArray(avisos) ? avisos.reduce((m, a) => (Number.isSafeInteger(a?.id) && a.id > m ? a.id : m), 0) : 0);
// De lo que devuelve el servidor, lo que merece un toast: posterior al último conocido y sin leer, del más viejo al más nuevo.
export const avisosNuevos = (avisos, ultimoId) => (Array.isArray(avisos) ? avisos.filter((a) => Number.isSafeInteger(a?.id) && a.id > ultimoId && !a.leida).sort((a, b) => a.id - b.id) : []);
// Se enseñan como mucho MAX_TOASTS a la vez: al llegar uno más sale el más antiguo; no se repite uno que ya está.
export const agregarToasts = (toasts, nuevos) => {
    const actuales = Array.isArray(toasts) ? toasts : [];
    const sinRepetir = (Array.isArray(nuevos) ? nuevos : []).filter((n) => !actuales.some((t) => t.id === n.id));
    return [...actuales, ...sinRepetir].slice(-MAX_TOASTS);
};
export const etiquetaAccionAviso = (tipo) => ({ seguidor: 'Ver perfil', resena: 'Ver título', recomendacion: 'Ver título', invitacion: 'Ver invitación', sala: 'Unirme a la sala' }[tipo] ?? 'Abrir');

// Asistente: se puede desactivar desde Ajustes. Vive en el navegador (no hace falta tocar la base de datos).
const ASISTENTE = 'tflix.asistente';
export const asistenteActivado = (almacen) => { try { return almacen.getItem(ASISTENTE) !== 'no'; } catch { return true; } };
export const guardarAsistenteActivado = (almacen, activado) => { try { almacen.setItem(ASISTENTE, activado ? 'si' : 'no'); window.dispatchEvent(new Event('tflix-asistente')); } catch { /* sin almacenamiento: vale solo esta vez */ } };

// Elige hasta «cantidad» películas al azar, prefiriendo las que no salieron la vez anterior («azar» se puede sustituir en las pruebas).
export function elegirAleatorias(items, anteriores = [], cantidad = 5, azar = Math.random) {
    const previas = new Set(anteriores);
    const tomar = (lista, maximo) => {
        const candidatas = [...lista];
        const elegidas = [];
        while (elegidas.length < maximo && candidatas.length) elegidas.push(candidatas.splice(Math.floor(azar() * candidatas.length), 1)[0]);
        return elegidas;
    };
    const total = Math.min(cantidad, items.length);
    const elegidas = tomar(items.filter((item) => !previas.has(claveItem(item))), total);
    elegidas.push(...tomar(items.filter((item) => previas.has(claveItem(item))), total - elegidas.length));
    return elegidas;
}

// Volumen del reproductor como estado puro { volumen: 0..1, silenciado }: el componente solo lo aplica al elemento de vídeo.
export const volumenAudible = (estado) => (estado.silenciado ? 0 : estado.volumen);
export function alternarSilencioVideo(estado) {
    if (estado.silenciado || estado.volumen === 0) return { volumen: estado.volumen === 0 ? 1 : estado.volumen, silenciado: false };
    return { ...estado, silenciado: true };
}
export function ajustarVolumenVideo(estado, valor) {
    const volumen = Math.min(1, Math.max(0, Number.isFinite(valor) ? valor : estado.volumen));
    return { volumen, silenciado: volumen > 0 ? false : estado.silenciado };
}

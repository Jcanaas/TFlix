import test from 'node:test';
import assert from 'node:assert/strict';
import * as a from '../resources/js/almacen.js';
import { falloCatalogo, falloReproduccion, mensajeError } from '../resources/js/errores.js';
import { leerVistaPeliculas, parametrosPeliculas } from '../resources/js/filtros-catalogo.js';

const memoria = () => { const d = new Map(); return { getItem: (k) => d.get(k) ?? null, setItem: (k, v) => d.set(k, v), _d: d }; };
const peli = { id: 5, tipo: 'pelicula', titulo: 'Peli', poster: '/a.jpg', fecha_estreno: '2024-01-01' };
const anime = { id: '77', tipo: 'serie', catalogo: 'anime', titulo: 'Anime' };

test('la URL del catálogo conserva género, año, nota y página y descarta valores inválidos', () => {
    const vista = leerVistaPeliculas('?vista=peliculas&pagina=3&genero=28&anio=2024&nota=7.5');
    assert.deepEqual(vista, { activa: true, pagina: 3, filtros: { genero: '28', anio: '2024', nota: '7.5' } });
    assert.equal(parametrosPeliculas(vista.filtros, vista.pagina).toString(), 'pagina=3&genero=28&anio=2024&nota=7.5');
    const invalida = leerVistaPeliculas('?pagina=501&genero=28,35&anio=5000&nota=-1');
    assert.deepEqual(invalida, { activa: false, pagina: 1, filtros: { genero: '', anio: '', nota: '' } });
    assert.equal(parametrosPeliculas(leerVistaPeliculas('?nota=0').filtros, 1).toString(), 'nota=0');
});

test('la bienvenida se omite en visitas siguientes solo si se guarda la preferencia', () => {
    const m = memoria();
    assert.equal(a.debeMostrarBienvenida(m), true);
    m.setItem('tflix.bienvenida', '"true"');
    assert.equal(a.debeMostrarBienvenida(m), true);
    assert.equal(a.guardarBienvenida(m), true);
    assert.equal(a.debeMostrarBienvenida(m), false);
    assert.equal(a.debeMostrarBienvenida(null), true);
});

test('el 90 % requiere una duración válida y no elimina el progreso de otro episodio', () => {
    const m = memoria();
    assert.equal(a.debeMarcarseVisto(89.99, 100), false);
    assert.equal(a.debeMarcarseVisto(90, 100), true);
    for (const invalida of [0, NaN, Infinity, null, '100', -100]) assert.equal(a.debeMarcarseVisto(100, invalida), false);
    a.guardarProgreso(m, { item: anime, temporada: 2, episodio: 1, tiempo: 89, duracion: 100 });
    a.quitarProgreso(m, anime, { temporada: 1, episodio: 1 });
    assert.equal(a.seguirViendo(m).length, 1);
    a.quitarProgreso(m, anime, { temporada: 2, episodio: 1 });
    assert.equal(a.seguirViendo(m).length, 0);
    a.guardarProgreso(m, { item: peli, tiempo: 90, duracion: 100 });
    assert.equal(a.seguirViendo(m).length, 0);
});

test('marcar visto explícitamente es idempotente y distingue los episodios', () => {
    const m = memoria();
    const clave = a.claveItem(anime);
    a.alternarVistoLocal(m, clave, 'T1E2', true);
    a.alternarVistoLocal(m, clave, 'T1E2', true);
    assert.deepEqual(a.obtenerVistos(m), [{ clave, marca: 'T1E2' }]);
    assert.equal(a.esVistoEn(a.obtenerVistos(m), clave), false);
    a.alternarVistoLocal(m, clave, 'T1E2');
    assert.deepEqual(a.obtenerVistos(m), []);
});

test('fuentes: calidad legible y advertencia solo con un número conocido menor de cinco', () => {
    assert.match(a.etiquetaLlana({ calidad: '1080p', nombre: 'AC3' }), /^Buena calidad/);
    assert.match(a.etiquetaLlana({ nombre: 'Un título 4K HEVC' }), /muy alta/);
    assert.match(a.etiquetaLlana({ calidad: '720p' }), /media/);
    assert.match(a.etiquetaLlana({ nombre: 'Un título' }), /sin confirmar/);
    for (const semillas of [null, undefined, -1, 5, 100, '3']) assert.equal(a.fuentePuedeTardar({ semillas }), false);
    for (const semillas of [0, 4]) assert.equal(a.fuentePuedeTardar({ semillas }), true);
});

test('los fallos dan indicaciones distintas y no ofrecen reintento si no ayuda', () => {
    assert.deepEqual(falloCatalogo(404, '', ''), { texto: 'No se encontró lo que buscas. Vuelve atrás y elige otro resultado.', reintento: false });
    assert.match(falloCatalogo(429, '', '').texto, /Espera un minuto/);
    assert.match(falloCatalogo(502, '', '').texto, /Espera un momento/);
    assert.equal(falloCatalogo(503, '', '').reintento, true);
    assert.equal(falloCatalogo(503, 'El catálogo no está configurado.', '').reintento, false);
    assert.equal(falloCatalogo(503, 'Hay un problema de configuración del servidor.', '', 'fuentes').reintento, false);
    assert.match(falloReproduccion(413), /Prueba otra fuente/);
    assert.match(mensajeError(new TypeError(), ''), /Comprueba tu conexión/);
});

test('Mi lista añade, quita y no mezcla anime con TMDB', () => {
    const m = memoria();
    assert.equal(a.alternarLista(m, peli), true);
    assert.equal(a.alternarLista(m, { ...anime, id: 5, tipo: 'pelicula' }), true);
    assert.equal(a.obtenerLista(m).length, 2);
    assert.equal(a.enLista(m, peli), true);
    assert.equal(a.alternarLista(m, peli), false);
    assert.deepEqual(a.obtenerLista(m).map((x) => x.catalogo), ['anime']);
});

test('Mi lista descarta datos manipulados o corruptos y no revienta sin almacenamiento', () => {
    const m = memoria();
    m.setItem('tflix.milista', JSON.stringify([peli, { id: '../x', tipo: 'pelicula', titulo: 'x' }, { id: 1, tipo: 'otro', titulo: 'x' }, null, 'texto']));
    assert.deepEqual(a.obtenerLista(m).map((x) => x.id), [5]);
    m.setItem('tflix.milista', '{no es json');
    assert.deepEqual(a.obtenerLista(m), []);
    const roto = { getItem() { throw new Error('bloqueado'); }, setItem() { throw new Error('bloqueado'); } };
    assert.deepEqual(a.obtenerLista(roto), []);
    assert.doesNotThrow(() => a.alternarLista(roto, peli));
});

test('Seguir viendo ordena por reciente y oculta lo casi terminado o apenas empezado', () => {
    const m = memoria();
    a.guardarProgreso(m, { item: peli, tiempo: 600, duracion: 6000 }, 1000);
    a.guardarProgreso(m, { item: anime, temporada: 1, episodio: 3, tiempo: 120, duracion: 1400 }, 2000);
    a.guardarProgreso(m, { item: { ...peli, id: 6 }, tiempo: 5990, duracion: 6000 }, 3000);   // 99 %: terminada
    a.guardarProgreso(m, { item: { ...peli, id: 7 }, tiempo: 4, duracion: 6000 }, 4000);      // < 10 s
    assert.deepEqual(a.seguirViendo(m).map((e) => e.item.id), ['77', 5]);
    assert.equal(a.obtenerProgreso(m, anime).episodio, '3');
    a.quitarProgreso(m, anime);
    assert.equal(a.obtenerProgreso(m, anime), null);
});

test('guardarProgreso ignora entradas inválidas y limita a 50', () => {
    const m = memoria();
    a.guardarProgreso(m, { item: { id: 'a b', tipo: 'pelicula', titulo: 'x' }, tiempo: 50 });
    a.guardarProgreso(m, { item: peli, tiempo: -1 });
    assert.equal(a.seguirViendo(m).length, 0);
    for (let i = 1; i <= 60; i++) a.guardarProgreso(m, { item: { ...peli, id: i }, tiempo: 100, duracion: 1000 }, i);
    assert.equal(a.seguirViendo(m).length, 50);
    assert.equal(a.seguirViendo(m)[0].item.id, 60);
});

test('mejorFuente toma la primera con referencia y siguienteEpisodio salta al siguiente número', () => {
    assert.equal(a.mejorFuente([{ nombre: 'sin' }, { referencia: ' ' }, { referencia: 'magnet:1' }, { referencia: 'magnet:2' }]).referencia, 'magnet:1');
    assert.equal(a.mejorFuente([]), null);
    assert.equal(a.mejorFuente(undefined), null);
    const eps = [{ numero: 3 }, { numero: 1 }, { numero: 2 }, { numero: 5 }];
    assert.equal(a.siguienteEpisodio(eps, '2').numero, 3);
    assert.equal(a.siguienteEpisodio(eps, 5), null);
    assert.equal(a.siguienteEpisodio(undefined, 1), null);
});

test('urlTrailer y urlFondo solo aceptan valores seguros', () => {
    assert.match(a.urlTrailer('abcDEF_12-3'), /^https:\/\/www\.youtube-nocookie\.com\/embed\/abcDEF_12-3\?autoplay=1&mute=1&controls=0/);
    assert.match(a.urlTrailer('abcDEF_12-3', 'http://127.0.0.1:8001'), /enablejsapi=1&origin=http%3A%2F%2F127\.0\.0\.1%3A8001$/);
    assert.doesNotMatch(a.urlTrailer('abcDEF_12-3', 'javascript:alert(1)'), /origin=/);
    assert.equal(a.urlTrailer('"><script>'), null);
    assert.equal(a.urlTrailer(null), null);
    assert.equal(a.urlFondo('/x1.jpg'), 'https://image.tmdb.org/t/p/w1280/x1.jpg');
    assert.equal(a.urlFondo('//evil.com/x.jpg'), null);
});

test('estadoYoutube entiende los dos formatos de mensaje y descarta lo demás', () => {
    assert.equal(a.estadoYoutube('{"event":"onStateChange","info":1}'), 1);
    assert.equal(a.estadoYoutube({ event: 'infoDelivery', info: { playerState: 0 } }), 0);
    assert.equal(a.estadoYoutube({ event: 'infoDelivery', info: { currentTime: 3 } }), null);
    assert.equal(a.estadoYoutube('no json'), null);
    assert.equal(a.estadoYoutube(null), null);
});

test('mejorFuente evita audio que el navegador no reproduce y salta las ya probadas', () => {
    const fuentes = [
        { nombre: 'Peli 1080p WEB-DL DDP5.1 x264', referencia: 'm1' },
        { nombre: 'Peli 1080p BluRay DTS-HD', referencia: 'm2' },
        { nombre: 'Peli 1080p WEB AAC2.0', referencia: 'm3' },
        { nombre: 'Peli 720p AC3 castellano', referencia: 'm4' },
        { nombre: 'Peli 720p Opus', referencia: 'm5' },
    ];
    assert.equal(a.mejorFuente(fuentes).referencia, 'm3');
    assert.equal(a.mejorFuente(fuentes, ['m3']).referencia, 'm5');
    assert.equal(a.mejorFuente(fuentes, ['m3', 'm5']).referencia, 'm1');   // si no hay compatible, la siguiente mejor
    assert.equal(a.mejorFuente(fuentes, ['m1', 'm2', 'm3', 'm4', 'm5']), null);
    for (const nombre of ['x EAC3 y', 'x E-AC-3 y', 'x DD+ y', 'x DD5.1 y', 'x TrueHD y', 'x Atmos y', 'x.AC3.y']) assert.equal(a.audioIncompatible(nombre), true, nombre);
    for (const nombre of ['x AAC y', 'Daddy Day Care', 'Addams', 'x MP3 y', 'ADDICTED']) assert.equal(a.audioIncompatible(nombre), false, nombre);
});

test('mejorFuente prefiere H.264 1080p a HEVC o 4K, sin romper el orden entre iguales', () => {
    const fuentes = [
        { nombre: 'Inception 2010 2160p AV1 OPUS', referencia: 'a' },
        { nombre: 'Fight Club 1080p BluRay x265 HEVC 10bit AAC', referencia: 'b' },
        { nombre: 'The.Mentalist.S01.720p.WEBRip.x264', referencia: 'c' },
        { nombre: 'Otra 1080p x264 AAC', referencia: 'd' },
    ];
    assert.equal(a.mejorFuente(fuentes).referencia, 'c');
    assert.equal(a.mejorFuente(fuentes, ['c']).referencia, 'd');
    assert.equal(a.mejorFuente(fuentes, ['c', 'd']).referencia, 'a');   // 4K antes que HEVC
    assert.equal(a.mejorFuente([{ nombre: 'Peli H.265 DTS', referencia: 'x' }]).referencia, 'x');
});

test('mejorFuente prefiere castellano aunque necesite más conversión, y si no hay usa el resto', () => {
    const fuentes = [
        { nombre: 'Peli 1080p x264 AAC', idioma: 'desconocido', referencia: 'en' },
        { nombre: 'Peli 2160p HEVC DTS Latino', idioma: 'latino', referencia: 'lat' },
        { nombre: 'Peli 2160p HEVC DTS Castellano', idioma: 'castellano', referencia: 'es4k' },
        { nombre: 'Peli 1080p AC3 Castellano', idioma: 'castellano', referencia: 'es' },
    ];
    assert.equal(a.mejorFuente(fuentes).referencia, 'es');
    assert.equal(a.mejorFuente(fuentes, ['es']).referencia, 'es4k');
    assert.equal(a.mejorFuente(fuentes, ['es', 'es4k']).referencia, 'en');   // ya no queda castellano
});

test('etiquetaPista y pistaCastellano describen y eligen el audio', () => {
    const pistas = [
        { indice: 0, idioma: 'eng', titulo: '', codec: 'eac3', canales: 6 },
        { indice: 1, idioma: 'spa', titulo: 'Español Latino', codec: 'ac3', canales: 6 },
        { indice: 2, idioma: 'spa', titulo: 'Castellano 5.1', codec: 'ac3', canales: 6 },
        { indice: 3, idioma: '', titulo: 'Comentarios del director', codec: 'aac', canales: 2 },
    ];
    assert.equal(a.etiquetaPista(pistas[0]), 'Inglés · EAC3 5.1');
    assert.equal(a.etiquetaPista(pistas[1]), 'Español latino · AC3 5.1');
    assert.equal(a.etiquetaPista(pistas[2]), 'Castellano · AC3 5.1');
    assert.equal(a.etiquetaPista(pistas[3]), 'Idioma sin indicar · AAC 2.0 (Comentarios del director)');
    assert.equal(a.etiquetaPista({ indice: 4, idioma: 'xyz', codec: 'dts', canales: 3 }), 'XYZ · DTS 3 canales');
    assert.equal(a.pistaCastellano(pistas), 2);
    assert.equal(a.pistaCastellano(pistas.slice(0, 2)), null);   // solo latino: no se elige solo
    assert.equal(a.pistaCastellano(undefined), null);
});

test('codecAudioSoportado y audioAConvertir deciden según lo que el navegador dice que reproduce', () => {
    const chrome = (tipo) => (/codecs="(?:mp4a\.40\.2|mp3|opus|vorbis|flac)"/.test(tipo) ? 'probably' : '');
    const safari = (tipo) => (/codecs="(?:mp4a\.40\.2|ac-3|ec-3)"/.test(tipo) ? 'maybe' : '');
    assert.equal(a.codecAudioSoportado('aac', chrome), true);
    assert.equal(a.codecAudioSoportado('AC3', chrome), false);
    assert.equal(a.codecAudioSoportado('ac3', safari), true);   // Safari sí decodifica AC3
    assert.equal(a.codecAudioSoportado('dts', safari), false);
    assert.equal(a.codecAudioSoportado('truehd', chrome), false);
    assert.equal(a.codecAudioSoportado('raro', chrome), false);
    assert.equal(a.codecAudioSoportado('aac', undefined), false);
    assert.equal(a.codecAudioSoportado('aac', () => { throw new Error('x'); }), false);

    const ingles = { indice: 0, idioma: 'eng', titulo: '', codec: 'aac', canales: 2 };
    const castellano = { indice: 1, idioma: 'spa', titulo: '', codec: 'ac3', canales: 6 };
    assert.equal(a.audioAConvertir([ingles, castellano], chrome), 1);           // hay castellano y no es la primera
    assert.equal(a.audioAConvertir([ingles], chrome), null);                    // AAC: directo
    assert.equal(a.audioAConvertir([{ ...ingles, codec: 'dts' }], chrome), 0);  // DTS: convertir
    assert.equal(a.audioAConvertir([{ ...castellano, indice: 0 }], chrome), 0); // castellano primero pero AC3 en Chrome
    assert.equal(a.audioAConvertir([{ ...castellano, indice: 0 }], safari), null);
    assert.equal(a.audioAConvertir([], chrome), null);
});

test('parsearVtt lee tiempos con o sin horas, ids, ajustes, varias líneas y descarta lo inválido', () => {
    const vtt = `WEBVTT

NOTE un comentario

STYLE
::cue { color: red }

1
00:13.000 --> 00:14.500 align:start position:10%
TRECE
con dos líneas

01:02:03.5 --> 01:02:04.25
<i>Con hora</i>

00:20.000 --> 00:19.000
Fin antes que inicio

00:30.000 --> 00:31.000

mal formado --> nada
Sin tiempos válidos
`;
    assert.deepEqual(a.parsearVtt(vtt), [
        { inicio: 13, fin: 14.5, texto: 'TRECE\ncon dos líneas' },
        { inicio: 3723.5, fin: 3724.25, texto: '<i>Con hora</i>' },
    ]);
    assert.deepEqual(a.parsearVtt('WEBVTT\r\n\r\n00:01.000 --> 00:02.000\r\nWindows\r\n'), [{ inicio: 1, fin: 2, texto: 'Windows' }]);
    assert.deepEqual(a.parsearVtt('WEBVTT\n\n00:25.000 --> 00:26.000\nm 0 0 l 10 0 10 10\n\n00:27.000 --> 00:28.000\nMi madre llegó\n\n00:29.000 --> 00:30.000\n3\n\n00:31.000 --> 00:32.000\nm\n'), [{ inicio: 27, fin: 28, texto: 'Mi madre llegó' }, { inicio: 29, fin: 30, texto: '3' }, { inicio: 31, fin: 32, texto: 'm' }]);   // fuera dibujos ASS; una cuenta atrás «3» o una «m» son diálogo
    assert.deepEqual(a.parsearVtt(null), []);
});

test('cuesRelativos rebasa al origen del vídeo y descarta lo ya terminado', () => {
    const cues = [{ inicio: 8, fin: 9, texto: 'pasado' }, { inicio: 9, fin: 11, texto: 'cruza el origen' }, { inicio: 13, fin: 14, texto: 'trece' }];
    assert.deepEqual(a.cuesRelativos(cues, 10), [{ inicio: 0, fin: 1, texto: 'cruza el origen' }, { inicio: 3, fin: 4, texto: 'trece' }]);
    assert.deepEqual(a.cuesRelativos(cues, 0).map((c) => c.inicio), [8, 9, 13]);
    assert.equal(a.claveCue({ inicio: 13.004, texto: 'x' }), a.claveCue({ inicio: 13.001, texto: 'x' }));
    assert.notEqual(a.claveCue({ inicio: 13, texto: 'x' }), a.claveCue({ inicio: 13, texto: 'y' }));
});

test('ventanas de subtítulos: cubren con solape y avisan antes de quedarse sin datos', () => {
    assert.equal(a.ventanaSubs(0), 0); assert.equal(a.ventanaSubs(100), 0); assert.equal(a.ventanaSubs(179), 0);
    assert.equal(a.ventanaSubs(180), 170); assert.equal(a.ventanaSubs(400), 350);
    for (const t of [0, 5, 100, 179.9, 180, 355, 359.9, 360, 1234]) {
        const w = a.ventanaSubs(t);
        assert.ok(w <= t && t < w + 190, `t=${t} cae dentro de la ventana ${w}`);   // el motor devuelve 190 s desde «desde»
    }
    assert.deepEqual(a.ventanasNecesarias(50), [0]);
    assert.deepEqual(a.ventanasNecesarias(150), [0, 170]);   // a menos de 45 s del final se pide ya la siguiente
    assert.deepEqual(a.ventanasNecesarias(185), [170]);
    for (let t = 0; t < 1000; t += 1.7) for (const w of a.ventanasNecesarias(t)) assert.ok(w >= 0);
});

test('etiquetaSubtitulo y subtituloPorDefecto', () => {
    const subs = [
        { indice: 0, idioma: 'eng', titulo: '', codec: 'subrip', texto: true, forzado: false },
        { indice: 1, idioma: 'spa', titulo: 'Español Latino', codec: 'subrip', texto: true, forzado: false },
        { indice: 2, idioma: 'spa', titulo: 'Castellano', codec: 'ass', texto: true, forzado: false },
        { indice: 3, idioma: 'spa', titulo: 'Forzados', codec: 'subrip', texto: true, forzado: true },
        { indice: 4, idioma: 'spa', titulo: '', codec: 'hdmv_pgs_subtitle', texto: false, forzado: false },
    ];
    assert.equal(a.etiquetaSubtitulo(subs[0]), 'Inglés');
    assert.equal(a.etiquetaSubtitulo(subs[1]), 'Español latino');
    assert.equal(a.etiquetaSubtitulo(subs[2]), 'Castellano');
    assert.equal(a.etiquetaSubtitulo(subs[3]), 'Castellano · forzados (Forzados)');
    assert.equal(a.etiquetaSubtitulo(subs[4]), 'Castellano · imagen (recodifica el vídeo)');
    assert.equal(a.subtituloPorDefecto(subs, 'eng'), 2);        // audio en inglés: castellano completo
    assert.equal(a.subtituloPorDefecto(subs, 'spa'), 3);        // audio en español: solo forzados
    assert.equal(a.subtituloPorDefecto(subs.filter((p) => p.indice !== 3), 'spa'), null);
    assert.equal(a.subtituloPorDefecto(subs.filter((p) => p.idioma === 'eng' || !p.texto), 'eng'), null);   // sin castellano de texto
    assert.equal(a.subtituloPorDefecto(undefined, 'eng'), null);
});

test('desfase por subtítulo: se guarda, se limita, se borra con 0 y no revienta con datos rotos', () => {
    const m = memoria();
    assert.equal(a.desfaseSub(m, 77), 0);
    assert.equal(a.guardarDesfaseSub(m, 77, 1.26), 1.3);
    assert.equal(a.guardarDesfaseSub(m, 78, -0.5), -0.5);
    assert.equal(a.desfaseSub(m, 77), 1.3); assert.equal(a.desfaseSub(m, 78), -0.5);
    assert.equal(a.guardarDesfaseSub(m, 77, 9999), 120);
    assert.equal(a.guardarDesfaseSub(m, 77, -9999), -120);
    assert.equal(a.guardarDesfaseSub(m, 77, 0), 0); assert.equal(a.desfaseSub(m, 77), 0);
    m.setItem('tflix.desfases', '{no json'); assert.equal(a.desfaseSub(m, 78), 0);
    m.setItem('tflix.desfases', JSON.stringify({ 5: 'x', 6: 1e9 })); assert.equal(a.desfaseSub(m, 5), 0); assert.equal(a.desfaseSub(m, 6), 120);
    assert.doesNotThrow(() => a.guardarDesfaseSub({ getItem() { throw new Error('x'); }, setItem() { throw new Error('x'); } }, 1, 2));
    for (let i = 1; i <= 150; i++) a.guardarDesfaseSub(m, 1000 + i, 1);
    assert.equal(Object.keys(JSON.parse(m.getItem('tflix.desfases'))).length, 100);
});

test('desplazarCues y textoDesfase', () => {
    const cues = [{ inicio: 1, fin: 3, texto: 'a' }, { inicio: 10, fin: 12, texto: 'b' }];
    assert.deepEqual(a.desplazarCues(cues, 0), cues);
    assert.deepEqual(a.desplazarCues(cues, 2.5).map((c) => [c.inicio, c.fin]), [[3.5, 5.5], [12.5, 14.5]]);
    assert.deepEqual(a.desplazarCues(cues, -2).map((c) => [c.inicio, c.fin]), [[-1, 1], [8, 10]]);   // cuesRelativos recorta luego el inicio negativo
    assert.deepEqual(a.desplazarCues(cues, -5).map((c) => c.texto), ['b']);                        // el que acaba antes de 0 se descarta
    assert.equal(a.textoDesfase(0), 'sin desfase'); assert.equal(a.textoDesfase(1.5), '+1,5 s'); assert.equal(a.textoDesfase(-0.5), '−0,5 s');
});

test('etiquetaOnline resume idioma, nombre, confianza y parecido', () => {
    assert.equal(a.etiquetaOnline({ idioma: 'castellano', release: 'Inception.2010.1080p.BluRay', descargas: 1234, confiable: true, afinidad: 80 }), 'Castellano · Inception.2010.1080p.BluRay · de confianza · 1,2k descargas · mismo lanzamiento');
    assert.equal(a.etiquetaOnline({ idioma: 'latino', release: '', descargas: 7, oidos: true, ia: true, afinidad: 10 }), 'Español latino · sin nombre · para sordos · traducción IA · 7 descargas');
    assert.equal(a.etiquetaOnline({ idioma: 'castellano', release: 'Monster 01', descargas: 0, afinidad: 100, fuente: 'stremio' }), 'Castellano · Monster 01 · mismo lanzamiento');   // sin contador de descargas (Stremio no lo da)
});

test('debeSubtitularSolo: solo con fuente y audio que no son en español y sin subtítulos incrustados', () => {
    const base = { idiomaFuente: 'desconocido', idiomaAudio: 'eng', hayPorDefecto: false, yaElegido: false };
    assert.equal(a.debeSubtitularSolo(base), true);
    assert.equal(a.debeSubtitularSolo({ ...base, idiomaAudio: '' }), true);               // audio sin etiquetar: se asume original
    assert.equal(a.debeSubtitularSolo({ ...base, idiomaAudio: 'spa' }), false);
    assert.equal(a.debeSubtitularSolo({ ...base, idiomaAudio: 'ES' }), false);
    assert.equal(a.debeSubtitularSolo({ ...base, idiomaFuente: 'castellano' }), false);   // la fuente ya va en castellano
    assert.equal(a.debeSubtitularSolo({ ...base, idiomaFuente: 'latino' }), false);
    assert.equal(a.debeSubtitularSolo({ ...base, hayPorDefecto: true }), false);          // ya hay unos incrustados que se activan
    assert.equal(a.debeSubtitularSolo({ ...base, yaElegido: true }), false);              // el usuario ya decidió (incluido «sin subtítulos»)
});

test('subtituloAutomatico elige el primero de Stremio, en castellano y «seguro»; nunca OpenSubtitles ni dudosos', () => {
    const r = [
        { id: 101, fuente: 'opensubtitles', idioma: 'castellano', seguro: true },
        { id: 's0', fuente: 'stremio', idioma: 'castellano', seguro: false },   // etiquetado como el episodio pero sin marca en el nombre
        { id: 's1', fuente: 'stremio', idioma: 'latino', seguro: true },
        { id: 's2', fuente: 'stremio', idioma: 'castellano', seguro: true },
        { id: 's3', fuente: 'stremio', idioma: 'castellano', seguro: true },
    ];
    assert.equal(a.subtituloAutomatico(r).id, 's2');
    assert.equal(a.subtituloAutomatico(r.slice(0, 4).filter((x) => x.id !== 's2')), null);
    assert.equal(a.subtituloAutomatico([{ id: 's9', fuente: 'stremio', idioma: 'castellano' }]), null);   // sin la marca, no se arriesga
    assert.equal(a.subtituloAutomatico([]), null);
    assert.equal(a.subtituloAutomatico(undefined), null);
});

test('trailerVisible oculta el tráiler al arrancar, en pausa y cerca del final', () => {
    assert.deepEqual(a.tiempoYoutube('{"event":"infoDelivery","info":{"currentTime":5.2,"duration":120}}'), { tiempo: 5.2, duracion: 120 });
    assert.deepEqual(a.tiempoYoutube({ event: 'onStateChange', info: 1 }), { tiempo: null, duracion: null });
    assert.deepEqual(a.tiempoYoutube('roto'), { tiempo: null, duracion: null });
    assert.equal(a.trailerVisible({ estado: 1, tiempo: 1, duracion: 120 }), false);
    assert.equal(a.trailerVisible({ estado: 1, tiempo: 4.9, duracion: 120 }), false, 'aún se ve el botón de pausa de YouTube');
    assert.equal(a.trailerVisible({ estado: 1, tiempo: 5, duracion: 120 }), true);
    assert.equal(a.trailerVisible({ estado: 1, tiempo: 10, duracion: 120 }), true);
    assert.equal(a.trailerVisible({ estado: 1, tiempo: 10, duracion: null }), true);
    assert.equal(a.trailerVisible({ estado: 1, tiempo: 117, duracion: 120 }), false);
    assert.equal(a.trailerVisible({ estado: 2, tiempo: 10, duracion: 120 }), false);
    assert.equal(a.trailerVisible({ estado: 1, tiempo: null, duracion: 120 }), false);
});

test('filtros de fuentes: opciones distintas, filtrado y etiqueta', () => {
    const f = [{ nombre: 'A  1080p', idioma: 'castellano', calidad: '1080p' }, { nombre: 'B', idioma: 'Latino', calidad: '720p' }, { nombre: 'C', idioma: 'castellano', calidad: '720p' }, { nombre: 'D' }];
    assert.deepEqual(a.opcionesFiltro(f, 'idioma'), ['castellano', 'latino']);
    assert.deepEqual(a.opcionesFiltro(f, 'calidad'), ['1080p', '720p']);
    assert.deepEqual(a.filtrarFuentes(f, { idioma: 'castellano', calidad: '720p' }).map((x) => x.nombre), ['C']);
    assert.deepEqual(a.filtrarFuentes(f, { idioma: 'latino' }).map((x) => x.nombre), ['B']);
    assert.equal(a.filtrarFuentes(f).length, 4);
    assert.equal(a.etiquetaFuente(f[0]), '1080p · castellano · A 1080p');
    assert.equal(a.etiquetaFuente({}), 'sin nombre');
});

test('elementoLista y rutaDeClave: lo que se manda a la cuenta y cómo se vuelve al título', () => {
    assert.deepEqual(a.elementoLista({ id: '27205', tipo: 'pelicula', catalogo: 'tmdb', titulo: 'Origen', poster: '/abc.jpg', fecha_estreno: '2010-07-16' }),
        { clave: 'tmdb-pelicula-27205', titulo: 'Origen', poster: '/abc.jpg', fecha_estreno: '2010-07-16' });
    const raro = a.elementoLista({ id: '7442', tipo: 'serie', catalogo: 'anime', titulo: 'Monster', poster: 'https://media.kitsu.app/x.jpg?123', fecha_estreno: '' });
    assert.equal(raro.clave, 'anime-serie-7442');
    assert.equal(raro.poster, null);
    assert.equal(raro.fecha_estreno, null);
    assert.equal(a.rutaDeClave('tmdb-pelicula-27205'), '/pelicula/27205');
    assert.equal(a.rutaDeClave('anime-serie-7442'), '/anime/serie/7442');
    assert.equal(a.rutaDeClave('../etc'), null);
    const memoria = new Map([['tflix.milista', JSON.stringify([{ id: '1', tipo: 'pelicula', titulo: 'X' }])]]);
    const almacen = { getItem: (c) => memoria.get(c) ?? null, setItem: (c, v) => memoria.set(c, v) };
    a.vaciarLista(almacen);
    assert.deepEqual(a.obtenerLista(almacen), []);
});

test('urlFoto y textoDuracion', () => {
    assert.equal(a.urlFoto('/abc_1.jpg'), 'https://image.tmdb.org/t/p/w185/abc_1.jpg');
    assert.equal(a.urlFoto('https://malo.example/x.jpg'), null);
    assert.equal(a.urlFoto('/../x.jpg'), null);
    assert.equal(a.urlFoto(null), null);
    assert.equal(a.textoDuracion(148), '2 h 28 min');
    assert.equal(a.textoDuracion(120), '2 h');
    assert.equal(a.textoDuracion(45), '45 min');
    assert.equal(a.textoDuracion(0), null);
    assert.equal(a.textoDuracion(null), null);
});

test('vistos locales: marcar, quitar, validar y episodio', () => {
    const memoria = new Map();
    const almacen = { getItem: (c) => memoria.get(c) ?? null, setItem: (c, v) => memoria.set(c, v) };
    assert.equal(a.marcaEpisodio(2, 5), 'T2E5');
    assert.deepEqual(a.obtenerVistos(almacen), []);
    let v = a.alternarVistoLocal(almacen, 'tmdb-pelicula-1');
    v = a.alternarVistoLocal(almacen, 'tmdb-serie-2', 'T1E3');
    assert.equal(a.esVistoEn(v, 'tmdb-pelicula-1'), true);
    assert.equal(a.esVistoEn(v, 'tmdb-serie-2'), false);   // el episodio no marca la serie entera
    assert.equal(a.esVistoEn(a.obtenerVistos(almacen), 'tmdb-serie-2', 'T1E3'), true);
    v = a.alternarVistoLocal(almacen, 'tmdb-pelicula-1');
    assert.equal(a.esVistoEn(v, 'tmdb-pelicula-1'), false);
    memoria.set('tflix.vistos', JSON.stringify([{ clave: '../x', marca: '' }, { clave: 'tmdb-pelicula-9', marca: 'mala' }, { clave: 'tmdb-pelicula-9' }, null]));
    assert.deepEqual(a.obtenerVistos(almacen), [{ clave: 'tmdb-pelicula-9', marca: '' }]);
    a.vaciarVistos(almacen);
    assert.deepEqual(a.obtenerVistos(almacen), []);
});

test('textoVisitas y textoProximo', () => {
    assert.equal(a.textoVisitas(1), '1 visita');
    assert.equal(a.textoVisitas(0), '0 visitas');
    assert.equal(a.textoVisitas(1234567), '1.234.567 visitas');
    assert.equal(a.textoVisitas(null), null);
    assert.equal(a.textoProximo({ temporada: 3, episodio: 4, nombre: 'Llega', fecha: '2026-12-01' }), 'T3 · E4 «Llega» el 1 de diciembre');
    assert.equal(a.textoProximo({ temporada: 1, episodio: 1, nombre: null, fecha: null }), 'T1 · E1');
    assert.equal(a.textoProximo({ temporada: 1, episodio: 1, nombre: null, fecha: 'mal' }), 'T1 · E1');
    assert.equal(a.textoProximo(null), null);
});

test('ventanaSaltar ofrece la intro fija solo en series con destino válido', () => {
    const base = { duracion: 2400, serie: true };
    assert.deepEqual(a.ventanaSaltar({ ...base, tiempo: 10 }), { tipo: 'intro', destino: 85 });
    assert.deepEqual(a.ventanaSaltar({ ...base, tiempo: 0 }), { tipo: 'intro', destino: 85 });
    assert.equal(a.ventanaSaltar({ ...base, tiempo: 80 }), null);
    assert.equal(a.ventanaSaltar({ ...base, tiempo: 500 }), null);
    assert.equal(a.ventanaSaltar({ ...base, tiempo: 10, serie: false }), null);
    assert.equal(a.ventanaSaltar({ ...base, tiempo: 10, duracion: 120 }), null);
    assert.equal(a.ventanaSaltar({ ...base, tiempo: 10, duracion: null }), null);
    assert.equal(a.ventanaSaltar({ ...base, tiempo: Number.NaN }), null);
});

test('ventanaSaltar usa marcas verificadas y nunca inventa los créditos', () => {
    const base = { duracion: 2400, serie: true };
    assert.equal(a.ventanaSaltar({ ...base, tiempo: 2300 }), null);
    const marcas = { intro: { inicio: 30, fin: 150 }, creditos: { inicio: 2250, fin: 2390 } };
    assert.equal(a.ventanaSaltar({ ...base, tiempo: 10, marcas }), null);
    assert.deepEqual(a.ventanaSaltar({ ...base, tiempo: 30, marcas }), { tipo: 'intro', destino: 150 });
    assert.equal(a.ventanaSaltar({ ...base, tiempo: 148, marcas }), null);
    assert.deepEqual(a.ventanaSaltar({ ...base, tiempo: 2260, marcas }), { tipo: 'creditos', destino: 2390 });
    assert.equal(a.ventanaSaltar({ ...base, tiempo: 2388, marcas }), null);
    assert.equal(a.ventanaSaltar({ ...base, tiempo: 2260, marcas: { creditos: { inicio: 2250, fin: 3000 } } }), null);
    assert.equal(a.ventanaSaltar({ ...base, tiempo: 2260, marcas: { creditos: { inicio: 2250 } } }), null);
});

const serieAjustes = { id: 1399, tipo: 'serie', titulo: 'Serie' };
const pistasEp1 = [{ indice: 0, idioma: 'eng', titulo: '', codec: 'aac' }, { indice: 1, idioma: 'spa', titulo: 'Castellano 5.1', codec: 'ac3' }, { indice: 2, idioma: 'spa', titulo: 'Latino', codec: 'ac3' }];
const pistasEp2 = [{ indice: 0, idioma: 'spa', titulo: 'Latino', codec: 'ac3' }, { indice: 1, idioma: 'eng', titulo: '', codec: 'aac' }, { indice: 2, idioma: 'spa', titulo: 'Castellano 5.1', codec: 'ac3' }];

test('los ajustes de serie se recuerdan por identidad de pista y no por posición', () => {
    const m = memoria();
    assert.deepEqual(a.preferenciasSerie(m, serieAjustes), { audio: null, subtitulo: null, desfase: 0 });
    a.guardarPreferenciaSerie(m, serieAjustes, { audio: pistasEp1[1] });
    const guardado = a.preferenciasSerie(m, serieAjustes);
    assert.equal(a.pistaEquivalente(pistasEp2, guardado.audio), 2);
    assert.equal(a.pistaEquivalente(pistasEp1, guardado.audio), 1);
    assert.equal(a.pistaEquivalente([{ indice: 0, idioma: 'jpn', titulo: '' }], guardado.audio), null);
    assert.equal(a.pistaEquivalente(pistasEp2, null), null);
});

test('si falta la pista exacta se usa otra del mismo idioma sin cambiar castellano por latino', () => {
    const castellano = { idioma: 'spa', titulo: 'castellano', forzado: false };
    assert.equal(a.pistaEquivalente([{ indice: 0, idioma: 'spa', titulo: 'Latino' }, { indice: 3, idioma: 'spa', titulo: 'Spanish 2.0' }], castellano), 3);
    assert.equal(a.pistaEquivalente([{ indice: 0, idioma: 'spa', titulo: 'Latino' }], castellano), null);
});

test('audioInicial aplica la pista recordada o la regla normal', () => {
    const reproduce = () => 'probably';
    const guardada = a.guardarPreferenciaSerie(memoria(), serieAjustes, { audio: pistasEp1[0] }).audio;
    assert.equal(a.audioInicial(pistasEp2, guardada, reproduce), 1);
    assert.equal(a.audioInicial(pistasEp1, guardada, reproduce), null);
    assert.equal(a.audioInicial(pistasEp2, null, reproduce), a.audioAConvertir(pistasEp2, reproduce));
    assert.equal(a.audioInicial(pistasEp2, { idioma: 'jpn', titulo: '', forzado: false }, reproduce), a.audioAConvertir(pistasEp2, reproduce));
});

test('los subtítulos recordados distinguen texto, forzados, ninguno y online', () => {
    const m = memoria();
    const subs = [{ indice: 3, idioma: 'spa', titulo: 'Forzados', forzado: true, texto: true }, { indice: 4, idioma: 'spa', titulo: 'Completos', forzado: false, texto: true }];
    a.guardarPreferenciaSerie(m, serieAjustes, { subtitulo: { tipo: 'texto', pista: subs[1] } });
    const texto = a.preferenciasSerie(m, serieAjustes).subtitulo;
    assert.equal(a.pistaEquivalente([...subs].reverse().map((s, i) => ({ ...s, indice: i })), texto, { texto: true }), 0);
    assert.equal(a.pistaEquivalente([{ indice: 0, idioma: 'spa', titulo: 'Completos', forzado: false, texto: false }], texto, { texto: true }), null);
    assert.equal(a.guardarPreferenciaSerie(m, serieAjustes, { subtitulo: 'ninguno' }).subtitulo, 'ninguno');
    assert.equal(a.guardarPreferenciaSerie(m, serieAjustes, { subtitulo: 'online' }).subtitulo, 'online');
    assert.equal(a.preferenciasSerie(m, serieAjustes).audio, null);
});

test('la sincronía recordada se acota, las películas no guardan nada y lo manipulado se ignora', () => {
    const m = memoria();
    assert.equal(a.guardarPreferenciaSerie(m, serieAjustes, { desfase: 999 }).desfase, 120);
    assert.equal(a.guardarPreferenciaSerie(m, serieAjustes, { desfase: -1.26 }).desfase, -1.3);
    assert.deepEqual(a.guardarPreferenciaSerie(m, peli, { desfase: 2 }), { audio: null, subtitulo: null, desfase: 0 });
    assert.equal(m._d.has('tflix.preferencias') && Object.keys(JSON.parse(m._d.get('tflix.preferencias'))).length, 1);
    m.setItem('tflix.preferencias', JSON.stringify({ 'tmdb-serie-1399': { audio: 'x', subtitulo: 7, desfase: 'a' } }));
    assert.deepEqual(a.preferenciasSerie(m, serieAjustes), { audio: null, subtitulo: null, desfase: 0 });
    m.setItem('tflix.preferencias', '{no json');
    assert.deepEqual(a.preferenciasSerie(m, serieAjustes), { audio: null, subtitulo: null, desfase: 0 });
});

test('solo se conservan los ajustes de las 100 series más recientes', () => {
    const m = memoria();
    for (let i = 1; i <= 105; i++) a.guardarPreferenciaSerie(m, { id: i, tipo: 'serie', titulo: 'S' }, { desfase: 1 });
    assert.equal(Object.keys(JSON.parse(m._d.get('tflix.preferencias'))).length, 100);
    assert.equal(a.preferenciasSerie(m, { id: 1, tipo: 'serie', titulo: 'S' }).desfase, 0);
    assert.equal(a.preferenciasSerie(m, { id: 105, tipo: 'serie', titulo: 'S' }).desfase, 1);
});

test('debeSubtitularSolo respeta «ya elegido» y puede forzar los subtítulos online recordados', () => {
    const base = { idiomaFuente: 'castellano', idiomaAudio: 'spa', hayPorDefecto: true };
    assert.equal(a.debeSubtitularSolo({ ...base, yaElegido: false }), false);
    assert.equal(a.debeSubtitularSolo({ ...base, yaElegido: false, forzarOnline: true }), true);
    assert.equal(a.debeSubtitularSolo({ ...base, yaElegido: true, forzarOnline: true }), false);
});

test('la velocidad solo admite los valores del selector y se recuerda', () => {
    const m = memoria();
    assert.equal(a.velocidadGuardada(m), 1);
    assert.equal(a.guardarVelocidad(m, 1.5), 1.5);
    assert.equal(a.velocidadGuardada(m), 1.5);
    assert.equal(a.guardarVelocidad(m, 5), 1);
    m.setItem('tflix.velocidad', '3');
    assert.equal(a.velocidadGuardada(m), 1);
    assert.equal(a.textoVelocidad(0.75), '0,75×');
    assert.equal(a.textoVelocidad(2), '2×');
});

test('posicionMiniatura elige tira y fotograma y rechaza valores imposibles', () => {
    assert.deepEqual(a.posicionMiniatura(0, 3000), { ventana: 0, columna: 0 });
    assert.deepEqual(a.posicionMiniatura(119.9, 3000), { ventana: 0, columna: 11 });
    assert.deepEqual(a.posicionMiniatura(120, 3000), { ventana: 1, columna: 0 });
    assert.deepEqual(a.posicionMiniatura(3500, 3000), { ventana: 25, columna: 0 });
    assert.deepEqual(a.posicionMiniatura(-5, 3000), { ventana: 0, columna: 0 });
    assert.equal(a.posicionMiniatura(10, 0), null);
    assert.equal(a.posicionMiniatura(Number.NaN, 100), null);
    assert.equal(a.posicionMiniatura(10, null), null);
});

test('textoTamano da tamaños legibles en castellano', () => {
    assert.equal(a.textoTamano(0), '0 B');
    assert.equal(a.textoTamano(900), '900 B');
    assert.equal(a.textoTamano(8192), '8 KB');
    assert.equal(a.textoTamano(1536), '1,5 KB');
    assert.equal(a.textoTamano(1.5 * 1024 ** 3), '1,5 GB');
    assert.equal(a.textoTamano(250 * 1024 ** 2), '250 MB');
    assert.equal(a.textoTamano(-1), '—');
    assert.equal(a.textoTamano(Number.NaN), '—');
    assert.equal(a.textoTamano(null), '—');
});

test('los avisos se redactan en castellano y llevan a un destino válido', () => {
    const seguidor = { tipo: 'seguidor', actor: { id: 4, name: 'Ana' } };
    const resena = { tipo: 'resena', clave: 'tmdb-pelicula-27205', titulo: 'Origen', actor: { id: 4, name: 'Ana' } };
    assert.equal(a.textoAviso(seguidor), 'Ana te ha empezado a seguir');
    assert.equal(a.textoAviso(resena), 'Ana ha reseñado «Origen»');
    assert.equal(a.textoAviso({ ...resena, titulo: null }), 'Ana ha reseñado «un título»');
    assert.equal(a.textoAviso({ tipo: 'otro' }), 'Alguien ha hecho algo nuevo');
    assert.equal(a.rutaAviso(seguidor), '/perfil/4');
    assert.equal(a.rutaAviso(resena), '/pelicula/27205');
    assert.equal(a.rutaAviso({ ...resena, clave: 'rara' }), '/perfil/4');
    assert.equal(a.rutaAviso({ tipo: 'seguidor', actor: {} }), null);
    assert.equal(a.textoContador(0), '');
    assert.equal(a.textoContador(3), '3');
    assert.equal(a.textoContador(10), '9+');
    assert.equal(a.textoContador(-1), '');
    assert.equal(a.textoContador('2'), '');
});

test('los textos de comentarios y «me gusta» concuerdan en número', () => {
    assert.equal(a.textoComentarios(0), 'Comentar');
    assert.equal(a.textoComentarios(1), '1 comentario');
    assert.equal(a.textoComentarios(5), '5 comentarios');
    assert.equal(a.textoComentarios(-2), 'Comentar');
    assert.equal(a.textoComentarios(undefined), 'Comentar');
    assert.equal(a.textoMeGusta(0), 'Me gusta');
    assert.equal(a.textoMeGusta(12), 'Me gusta · 12');
    assert.equal(a.textoMeGusta('3'), 'Me gusta');
});

test('las invitaciones a listas y la lista de colaboradores se redactan bien', () => {
    assert.equal(a.textoAviso({ tipo: 'invitacion', titulo: 'Para ver en pareja', actor: { name: 'Ana' } }), 'Ana te ha invitado a la lista «Para ver en pareja»');
    assert.equal(a.textoAviso({ tipo: 'invitacion', actor: { name: 'Ana' } }), 'Ana te ha invitado a la lista «sin nombre»');
    assert.equal(a.rutaAviso({ tipo: 'invitacion', actor: { id: 3 } }), '/perfil/3');   // la campana lo cambia por tu propio perfil, donde se aceptan
    const c = (name, estado = 'aceptada') => ({ name, estado });
    assert.equal(a.textoColaboradores([]), '');
    assert.equal(a.textoColaboradores(undefined), '');
    assert.equal(a.textoColaboradores([c('Ana')]), 'Ana');
    assert.equal(a.textoColaboradores([c('Ana'), c('Beto')]), 'Ana y Beto');
    assert.equal(a.textoColaboradores([c('Ana'), c('Beto'), c('Carla')]), 'Ana, Beto y 1 más');
    assert.equal(a.textoColaboradores([c('Ana'), c('Beto'), c('Carla'), c('Dani')]), 'Ana, Beto y 2 más');
    assert.equal(a.textoColaboradores([c('Ana'), c('Beto', 'pendiente')]), 'Ana', 'las invitaciones sin aceptar no cuentan');
    assert.equal(a.textoColaboradores([c('Beto', 'pendiente')]), '');
});

test('una recomendación se redacta y lleva al título', () => {
    const r = { tipo: 'recomendacion', clave: 'tmdb-pelicula-27205', titulo: 'Origen', actor: { id: 4, name: 'Ana' } };
    assert.equal(a.textoAviso(r), 'Ana te recomienda «Origen»');
    assert.equal(a.textoAviso({ ...r, titulo: null }), 'Ana te recomienda «un título»');
    assert.equal(a.rutaAviso(r), '/pelicula/27205');
    assert.equal(a.rutaAviso({ ...r, clave: 'rara' }), '/perfil/4');
});

test('posicionEsperada avanza con el reloj del servidor solo si el anfitrión no está en pausa', () => {
    assert.equal(a.posicionEsperada({ tiempo: 100, pausado: true, actualizado: 1000, ahora: 9000 }), 100);
    assert.equal(a.posicionEsperada({ tiempo: 100, pausado: false, actualizado: 1000, ahora: 4500 }), 103.5);
    assert.equal(a.posicionEsperada({ tiempo: 100, pausado: false, actualizado: 5000, ahora: 4000 }), 100, 'un reloj que va hacia atrás no resta');
    assert.equal(a.posicionEsperada({ tiempo: 100, pausado: false }), 100);
    assert.equal(a.posicionEsperada(null), null);
    assert.equal(a.posicionEsperada({ tiempo: 'x', pausado: false }), null);
});

test('ajusteSala salta solo con más de 1,5 s de diferencia y copia la pausa del anfitrión', () => {
    const base = { esperada: 100, actual: 100, pausadoSala: false, pausadoLocal: false };
    assert.deepEqual(a.ajusteSala(base), { saltarA: null, accion: null });
    assert.deepEqual(a.ajusteSala({ ...base, actual: 98.6 }), { saltarA: null, accion: null }, '1,4 s se tolera');
    assert.deepEqual(a.ajusteSala({ ...base, actual: 98.5 }), { saltarA: null, accion: null }, 'justo en el umbral se tolera');
    assert.deepEqual(a.ajusteSala({ ...base, actual: 98.4 }), { saltarA: 100, accion: null });
    assert.deepEqual(a.ajusteSala({ ...base, actual: 130 }), { saltarA: 100, accion: null }, 'también si va adelantado');
    assert.deepEqual(a.ajusteSala({ ...base, pausadoSala: true }), { saltarA: null, accion: 'pausar' });
    assert.deepEqual(a.ajusteSala({ ...base, pausadoLocal: true }), { saltarA: null, accion: 'reproducir' });
    assert.deepEqual(a.ajusteSala({ ...base, esperada: -3, actual: 10 }), { saltarA: 0, accion: null }, 'nunca salta a un segundo negativo');
    assert.deepEqual(a.ajusteSala({ ...base, actual: Number.NaN }), { saltarA: null, accion: null });
    assert.deepEqual(a.ajusteSala({ ...base, esperada: null }), { saltarA: null, accion: null });
    assert.equal(a.textoAviso({ tipo: 'sala', titulo: 'Origen', actor: { name: 'Ana' } }), 'Ana te invita a ver «Origen» juntos');
});

test('la URL del tráiler no lleva lista de reproducción: con «playlist» YouTube dibuja sus botones de anterior, pausa y siguiente', () => {
    const url = a.urlTrailer('abcdefghijk', 'http://127.0.0.1:8000');
    assert.ok(url.includes('controls=0') && url.includes('autoplay=1') && url.includes('mute=1'));
    assert.ok(!/playlist|loop=/.test(url), url);
});

test('alturaBanner acota entre 20 y 60 y usa 38 si no hay valor', () => {
    assert.equal(a.alturaBanner(null), 38);
    assert.equal(a.alturaBanner(undefined), 38);
    assert.equal(a.alturaBanner(''), 38);
    assert.equal(a.alturaBanner('abc'), 38);
    assert.equal(a.alturaBanner(45), 45);
    assert.equal(a.alturaBanner('52'), 52);
    assert.equal(a.alturaBanner(5), 20);
    assert.equal(a.alturaBanner(99), 60);
    assert.equal(a.alturaBanner(30.6), 31);
});

test('tiempoRelativo dice cuánto hace en castellano, con fechas del servidor en UTC', () => {
    const ahora = Date.parse('2026-11-24T12:00:00Z');
    assert.equal(a.tiempoRelativo('2026-11-24 11:59:40', ahora), 'ahora mismo');
    assert.equal(a.tiempoRelativo('2026-11-24 11:55:00', ahora), 'hace 5 min');
    assert.equal(a.tiempoRelativo('2026-11-24 09:00:00', ahora), 'hace 3 h');
    assert.equal(a.tiempoRelativo('2026-11-23 10:00:00', ahora), 'ayer');
    assert.equal(a.tiempoRelativo('2026-11-20 12:00:00', ahora), 'hace 4 días');
    assert.match(a.tiempoRelativo('2026-10-12 12:00:00', ahora), /^12 de octubre$/);
    assert.match(a.tiempoRelativo('2025-03-02T12:00:00Z', ahora), /^2 de marzo de 2025$/);
    assert.equal(a.tiempoRelativo('2026-11-24T12:30:00Z', ahora), 'ahora mismo', 'un reloj adelantado no da tiempos negativos');
    assert.equal(a.tiempoRelativo('rara', ahora), '');
    assert.equal(a.tiempoRelativo(null, ahora), '');
});

test('la actividad de amigos se filtra y se agrupa por días sin grupos vacíos', () => {
    const ahora = new Date(2026, 10, 24, 15, 0, 0).getTime();   // 24/11/2026 en hora local
    const f = (d, h) => new Date(2026, 10, d, h).toISOString();
    const act = [{ tipo: 'resena', fecha: f(24, 14), clave: 'a' }, { tipo: 'lista', fecha: f(24, 1), clave: 'b' }, { tipo: 'resena', fecha: f(23, 20), clave: 'c' },
        { tipo: 'lista', fecha: f(20, 10), clave: 'd' }, { tipo: 'resena', fecha: f(1, 10), clave: 'e' }, { tipo: 'lista', fecha: 'rara', clave: 'f' }];
    assert.deepEqual(a.agruparActividad(act, ahora).map((g) => [g.titulo, g.items.map((s) => s.clave).join('')]), [['Hoy', 'ab'], ['Ayer', 'c'], ['Esta semana', 'd'], ['Antes', 'ef']]);
    assert.deepEqual(a.agruparActividad(a.filtrarActividad(act, 'lista'), ahora).map((g) => g.titulo), ['Hoy', 'Esta semana', 'Antes']);
    assert.deepEqual(a.agruparActividad([], ahora), []);
    assert.deepEqual(a.agruparActividad(null, ahora), []);
    assert.equal(a.filtrarActividad(act, 'todo').length, 6);
    assert.equal(a.filtrarActividad(act, 'resena').length, 3);
    assert.deepEqual(a.filtrarActividad(null, 'todo'), []);
});

test('urlPosterPequeno solo admite pósteres de TMDB o Kitsu', () => {
    assert.equal(a.urlPosterPequeno('/abc.jpg'), 'https://image.tmdb.org/t/p/w185/abc.jpg');
    assert.equal(a.urlPosterPequeno('https://media.kitsu.app/anime/poster_images/1/small.jpg'), 'https://media.kitsu.app/anime/poster_images/1/small.jpg');
    for (const malo of ['javascript:alert(1)', 'https://otro.test/a.jpg', '/../x.jpg', '', null, 5]) assert.equal(a.urlPosterPequeno(malo), null, String(malo));
});

test('las listas del inicio se recuerdan por cuenta y sin elección sale solo «Mi lista»', () => {
    const m = memoria();
    assert.equal(a.leerListasInicio(m, 1), null);
    a.guardarListasInicio(m, 1, [10, 12, 12, 'x', 3.5]);
    assert.deepEqual(a.leerListasInicio(m, 1), [10, 12]);
    assert.equal(a.leerListasInicio(m, 2), null, 'cada cuenta tiene la suya');
    a.guardarListasInicio(m, 1, []);
    assert.deepEqual(a.leerListasInicio(m, 1), [], 'elegir ninguna es una elección');
    m.setItem('tflix.listasInicio', '{roto');
    assert.equal(a.leerListasInicio(m, 1), null);
    m.setItem('tflix.listasInicio', JSON.stringify({ 1: 'no es lista' }));
    assert.equal(a.leerListasInicio(m, 1), null);

    const el = (n) => Array.from({ length: n }, (_, i) => ({ clave: `tmdb-pelicula-${i}` }));
    const listas = [{ id: 1, principal: true, elementos: el(2) }, { id: 2, principal: false, elementos: el(3) }, { id: 3, principal: false, elementos: [] }, { id: 4, principal: false, elementos: el(1) }];
    assert.deepEqual(a.listasParaInicio(listas, null).map((l) => l.id), [1], 'sin elección: solo Mi lista');
    assert.deepEqual(a.listasParaInicio(listas, [4, 2]).map((l) => l.id), [2, 4], 'siguen el orden de la cuenta');
    assert.deepEqual(a.listasParaInicio(listas, [3]).map((l) => l.id), [], 'una lista vacía no se pinta');
    assert.deepEqual(a.listasParaInicio(listas, [99, 1]).map((l) => l.id), [1], 'una lista borrada se ignora');
    assert.deepEqual(a.listasParaInicio(listas, []).map((l) => l.id), []);
    assert.deepEqual(a.listasParaInicio(null, null), []);
});

test('permisosSobre: qué puede hacer cada rol con cada persona', () => {
    const u = (id, rol) => ({ id, rol });
    assert.deepEqual(a.permisosSobre(u(1, 'usuario'), u(2, 'usuario')), { eliminar: false, cambiarRol: false });
    assert.deepEqual(a.permisosSobre(u(1, 'admin'), u(2, 'usuario')), { eliminar: true, cambiarRol: false });
    assert.deepEqual(a.permisosSobre(u(1, 'admin'), u(2, 'admin')), { eliminar: false, cambiarRol: false }, 'un admin no toca a otro admin');
    assert.deepEqual(a.permisosSobre(u(1, 'admin'), u(2, 'superadmin')), { eliminar: false, cambiarRol: false });
    assert.deepEqual(a.permisosSobre(u(1, 'superadmin'), u(2, 'usuario')), { eliminar: true, cambiarRol: true });
    assert.deepEqual(a.permisosSobre(u(1, 'superadmin'), u(2, 'admin')), { eliminar: true, cambiarRol: true });
    assert.deepEqual(a.permisosSobre(u(1, 'superadmin'), u(1, 'superadmin')), { eliminar: false, cambiarRol: false }, 'ni a sí mismo');
    assert.deepEqual(a.permisosSobre(null, u(2, 'usuario')), { eliminar: false, cambiarRol: false });
    assert.deepEqual(a.permisosSobre(u(1, 'superadmin'), null), { eliminar: false, cambiarRol: false });
    assert.equal(a.etiquetaRol('superadmin'), 'Superadmin');
    assert.equal(a.etiquetaRol('admin'), 'Administrador');
    assert.equal(a.etiquetaRol('usuario'), null);
    assert.equal(a.etiquetaRol(undefined), null);
    assert.deepEqual(['usuario', 'admin', 'superadmin', undefined].map(a.esAdminRol), [false, true, true, false]);
});

test('colorNombre da siempre el mismo color (0 a 3) a cada persona del chat', () => {
    assert.deepEqual([1, 2, 3, 4, 5, 6].map(a.colorNombre), [1, 2, 3, 0, 1, 2]);
    assert.equal(a.colorNombre(7), a.colorNombre(7));
    assert.deepEqual([null, undefined, 'x', 1.5, -5].map(a.colorNombre), [0, 0, 0, 0, 1]);
});

test('avisosNuevos y agregarToasts: solo lo posterior y sin leer, sin repetir y con tope de tres', () => {
    const av = (id, leida = false) => ({ id, leida, tipo: 'seguidor' });
    assert.equal(a.maxIdAviso([av(3), av(9), av(5)]), 9);
    assert.equal(a.maxIdAviso([]), 0);
    assert.equal(a.maxIdAviso(null), 0);
    assert.equal(a.maxIdAviso([{ id: 'x' }, null]), 0);
    assert.deepEqual(a.avisosNuevos([av(7), av(5), av(6, true), av(4)], 4).map((x) => x.id), [5, 7], 'sin leer, posteriores y de viejo a nuevo');
    assert.deepEqual(a.avisosNuevos([av(1), av(2)], 2), []);
    assert.deepEqual(a.avisosNuevos(null, 0), []);
    assert.deepEqual(a.agregarToasts([av(1)], [av(1), av(2)]).map((x) => x.id), [1, 2], 'no se repite uno que ya está');
    assert.deepEqual(a.agregarToasts([av(1), av(2), av(3)], [av(4)]).map((x) => x.id), [2, 3, 4], 'tope de tres: sale el más antiguo');
    assert.deepEqual(a.agregarToasts([], [av(1), av(2), av(3), av(4), av(5)]).map((x) => x.id), [3, 4, 5]);
    assert.deepEqual(a.agregarToasts(null, null), []);
    assert.equal(a.INTERVALO_AVISOS_MS, 4000);
});

test('cada tipo de aviso tiene una acción clara en el toast', () => {
    assert.deepEqual(['seguidor', 'resena', 'recomendacion', 'invitacion', 'sala', 'otro'].map(a.etiquetaAccionAviso),
        ['Ver perfil', 'Ver título', 'Ver título', 'Ver invitación', 'Unirme a la sala', 'Abrir']);
});

test('elegirAleatorias elige hasta cinco, sin duplicados, y prefiere las que no salieron la vez anterior', () => {
    const items = Array.from({ length: 8 }, (_, i) => ({ id: i + 1, tipo: 'pelicula', titulo: `P${i + 1}` }));
    const cero = () => 0;
    const primera = a.elegirAleatorias(items, [], 5, cero);
    assert.deepEqual(primera.map((x) => x.id), [1, 2, 3, 4, 5]);
    const segunda = a.elegirAleatorias(items, primera.map(a.claveItem), 5, cero);
    assert.deepEqual(segunda.map((x) => x.id), [6, 7, 8, 1, 2], 'primero las nuevas y, si faltan, repite las anteriores');
    assert.equal(new Set(segunda.map(a.claveItem)).size, 5);
});

test('elegirAleatorias con pocas películas devuelve las que haya y con la lista vacía, ninguna', () => {
    const dos = [{ id: 1, tipo: 'pelicula' }, { id: 2, tipo: 'pelicula' }];
    assert.equal(a.elegirAleatorias(dos, [], 5).length, 2);
    assert.deepEqual(a.elegirAleatorias([], [], 5), []);
});

test('el silencio alterna sin perder el volumen y recupera el sonido si estaba a cero', () => {
    assert.deepEqual(a.alternarSilencioVideo({ volumen: 0.6, silenciado: false }), { volumen: 0.6, silenciado: true });
    assert.deepEqual(a.alternarSilencioVideo({ volumen: 0.6, silenciado: true }), { volumen: 0.6, silenciado: false });
    assert.deepEqual(a.alternarSilencioVideo({ volumen: 0, silenciado: false }), { volumen: 1, silenciado: false }, 'con el volumen a cero, pulsar silencio sube a 1');
    assert.deepEqual(a.alternarSilencioVideo({ volumen: 0, silenciado: true }), { volumen: 1, silenciado: false });
});

test('ajustar el volumen lo acota entre 0 y 1, quita el silencio al subirlo y lo mantiene al llegar a 0', () => {
    assert.deepEqual(a.ajustarVolumenVideo({ volumen: 0.5, silenciado: true }, 0.3), { volumen: 0.3, silenciado: false });
    assert.deepEqual(a.ajustarVolumenVideo({ volumen: 0.5, silenciado: false }, 2), { volumen: 1, silenciado: false });
    assert.deepEqual(a.ajustarVolumenVideo({ volumen: 0.5, silenciado: false }, -1), { volumen: 0, silenciado: false });
    assert.deepEqual(a.ajustarVolumenVideo({ volumen: 0.5, silenciado: true }, 0), { volumen: 0, silenciado: true });
    assert.deepEqual(a.ajustarVolumenVideo({ volumen: 0.5, silenciado: false }, Number.NaN), { volumen: 0.5, silenciado: false });
});

test('el volumen audible es cero con el silencio puesto y el volumen en caso contrario', () => {
    assert.equal(a.volumenAudible({ volumen: 0.7, silenciado: true }), 0);
    assert.equal(a.volumenAudible({ volumen: 0.7, silenciado: false }), 0.7);
});

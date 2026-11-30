import http from 'node:http'
import { spawn } from 'node:child_process'
import { randomBytes, timingSafeEqual } from 'node:crypto'
import { mkdtempSync, rmSync, readdirSync, lstatSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, extname, basename } from 'node:path'
import { validarMagnet, validarTorrent } from './metadatos.js'
import { crearAlmacen } from './almacen.js'

const TIPOS = { '.mp4': 'video/mp4', '.webm': 'video/webm', '.mkv': 'video/x-matroska', '.m4v': 'video/mp4', '.avi': 'video/x-msvideo', '.mov': 'video/quicktime' }
const MAX_CUERPO = 1024 * 1024
const TTL = 5 * 60 * 1000
const NUM = '(?:0|[1-9]\\d{0,5})(?:\\.\\d{1,3})?'   // segundos, con hasta 3 decimales
const SUBS_TEXTO = new Set(['subrip', 'srt', 'ass', 'ssa', 'mov_text', 'webvtt', 'text', 'microdvd', 'subviewer', 'sami'])   // convertibles a WebVTT
const MINIATURA = { ventana: 120, cada: 10, ancho: 160, alto: 90, maximoBytes: 524288, cache: 40 }   // una tira de 12 fotogramas por ventana de 2 minutos
const PREFIJO_CARPETA = 'tflix-stream-'
const CARPETA_MOTOR = /^tflix-stream-[A-Za-z0-9]{6}$/
const VENTANA_SUBS = 180   // segundos de subtítulos que se extraen por petición: no se lee el archivo entero

function buscarEpisodio (videos, episodio) {
  if (!Number.isSafeInteger(episodio) || episodio < 0) return null
  const variantes = [...new Set([String(episodio), String(episodio).padStart(2, '0'), String(episodio).padStart(3, '0')])]
  const coincidencias = videos.filter(video => {
    const nombre = video.archivo.name.replace(/\.[^.]+$/, '')
    return variantes.some(numero => {
      const limite = '(?=$|[^0-9])'
      const patrones = [
        new RegExp(`(?:^|[^a-z0-9])s\\d{1,2}[ ._-]*e0?${numero}${limite}`, 'i'),
        new RegExp(`(?:^|[^a-z0-9])(?:episode|ep)?[ ._-]*0?${numero}${limite}`, 'i'),
        new RegExp(`(?:\\[|\\(|\\{)0?${numero}(?:\\]|\\)|\\})`)
      ]
      return patrones.some(patron => patron.test(nombre))
    })
  })
  return coincidencias.length === 1 ? coincidencias[0] : null
}

export function crearMotor ({ secreto, Cliente, trackersPermitidos = [], ttl = TTL, espera = 180000, maxSesiones = Infinity, lanzar = spawn, ffmpeg = 'ffmpeg', ffprobe = 'ffprobe', directorioBase = tmpdir(), inactividadMinima = 10 * 60 * 1000 }) {
  if (!/^[a-f0-9]{64,128}$/.test(secreto ?? '')) throw Error('Se requiere un secreto hexadecimal de 32 a 64 bytes')
  const sesiones = new Map(); const limpiezas = new Set(); const hashesActivos = new Set(); let cerrando = false; let pendientes = 0
  const cliente = new Cliente({ dht: false, lsd: false, utPex: false, natUpnp: false, natPmp: false, webSeeds: false, maxConns: 30 })
  cliente.on('error', () => { for (const sesion of sesiones.values()) sesion.estado = 'error' })
  const borrar = (s) => {
    if (!sesiones.delete(s.id)) return
    clearTimeout(s.temporizador)
    for (const flujo of [...s.flujos, ...s.internos, ...s.conversiones]) flujo.destroy()
    const limpieza = new Promise(resolve => {
      const terminar = () => { try { rmSync(s.directorio, { recursive: true, force: true }) } catch {}; if (s.infoHash) hashesActivos.delete(s.infoHash); resolve() }
      if (!s.torrent) return terminar()
      try { cliente.remove(s.torrent, { destroyStore: true }, terminar) } catch { terminar() }
    })
    limpiezas.add(limpieza); limpieza.then(() => limpiezas.delete(limpieza))
  }
  const tocar = (s) => {
    clearTimeout(s.temporizador)
    s.temporizador = setTimeout(() => borrar(s), ttl)
    s.temporizador.unref()
  }
  const responder = (res, codigo, objeto) => {
    if (res.headersSent) return res.destroy()
    res.writeHead(codigo, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff' })
    res.end(JSON.stringify(objeto))
  }
  // Sirve el vídeo por rangos HTTP (lo usan el navegador, vía Laravel, y ffmpeg, vía el servidor interno). Las lecturas internas de
  // ffmpeg no cuentan para el límite de flujos del navegador: una sola conversión abre varias y bloqueaba las peticiones siguientes.
  const servirRango = (req, res, s, video, interno = false) => {
    const longitud = video.archivo.length; let inicio = 0; let fin = longitud - 1; const rango = req.headers.range
    if (rango !== undefined) {
      const m = /^bytes=(\d*)-(\d*)$/.exec(rango)
      if (!m || (!m[1] && !m[2])) { res.writeHead(416, { 'Content-Range': `bytes */${longitud}` }); return res.end() }
      if (!m[1]) { const sufijo = Number(m[2]); if (!Number.isSafeInteger(sufijo) || sufijo < 1) { res.writeHead(416, { 'Content-Range': `bytes */${longitud}` }); return res.end() } inicio = Math.max(0, longitud - sufijo) } else { inicio = Number(m[1]); if (m[2]) fin = Number(m[2]) }
      if (!Number.isSafeInteger(inicio) || !Number.isSafeInteger(fin) || inicio >= longitud || fin < inicio) { res.writeHead(416, { 'Content-Range': `bytes */${longitud}` }); return res.end() }
      fin = Math.min(fin, longitud - 1)
    }
    let flujo
    try { flujo = video.archivo.createReadStream({ start: inicio, end: fin }) } catch { return responder(res, 503, { error: 'flujo no disponible' }) }
    const conjunto = interno ? s.internos : s.flujos
    conjunto.add(flujo)
    const limpiar = () => { conjunto.delete(flujo); flujo.destroy() }
    res.on('close', limpiar); flujo.on('error', () => res.destroy()); flujo.on('data', () => { tocar(s); res.setTimeout(espera) })
    res.setTimeout(espera, () => res.destroy())
    const cabeceras = { 'Content-Type': video.tipo, 'Content-Length': fin - inicio + 1, 'Accept-Ranges': 'bytes', 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff', 'Content-Disposition': 'inline' }
    if (rango !== undefined) cabeceras['Content-Range'] = `bytes ${inicio}-${fin}/${longitud}`
    res.writeHead(rango === undefined ? 200 : 206, cabeceras); flujo.pipe(res)
  }

  // Servidor interno solo en 127.0.0.1 para que ffmpeg lea el vídeo por rangos (y pueda saltar a un minuto) sin conocer el
  // secreto: cada conversión recibe una ficha aleatoria de un solo uso que se borra al terminar.
  const fichas = new Map()
  const interno = http.createServer((req, res) => {
    const m = /^\/interno\/([a-f0-9]{64})$/.exec(req.url)
    const destino = m && fichas.get(m[1])
    if (!destino || req.method !== 'GET' || !sesiones.has(destino.s.id)) return responder(res, 404, { error: 'no encontrado' })
    servirRango(req, res, destino.s, destino.video, true)
  })
  const listoInterno = new Promise(resolve => interno.listen(0, '127.0.0.1', resolve))
  const urlInterna = async (s, video) => {
    await listoInterno
    const ficha = randomBytes(32).toString('hex')
    fichas.set(ficha, { s, video })
    return { url: `http://127.0.0.1:${interno.address().port}/interno/${ficha}`, liberar: () => fichas.delete(ficha) }
  }

  // Ejecuta ffprobe y devuelve su salida (máximo «maximo» caracteres, 64 por defecto) o null si falla o tarda más de 60 s.
  const sondear = (args, maximo = 64, plazo = 60, programa = ffprobe) => new Promise(resolve => {
    let proceso; let salida = ''
    try { proceso = lanzar(programa, ['-v', 'error', '-rw_timeout', String(plazo * 1000000), ...args], { stdio: ['ignore', 'pipe', 'ignore'] }) } catch { return resolve(null) }
    const reloj = setTimeout(() => proceso.kill('SIGKILL'), plazo * 1000)
    proceso.stdout.on('data', trozo => { salida = (salida + trozo).slice(0, maximo) })
    proceso.on('error', () => { clearTimeout(reloj); resolve(null) })
    proceso.on('close', codigo => { clearTimeout(reloj); resolve(codigo === 0 ? salida.trim() : null) })
  })
  const VIDEO_NAVEGADOR = new Set(['h264', 'vp9', 'av1'])

  // Un navegador ve una sola posición a la vez: cuando pide otra (salto, otro audio, otro subtítulo incrustado) la conversión anterior
  // sobra. Si se dejaba viva seguía bajando piezas del punto viejo (quitando ancho de banda al nuevo) y ocupando flujos hasta que el
  // navegador o Laravel cortaban, de modo que la nueva podía fallar al instante (límite de flujos) y el salto «no cargaba nunca».
  const pararConversiones = (s) => { for (const c of [...s.conversiones]) c.destroy() }

  // Convierte al vuelo a MP4 fragmentado con audio AAC estéreo (lo reproduce cualquier navegador). El vídeo se copia si ya es
  // H.264/VP9/AV1; si no (XviD, HEVC…), se recodifica a H.264 rápido, que cuesta CPU pero se ve en todas partes.
  const convertir = async (res, s, video, inicio, audio = 0, subImagen = null) => {
    pararConversiones(s)
    const { url, liberar } = await urlInterna(s, video)
    const codec = await sondear(['-select_streams', 'v:0', '-show_entries', 'stream=codec_name', '-of', 'default=nw=1:nk=1', url])
    if (res.destroyed) return liberar()
    const recodificar = ['-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-pix_fmt', 'yuv420p']
    // Subtítulo de imagen (PGS, DVD) incrustado en el vídeo: obliga a recodificar. Se limita a 720p para que la CPU aguante; «eof_action=pass»
    // evita que el overlay espere para siempre a que acabe la pista de subtítulos (que suele terminar antes que el vídeo).
    const incrustar = subImagen !== null
    const copiaVideo = !incrustar && VIDEO_NAVEGADOR.has(codec)
    const entrada = ['-hide_banner', '-loglevel', 'error', '-nostdin', '-rw_timeout', String(espera * 1000), '-ss', String(inicio), ...(copiaVideo ? ['-noaccurate_seek'] : []), '-i', url]
    const salida = ['-c:a', 'aac', '-ac', '2', '-b:a', '192k', '-f', 'mp4', '-movflags', 'frag_keyframe+empty_moov+default_base_moof', 'pipe:1']
    const args = incrustar
      ? [...entrada, '-filter_complex', `[0:v:0][0:s:${subImagen}]overlay=eof_action=pass,scale=-2:'min(720,ih)'[v]`, '-map', '[v]', '-map', `0:a:${audio}?`, '-dn', ...recodificar, ...salida]
      : [...entrada, '-map', '0:v:0', '-map', `0:a:${audio}?`, '-sn', '-dn', ...(copiaVideo ? ['-c:v', 'copy'] : recodificar), ...salida]
    let proceso
    try { proceso = lanzar(ffmpeg, args, { stdio: ['ignore', 'pipe', 'ignore'] }) } catch { liberar(); return responder(res, 503, { error: 'conversión no disponible' }) }
    const flujo = { destroy: () => { try { proceso.kill('SIGKILL') } catch {} } }
    const conversion = { destroy: () => { flujo.destroy(); res.destroy() } }   // cerrar la respuesta libera también el trabajador de Laravel
    s.flujos.add(flujo)
    s.conversiones.add(conversion)
    const terminar = () => { s.flujos.delete(flujo); s.conversiones.delete(conversion); liberar(); flujo.destroy() }
    res.on('close', terminar)
    proceso.on('error', () => { terminar(); if (!res.headersSent) responder(res, 503, { error: 'conversión no disponible' }); else res.destroy() })
    proceso.on('close', codigo => { if (!res.headersSent) responder(res, 502, { error: 'no se pudo convertir el vídeo' }); else if (codigo !== 0) res.destroy() })
    res.setTimeout(espera, () => res.destroy())
    proceso.stdout.once('data', primero => {
      if (res.destroyed) return
      res.writeHead(200, { 'Content-Type': 'video/mp4', 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff', 'Content-Disposition': 'inline' })
      res.write(primero)
      proceso.stdout.on('data', () => { tocar(s); res.setTimeout(espera) })
      proceso.stdout.pipe(res)
    })
  }

  // Pistas de audio del vídeo: [{ indice, idioma, titulo, codec, canales }] (idioma ISO 639 tal como lo etiqueta el archivo).
  const pistas = async (res, s, video) => {
    const { url, liberar } = await urlInterna(s, video)
    // Lectura acotada (10 MB): el archivo puede estar a medio descargar y no hay que esperar a piezas lejanas.
    const salida = await sondear(['-probesize', '10000000', '-analyzeduration', '10000000', '-select_streams', 'a', '-show_entries', 'stream=codec_name,channels:stream_tags=language,title', '-of', 'json', url], 8192, 25)
    liberar()
    if (salida === null) return responder(res, 503, { error: 'conversión no disponible' })
    let lista
    try { lista = JSON.parse(salida).streams } catch { lista = null }
    if (!Array.isArray(lista) || lista.length > 32) return responder(res, 502, { error: 'respuesta no válida' })
    const texto = (v, max) => (typeof v === 'string' ? v.replace(/[\u0000-\u001f\u007f]/g, '').trim().slice(0, max) : '')
    responder(res, 200, { pistas: lista.map((p, indice) => ({ indice, idioma: texto(p.tags?.language, 3).toLowerCase(), titulo: texto(p.tags?.title, 80), codec: texto(p.codec_name, 16), canales: Number.isInteger(p.channels) ? p.channels : null })) })
  }

  // Segundo del archivo en el que ffmpeg arrancará de verdad si se le pide «objetivo». Con el vídeo copiado no puede cortar entre
  // fotogramas clave: aterriza en uno anterior (y a veces, si «objetivo» cae justo sobre uno, en el anterior a ese). Se averigua
  // ejecutando el mismo salto y leyendo la marca de tiempo del primer paquete de vídeo, así el cliente alinea subtítulos y posición.
  const inicioReal = async (res, s, video, objetivo) => {
    pararConversiones(s)   // se va a pedir otra posición: la conversión en curso ya no se verá
    const { url, liberar } = await urlInterna(s, video)
    const salida = await sondear(['-nostdin', '-ss', String(objetivo), '-i', url, '-map', '0:v:0', '-c:v', 'copy', '-copyts', '-frames:v', '1', '-f', 'framecrc', '-'], 4096, 90, ffmpeg)   // espera lo mismo que la conversión: lee los mismos datos, que luego ya están descargados
    liberar()
    const base = /^#tb 0: (\d+)\/(\d+)/m.exec(salida ?? '')
    const paquete = /^0,\s*(-?\d+),\s*(-?\d+),/m.exec(salida ?? '')   // columnas: flujo, dts, pts, duración, tamaño, crc
    if (!base || !paquete) return responder(res, 503, { error: 'no se pudo medir el inicio' })
    const segundos = (v) => (Number(v) * Number(base[1])) / Number(base[2])
    const inicio = Math.max(0, segundos(paquete[2]))
    // El MP4 de salida empieza en el DTS del primer paquete: la imagen con marca «inicio» aparece «retardo» segundos después del 0
    // del vídeo (retardo de reordenación de los fotogramas B). Los subtítulos y la posición deben descontarlo.
    const retardo = Math.min(1, Math.max(0, segundos(paquete[2]) - segundos(paquete[1])))
    responder(res, 200, { inicio: Math.round(inicio * 1000) / 1000, retardo: Math.round(retardo * 1000) / 1000 })
  }

  // Pistas de subtítulos del archivo; «texto» indica si se pueden convertir a WebVTT (los de imagen, como PGS, no).
  const subtitulos = async (res, s, video) => {
    const { url, liberar } = await urlInterna(s, video)
    const salida = await sondear(['-probesize', '10000000', '-analyzeduration', '10000000', '-select_streams', 's', '-show_entries', 'stream=codec_name:stream_tags=language,title:stream_disposition=forced', '-of', 'json', url], 16384, 25)
    liberar()
    if (salida === null) return responder(res, 503, { error: 'conversión no disponible' })
    let lista
    try { lista = JSON.parse(salida).streams } catch { lista = null }
    if (!Array.isArray(lista) || lista.length > 64) return responder(res, 502, { error: 'respuesta no válida' })
    const texto = (v, max) => (typeof v === 'string' ? v.replace(/[\u0000-\u001f\u007f]/g, '').trim().slice(0, max) : '')
    responder(res, 200, { subtitulos: lista.map((p, indice) => ({ indice, idioma: texto(p.tags?.language, 3).toLowerCase(), titulo: texto(p.tags?.title, 80), codec: texto(p.codec_name, 32), texto: SUBS_TEXTO.has(p.codec_name), forzado: p.disposition?.forced === 1 })) })
  }

  // Una ventana de subtítulos como WebVTT con los tiempos ORIGINALES del archivo (-copyts): sin él, ffmpeg los rebasa según dónde
  // aterrice el salto y se desfasan hasta varios segundos. El cliente resta el segundo en que arrancó su vídeo. Pueden venir cues
  // anteriores a «desde» (el salto aterriza antes); el cliente los descarta o los deduplica.
  const subtitulo = async (res, s, video, n, desde) => {
    const { url, liberar } = await urlInterna(s, video)
    const salida = await sondear(['-nostdin', '-ss', String(desde), '-t', String(VENTANA_SUBS + 10), '-copyts', '-i', url, '-map', `0:s:${n}`, '-c:s', 'webvtt', '-f', 'webvtt', 'pipe:1'], 2097152, 60, ffmpeg)
    liberar()
    if (salida === null) return responder(res, 503, { error: 'subtítulos no disponibles' })
    res.writeHead(200, { 'Content-Type': 'text/vtt; charset=utf-8', 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff' })
    res.end(salida)
  }

  // Duración en segundos (para la barra de posición del vídeo convertido, que no se puede buscar por rangos).
  const duracion = async (res, s, video) => {
    const { url, liberar } = await urlInterna(s, video)
    const salida = await sondear(['-show_entries', 'format=duration', '-of', 'default=nw=1:nk=1', url])
    liberar()
    if (salida === null) return responder(res, 503, { error: 'conversión no disponible' })
    const valor = Number(salida)
    responder(res, 200, { duracion: Number.isFinite(valor) && valor > 0 ? valor : null })
  }

  // Tira de miniaturas (12 fotogramas de 160×90, uno cada 10 s) de la ventana «n» de 2 minutos, como JPEG. Solo lee esa ventana, solo
  // mira fotogramas clave, se hace de una en una por sesión (si hay otra en marcha responde 429) y se guarda para no repetirla.
  const miniaturas = async (res, s, video, n) => {
    s.miniaturas ??= new Map()
    const guardada = s.miniaturas.get(n)
    const cabeceras = { 'Content-Type': 'image/jpeg', 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff' }
    if (guardada) { res.writeHead(200, { ...cabeceras, 'Content-Length': guardada.length }); return res.end(guardada) }
    if (s.miniaturaEnCurso) return responder(res, 429, { error: 'miniaturas ocupadas' })
    s.miniaturaEnCurso = true
    const { url, liberar } = await urlInterna(s, video)
    const filtro = `fps=1/${MINIATURA.cada},scale=${MINIATURA.ancho}:${MINIATURA.alto}:force_original_aspect_ratio=decrease,pad=${MINIATURA.ancho}:${MINIATURA.alto}:(ow-iw)/2:(oh-ih)/2,tile=${MINIATURA.ventana / MINIATURA.cada}x1`
    const args = ['-hide_banner', '-loglevel', 'error', '-nostdin', '-rw_timeout', '30000000', '-skip_frame', 'nokey', '-ss', String(n * MINIATURA.ventana), '-t', String(MINIATURA.ventana), '-i', url, '-an', '-sn', '-dn', '-vf', filtro, '-frames:v', '1', '-c:v', 'mjpeg', '-q:v', '6', '-f', 'image2pipe', 'pipe:1']
    const imagen = await new Promise(resolve => {
      let proceso; const trozos = []; let total = 0
      try { proceso = lanzar(ffmpeg, args, { stdio: ['ignore', 'pipe', 'ignore'] }) } catch { return resolve(null) }
      const reloj = setTimeout(() => proceso.kill('SIGKILL'), 30000); reloj.unref()
      res.on('close', () => { if (!res.writableEnded) proceso.kill('SIGKILL') })
      proceso.stdout.on('data', trozo => { total += trozo.length; if (total <= MINIATURA.maximoBytes) trozos.push(trozo); else proceso.kill('SIGKILL') })
      proceso.on('error', () => { clearTimeout(reloj); resolve(null) })
      proceso.on('close', codigo => { clearTimeout(reloj); resolve(codigo === 0 && total > 0 && total <= MINIATURA.maximoBytes ? Buffer.concat(trozos) : null) })
    })
    liberar(); s.miniaturaEnCurso = false
    if (res.destroyed) return
    if (!imagen) return responder(res, 503, { error: 'miniaturas no disponibles' })
    if (s.miniaturas.size >= MINIATURA.cache) s.miniaturas.delete(s.miniaturas.keys().next().value)
    s.miniaturas.set(n, imagen)
    res.writeHead(200, { ...cabeceras, 'Content-Length': imagen.length }); res.end(imagen)
  }

  // Espacio que ocupa el motor en disco. Solo cuenta las carpetas propias («tflix-stream-XXXXXX», sin enlaces simbólicos) y mide lo
  // realmente ocupado, no el tamaño aparente (los archivos de piezas son dispersos). Las carpetas de sesiones vivas están en uso;
  // las demás son restos (p. ej. tras un reinicio) y solo se pueden borrar si llevan un tiempo sin tocarse.
  const bytesDe = (ruta, profundidad = 0) => {
    let total = 0
    for (const entrada of readdirSync(ruta, { withFileTypes: true })) {
      const hija = join(ruta, entrada.name)
      if (entrada.isSymbolicLink()) continue
      if (entrada.isDirectory()) { if (profundidad < 4) total += bytesDe(hija, profundidad + 1) } else if (entrada.isFile()) total += lstatSync(hija).blocks * 512
    }
    return total
  }
  const inspeccionarAlmacen = () => {
    const vivas = new Set([...sesiones.values()].map(s => basename(s.directorio)))
    const ahora = Date.now()
    const resumen = { activas: { carpetas: 0, bytes: 0 }, inactivas: { carpetas: 0, bytes: 0 }, eliminables: { carpetas: 0, bytes: 0 }, minimo_segundos: Math.round(inactividadMinima / 1000) }
    const eliminables = []
    let entradas = []
    try { entradas = readdirSync(directorioBase, { withFileTypes: true }) } catch {}
    for (const entrada of entradas) {
      if (!entrada.isDirectory() || entrada.isSymbolicLink() || !CARPETA_MOTOR.test(entrada.name)) continue
      const ruta = join(directorioBase, entrada.name)
      let bytes; let tocada
      try { bytes = bytesDe(ruta); tocada = lstatSync(ruta).mtimeMs } catch { continue }
      if (vivas.has(entrada.name)) { resumen.activas.carpetas++; resumen.activas.bytes += bytes; continue }
      resumen.inactivas.carpetas++; resumen.inactivas.bytes += bytes
      if (ahora - tocada >= inactividadMinima) { resumen.eliminables.carpetas++; resumen.eliminables.bytes += bytes; eliminables.push({ ruta, bytes }) }
    }
    return { resumen, eliminables }
  }
  const limpiarAlmacen = () => {
    let carpetas = 0; let bytes = 0
    for (const { ruta, bytes: tamano } of inspeccionarAlmacen().eliminables) {
      try {
        if (!lstatSync(ruta).isDirectory()) continue
        rmSync(ruta, { recursive: true, force: true }); carpetas++; bytes += tamano
      } catch {}
    }
    return { borradas: carpetas, bytes }
  }

  const servidor = http.createServer((req, res) => {
    const auth = req.headers.authorization ?? ''
    const esperado = Buffer.from(`Bearer ${secreto}`); const recibido = Buffer.from(auth)
    if (recibido.length !== esperado.length || !timingSafeEqual(recibido, esperado) || req.headers.origin || req.headers['sec-fetch-site']) return responder(res, 401, { error: 'no autorizado' })
    if (cerrando) return responder(res, 503, { error: 'servicio cerrando' })
    if (req.url === '/almacenamiento' && req.method === 'GET') return responder(res, 200, inspeccionarAlmacen().resumen)
    if (req.url === '/almacenamiento/limpiar' && req.method === 'POST') { req.resume(); return responder(res, 200, limpiarAlmacen()) }
    if (req.url === '/sesiones' && req.method === 'POST') {
      if (sesiones.size + pendientes >= maxSesiones) { req.resume(); return responder(res, 429, { error: 'límite de sesiones' }) }
      const tipo = req.headers['content-type']
      const esMagnet = tipo === 'application/json'
      if (!esMagnet && tipo !== 'application/x-bittorrent') return responder(res, 415, { error: 'tipo no admitido' })
      const maxCuerpo = esMagnet ? 32768 : MAX_CUERPO
      if (Number(req.headers['content-length']) > maxCuerpo) { req.resume(); return responder(res, 413, { error: 'torrent demasiado grande' }) }
      pendientes++
      let pendiente = true
      const liberar = () => { if (pendiente) { pendiente = false; pendientes-- } }
      req.on('close', liberar)
      let total = 0; const partes = []; let excedido = false
      req.on('data', parte => { total += parte.length; if (total > maxCuerpo) { excedido = true; partes.length = 0 } else if (!excedido) partes.push(parte) })
      req.on('end', () => {
        liberar()
        if (excedido) return responder(res, 413, { error: 'torrent demasiado grande' })
        if (sesiones.size >= maxSesiones) return responder(res, 429, { error: 'límite de sesiones' })
        const datos = Buffer.concat(partes)
        let torrentId = datos
        let fileIndex = null
        let episodioSolicitado = null
        let infoHash = null
        try {
          if (esMagnet) {
            const solicitud = JSON.parse(datos.toString('utf8'))
            if (!solicitud || Array.isArray(solicitud) || typeof solicitud !== 'object'
              || Object.keys(solicitud).sort().join(',') !== 'episode,fileIdx,magnet'
              || (solicitud.fileIdx !== null && solicitud.fileIdx !== -1 && (!Number.isSafeInteger(solicitud.fileIdx) || solicitud.fileIdx < 0 || solicitud.fileIdx > 9999))
              || (solicitud.episode !== null && (!Number.isSafeInteger(solicitud.episode) || solicitud.episode < 0 || solicitud.episode > 9999))) throw Error('solicitud')
            const magnetValido = validarMagnet(solicitud.magnet, trackersPermitidos)
            infoHash = magnetValido.infoHash
            if (hashesActivos.has(infoHash)) return responder(res, 429, { error: 'torrent ya activo' })
            hashesActivos.add(infoHash)
            torrentId = solicitud.magnet
            fileIndex = solicitud.fileIdx === -1 ? null : solicitud.fileIdx
            episodioSolicitado = solicitud.episode
          } else {
            validarTorrent(datos, trackersPermitidos)
          }
        } catch { return responder(res, 400, { error: 'torrent o magnet inválido, o tracker no permitido' }) }
          let directorio; let s
          try {
            directorio = mkdtempSync(join(directorioBase, PREFIJO_CARPETA))
            s = { id: randomBytes(32).toString('hex'), directorio, estado: 'preparando', videos: [], flujos: new Set(), internos: new Set(), conversiones: new Set(), fileIndex, episodioSolicitado, infoHash }
            sesiones.set(s.id, s); tocar(s)
            const torrent = cliente.add(torrentId, { store: crearAlmacen(directorio), deselect: true, destroyStoreOnDestroy: true, storeCacheSlots: 0 })
          s.torrent = torrent
          torrent.on('error', () => { s.estado = 'error' })
          torrent.on('ready', () => {
            if (!sesiones.has(s.id)) return
            const candidatos = torrent.files.map((archivo, indice) => ({ archivo, indice, tipo: TIPOS[extname(archivo.name).toLowerCase()] })).filter(v => v.tipo && Number.isSafeInteger(v.archivo.length) && v.archivo.length > 0)
            let elegido = fileIndex === null ? null : candidatos.find(v => v.indice === fileIndex) || null
            if (!elegido) elegido = buscarEpisodio(candidatos, s.episodioSolicitado)
            if (!elegido) elegido = [...candidatos].sort((a, b) => b.archivo.length - a.archivo.length)[0] || null
            s.videos = elegido ? [elegido] : []
            if (s.videos[0]?.archivo.select) s.videos[0].archivo.select()
            s.estado = s.videos.length ? 'listo' : 'sin_video'
          })
          responder(res, 201, { id: s.id, estado: s.estado })
        } catch {
            if (s) { borrar(s); return responder(res, 500, { error: 'no se pudo iniciar' }) }
            if (infoHash) hashesActivos.delete(infoHash)
          if (directorio) { try { rmSync(directorio, { recursive: true, force: true }) } catch {} }
          return responder(res, 500, { error: 'no se pudo iniciar' })
        }
      })
      return
    }
    const [ruta, consulta] = req.url.split('?', 2)
    const coincidencia = /^\/sesiones\/([a-f0-9]{64})(?:\/(video)\/(0|[1-9]\d*)(?:\/(compatible|duracion|pistas|subtitulos|inicio-real|miniaturas|subtitulo\/(?:0|[1-9]\d?)))?)?$/.exec(ruta)
    if (coincidencia && consulta !== undefined && !/^(compatible|inicio-real|miniaturas|subtitulo\/)/.test(coincidencia[4] ?? '')) return responder(res, 404, { error: 'no encontrado' })
    if (!coincidencia) return responder(res, 404, { error: 'no encontrado' })
    const s = sesiones.get(coincidencia[1])
    if (!s) return responder(res, 404, { error: 'no encontrado' })
    tocar(s)
    if (!coincidencia[2] && req.method === 'DELETE') { borrar(s); res.writeHead(204); return res.end() }
    if (!coincidencia[2] && req.method === 'GET') return responder(res, 200, { estado: s.estado, progreso: Number.isFinite(s.torrent.progress) ? s.torrent.progress : 0, descargados: s.torrent.downloaded || 0, velocidad: s.torrent.downloadSpeed || 0, pares: s.torrent.numPeers || 0, videos: s.videos.map(v => ({ indice: v.indice, tamano: v.archivo.length, tipo: v.tipo })) })
    if (coincidencia[2] && req.method === 'GET') {
      const video = s.videos.find(v => v.indice === Number(coincidencia[3]))
      if (!video) return responder(res, s.estado === 'preparando' ? 409 : 404, { error: 'vídeo no disponible' })
      if (s.flujos.size >= 4) return responder(res, 429, { error: 'demasiados flujos' })
      if (coincidencia[4] === 'duracion') return duracion(res, s, video)
      if (coincidencia[4] === 'pistas') return pistas(res, s, video)
      if (coincidencia[4] === 'subtitulos') return subtitulos(res, s, video)
      if (coincidencia[4] === 'miniaturas') {
        const q = /^ventana=(0|[1-9]\d{0,2})$/.exec(consulta ?? '')
        if (!q || Number(q[1]) > 719) return responder(res, 400, { error: 'parámetros no válidos' })
        return miniaturas(res, s, video, Number(q[1]))
      }
      if (coincidencia[4] === 'inicio-real') {
        const q = new RegExp(`^inicio=(${NUM})$`).exec(consulta ?? '')
        if (!q || Number(q[1]) > 86400) return responder(res, 400, { error: 'parámetros no válidos' })
        return inicioReal(res, s, video, Number(q[1]))
      }
      if (coincidencia[4]?.startsWith('subtitulo/')) {
        const q = new RegExp(`^desde=(${NUM})$`).exec(consulta ?? '')
        if (!q || Number(q[1]) > 86400) return responder(res, 400, { error: 'parámetros no válidos' })
        return subtitulo(res, s, video, Number(coincidencia[4].split('/')[1]), Number(q[1]))
      }
      if (coincidencia[4] === 'compatible') {
        const parametros = new RegExp(`^inicio=(${NUM})(?:&audio=(0|[1-9]\\d?))?(?:&sub=(0|[1-9]\\d?))?$`).exec(consulta ?? 'inicio=0')
        if (!parametros || Number(parametros[1]) > 86400 || Number(parametros[2] ?? 0) > 31 || Number(parametros[3] ?? 0) > 63) return responder(res, 400, { error: 'parámetros no válidos' })
        return convertir(res, s, video, Number(parametros[1]), Number(parametros[2] ?? 0), parametros[3] === undefined ? null : Number(parametros[3]))
      }
      return servirRango(req, res, s, video)
    }
    responder(res, 405, { error: 'método no permitido' })
  })
  servidor.requestTimeout = 15000; servidor.headersTimeout = 10000; servidor.maxHeadersCount = 32
  return { servidor, cerrar: async () => { cerrando = true; for (const s of sesiones.values()) borrar(s); const cierre = new Promise(resolve => servidor.close(resolve)); servidor.closeAllConnections(); await cierre; await listoInterno; const cierreInterno = new Promise(resolve => interno.close(resolve)); interno.closeAllConnections(); await cierreInterno; await Promise.all(limpiezas); await new Promise(resolve => { try { cliente.destroy(resolve) } catch { resolve() } }) } }
}

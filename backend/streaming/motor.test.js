import test from 'node:test'
import assert from 'node:assert/strict'
import { EventEmitter } from 'node:events'
import { Readable } from 'node:stream'
import { ServerResponse } from 'node:http'
import { createHash } from 'node:crypto'
import { mkdtempSync, rmSync, readFileSync, writeFileSync, mkdirSync, utimesSync, symlinkSync, existsSync } from 'node:fs'
import { execFileSync, spawn } from 'node:child_process'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import WebTorrent from 'webtorrent'
import { crearMotor } from './motor.js'
import { crearAlmacen } from './almacen.js'
import { validarMagnet, validarTorrent } from './metadatos.js'

const clave = 'a'.repeat(64)
const b = x => {
  if (Buffer.isBuffer(x)) return Buffer.concat([Buffer.from(`${x.length}:`), x])
  if (typeof x === 'string') return b(Buffer.from(x))
  if (typeof x === 'number') return Buffer.from(`i${x}e`)
  if (Array.isArray(x)) return Buffer.concat([Buffer.from('l'), ...x.map(b), Buffer.from('e')])
  return Buffer.concat([Buffer.from('d'), ...Object.keys(x).sort().flatMap(k => [b(k), b(x[k])]), Buffer.from('e')])
}
const datos = Buffer.from('abcdefghij')
const torrent = b({ info: { length: datos.length, name: 'pelicula.mp4', 'piece length': 16384, pieces: createHash('sha1').update(datos).digest(), private: 1 } })

class ClienteFalso extends EventEmitter {
  constructor (opciones) { super(); this.opciones = opciones; ClienteFalso.ultimo = this }
  add (buffer, opciones) {
    ClienteFalso.addCount = (ClienteFalso.addCount || 0) + 1
    this.opcionesTorrent = opciones
    this.idTorrent = buffer
    const t = new EventEmitter()
    this.ultimoTorrent = t
    const archivos = ClienteFalso.archivos || [{ name: 'pelicula.mp4', length: datos.length }, { name: 'mal.html', length: 2 }]
    Object.assign(t, { progress: 0.5, downloaded: 5, downloadSpeed: 1, numPeers: 2, files: archivos.map(archivo => ({
      ...archivo, seleccionada: false, select () { this.seleccionada = true },
      createReadStream: ({ start, end }) => Readable.from([datos.subarray(start, Math.min(end + 1, datos.length))])
    })) })
    queueMicrotask(() => t.emit('ready'))
    return t
  }
  remove (torrent, opciones, cb) { this.removido = true; cb?.() }
  destroy (cb) { this.destruido = true; cb() }
}

async function iniciar (Cliente = ClienteFalso, opciones = {}) {
  const motor = crearMotor({ secreto: clave, Cliente, ...opciones })
  await new Promise(resolve => motor.servidor.listen(0, '127.0.0.1', resolve))
  const base = `http://127.0.0.1:${motor.servidor.address().port}`
  const pedir = (ruta, opts = {}) => fetch(base + ruta, { ...opts, headers: { authorization: `Bearer ${clave}`, ...opts.headers } })
  return { motor, pedir }
}
const crear = pedir => pedir('/sesiones', { method: 'POST', headers: { 'content-type': 'application/x-bittorrent' }, body: torrent })
const magnet = hash => `magnet:?xt=urn:btih:${hash}&tr=${encodeURIComponent('udp://tracker.example:80/announce')}`
const crearMagnet = (pedir, hash = 'a'.repeat(40), fileIdx = 0, episode = null) => pedir('/sesiones', { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ magnet: magnet(hash), fileIdx, episode }) })

test('contrato autenticado, vídeo, rangos y cierre', async t => {
  const { motor, pedir } = await iniciar(); t.after(() => motor.cerrar())
  assert.equal((await pedir('/sesiones', { method: 'POST', headers: { authorization: 'Bearer incorrecto' } })).status, 401)
  assert.equal((await pedir('/sesiones', { method: 'POST', headers: { origin: 'http://localhost' } })).status, 401)
  assert.equal((await pedir('/sesiones', { method: 'POST' })).status, 415)
  assert.equal((await pedir('/sesiones', { method: 'POST', headers: { 'content-type': 'application/x-bittorrent' }, body: Buffer.alloc(1024 * 1024 + 1) })).status, 413)
  const respuesta = await crear(pedir); assert.equal(respuesta.status, 201)
  const { id } = await respuesta.json(); assert.match(id, /^[a-f0-9]{64}$/)
  const estado = await (await pedir(`/sesiones/${id}`)).json()
  assert.equal(estado.estado, 'listo'); assert.deepEqual(estado.videos, [{ indice: 0, tamano: 10, tipo: 'video/mp4' }])
  assert.equal(ClienteFalso.ultimo.opciones.dht, false); assert.equal(ClienteFalso.ultimo.opciones.lsd, false); assert.equal(ClienteFalso.ultimo.opciones.utPex, false)
  assert.equal(ClienteFalso.ultimo.opcionesTorrent.deselect, true)
  const parcial = await pedir(`/sesiones/${id}/video/0`, { headers: { range: 'bytes=2-4' } })
  assert.equal(parcial.status, 206); assert.equal(parcial.headers.get('content-range'), 'bytes 2-4/10'); assert.equal(await parcial.text(), 'cde')
  assert.equal(await (await pedir(`/sesiones/${id}/video/0`, { headers: { range: 'bytes=-3' } })).text(), 'hij')
  assert.equal((await pedir(`/sesiones/${id}/video/0`, { headers: { range: 'bytes=0-1,3-4' } })).status, 416)
  assert.equal((await pedir(`/sesiones/${id}/video/1`)).status, 404)
  assert.equal((await pedir(`/sesiones/${id}`, { method: 'DELETE' })).status, 204)
  assert.equal(ClienteFalso.ultimo.removido, true); assert.equal((await pedir(`/sesiones/${id}`)).status, 404)
})

test('metadatos limitados y rutas hostiles', () => {
  assert.doesNotThrow(() => validarTorrent(torrent))
  assert.throws(() => validarTorrent(Buffer.from('http://ejemplo')))
  const hostil = b({ info: { files: [{ length: 10, path: ['..', 'video.mp4'] }], name: 'x', 'piece length': 16384, pieces: Buffer.alloc(20) } })
  assert.throws(() => validarTorrent(hostil))
  const conTracker = b({ announce: 'https://tracker.example/clave/announce', info: { length: 10, name: 'video.mp4', 'piece length': 16384, pieces: Buffer.alloc(20) } })
  assert.throws(() => validarTorrent(conTracker))
  assert.doesNotThrow(() => validarTorrent(conTracker, ['tracker.example']))
  assert.throws(() => validarTorrent(conTracker, ['otro.example']))
})

test('valida magnets v1 y trackers autorizados', () => {
  assert.deepEqual(validarMagnet(magnet('a'.repeat(40)), ['tracker.example']), { infoHash: 'a'.repeat(40), trackers: ['udp://tracker.example:80/announce'] })
  for (const invalido of [
    'magnet:?xt=urn:btih:bad&tr=udp%3A%2F%2Ftracker.example%2Fannounce',
    magnet('b'.repeat(40)).replace('tracker.example', '127.0.0.1'),
    magnet('c'.repeat(40)).replace('tracker.example', 'tracker.example.evil'),
    magnet('d'.repeat(40)).replace('tracker.example%3A80', 'usuario%3Aclave%40tracker.example%3A80'),
    'magnet:?xt=urn:btih:' + 'e'.repeat(40)
  ]) assert.throws(() => validarMagnet(invalido, ['tracker.example']))
})

test('magnet Torrentio selecciona el fileIdx anunciado', async t => {
  const { motor, pedir } = await iniciar(ClienteFalso, { trackersPermitidos: ['tracker.example'] }); t.after(() => motor.cerrar())
  const respuesta = await crearMagnet(pedir, 'f'.repeat(40))
  assert.equal(respuesta.status, 201)
  const { id } = await respuesta.json()
  const sesion = await (await pedir('/sesiones/' + id)).json()
  assert.equal(sesion.estado, 'listo')
  assert.deepEqual(sesion.videos, [{ indice: 0, tamano: 10, tipo: 'video/mp4' }])
  assert.equal(ClienteFalso.ultimo.idTorrent, magnet('f'.repeat(40)))
  assert.equal(ClienteFalso.ultimo.opcionesTorrent.deselect, true)
  assert.equal(ClienteFalso.ultimo.ultimoTorrent.files[0].seleccionada, true)
  const segunda = await crearMagnet(pedir, '1'.repeat(40), 1)
  const idSegunda = (await segunda.json()).id
  await pedir('/sesiones/' + idSegunda)
  assert.equal((await (await pedir('/sesiones/' + idSegunda)).json()).estado, 'listo')
})

test('magnet selecciona el episodio único antes del archivo más grande', async t => {
  const originales = ClienteFalso.archivos
  ClienteFalso.archivos = [
    { name: 'Serie s01e10.mp4', length: 10 },
    { name: 'Serie s01e12 [1080p].mkv', length: 8 },
    { name: 'Serie s01e13.mp4', length: 20 }
  ]
  t.after(() => { ClienteFalso.archivos = originales })
  const { motor, pedir } = await iniciar(ClienteFalso, { trackersPermitidos: ['tracker.example'] }); t.after(() => motor.cerrar())
  const respuesta = await crearMagnet(pedir, '2'.repeat(40), -1, 12)
  const { id } = await respuesta.json()
  const estado = await (await pedir('/sesiones/' + id)).json()
  assert.deepEqual(estado.videos, [{ indice: 1, tamano: 8, tipo: 'video/x-matroska' }])
  assert.equal(ClienteFalso.ultimo.ultimoTorrent.files[1].seleccionada, true)
})

test('sin tope configurado admite más de cuatro sesiones a la vez', async t => {
  const { motor, pedir } = await iniciar(ClienteFalso, { trackersPermitidos: ['tracker.example'] }); t.after(() => motor.cerrar())
  for (let i = 1; i <= 6; i++) assert.equal((await crearMagnet(pedir, String(i).repeat(40))).status, 201, `sesión ${i}`)
})

test('evita dos sesiones simultáneas para el mismo infoHash', async t => {
  const { motor, pedir } = await iniciar(ClienteFalso, { trackersPermitidos: ['tracker.example'] }); t.after(() => motor.cerrar())
  ClienteFalso.addCount = 0
  const primera = await crearMagnet(pedir, '3'.repeat(40))
  const id = (await primera.json()).id
  assert.equal((await crearMagnet(pedir, '3'.repeat(40))).status, 429)
  assert.equal(ClienteFalso.addCount, 1)
  assert.equal((await pedir('/sesiones/' + id, { method: 'DELETE' })).status, 204)
  assert.equal((await crearMagnet(pedir, '3'.repeat(40))).status, 201)
  assert.equal(ClienteFalso.addCount, 2)
})

test('rechaza trackers no autorizados antes de crear el cliente', async t => {
  const { motor, pedir } = await iniciar(ClienteFalso, { trackersPermitidos: ['tracker.example'] }); t.after(() => motor.cerrar())
  const info = { length: 10, name: 'video.mp4', 'piece length': 16384, pieces: Buffer.alloc(20) }
  for (const metadatos of [
    { announce: 'http://127.0.0.1/announce', info },
    { announce: 'http://tracker.example.evil/announce', info },
    { 'announce-list': [['https://tracker.example/announce'], ['udp://192.168.1.1:80/announce']], info },
    { announce: 'https://usuario:clave@tracker.example/announce', info }
  ]) {
    ClienteFalso.ultimo = undefined
    const respuesta = await pedir('/sesiones', { method: 'POST', headers: { 'content-type': 'application/x-bittorrent' }, body: b(metadatos) })
    assert.equal(respuesta.status, 400)
    assert.equal(ClienteFalso.ultimo, undefined)
  }
})

test('almacén opaco escribe, lee y elimina piezas', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'tflix-prueba-'))
  try {
    const Almacen = crearAlmacen(dir); const store = new Almacen(16, { length: 10 })
    await new Promise((resolve, reject) => store.put(0, datos, e => e ? reject(e) : resolve()))
    const leido = await new Promise((resolve, reject) => store.get(0, { offset: 2, length: 3 }, (e, d) => e ? reject(e) : resolve(d)))
    assert.equal(leido.toString(), 'cde')
    await new Promise((resolve, reject) => store.destroy(e => e ? reject(e) : resolve()))
  } finally { rmSync(dir, { recursive: true, force: true }) }
})

test('caducidad elimina sesiones abandonadas', async t => {
  const { motor, pedir } = await iniciar(ClienteFalso, { ttl: 50 }); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()
  await new Promise(resolve => setTimeout(resolve, 100))
  assert.equal((await pedir(`/sesiones/${id}`)).status, 404)
})

test('el vídeo aplica 180 segundos de inactividad por defecto', async t => {
  const original = ServerResponse.prototype.setTimeout
  const tiempos = []
  ServerResponse.prototype.setTimeout = function (tiempo, ...resto) { tiempos.push(tiempo); return original.call(this, tiempo, ...resto) }
  t.after(() => { ServerResponse.prototype.setTimeout = original })
  const { motor, pedir } = await iniciar(); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()
  assert.equal(await (await pedir(`/sesiones/${id}/video/0`)).text(), 'abcdefghij')
  assert.ok(tiempos.includes(180000))
})

test('WebTorrent real procesa metadatos locales sin red de descubrimiento', async t => {
  class SinRed extends WebTorrent { constructor (opts) { super({ ...opts, tracker: false, utp: false }) } }
  const { motor, pedir } = await iniciar(SinRed); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()
  let estado
  for (let i = 0; i < 100; i++) {
    estado = await (await pedir(`/sesiones/${id}`)).json()
    if (estado.estado !== 'preparando') break
    await new Promise(resolve => setTimeout(resolve, 10))
  }
  assert.equal(estado.estado, 'listo'); assert.equal(estado.videos[0].tipo, 'video/mp4')
  assert.equal((await pedir(`/sesiones/${id}`, { method: 'DELETE' })).status, 204)
})

test('WebTorrent real sirve rangos de un vídeo reproducible desde un peer local antes de completar el torrent', { timeout: 20000 }, async t => {
  const opciones = { tracker: false, dht: false, lsd: false, utPex: false, natUpnp: false, natPmp: false, webSeeds: false, utp: false, torrentPort: 0 }
  const semilla = new WebTorrent(opciones)
  t.after(() => new Promise(resolve => semilla.destroy(resolve)))
  const contenido = readFileSync(new URL('./pruebas/video.mp4', import.meta.url))
  contenido.name = 'prueba.mp4'
  const sembrado = await new Promise((resolve, reject) => {
    semilla.once('error', reject)
    semilla.seed(contenido, { announceList: [], pieceLength: 16384, destroyStoreOnDestroy: true }, resolve)
  })
  if (!semilla.listening) await new Promise(resolve => semilla.once('listening', resolve))
  validarTorrent(Buffer.from(sembrado.torrentFile))

  let peer
  class Local extends WebTorrent {
    constructor (opts) { super({ ...opts, ...opciones }); peer = this }
  }
  const { motor, pedir } = await iniciar(Local, { trackersPermitidos: ['tracker.example'] })
  t.after(() => motor.cerrar())
  const uri = `magnet:?xt=urn:btih:${sembrado.infoHash}&dn=prueba.mp4&tr=${encodeURIComponent('udp://tracker.example:80/announce')}`
  const respuesta = await pedir('/sesiones', { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ magnet: uri, fileIdx: 0, episode: null }) })
  assert.equal(respuesta.status, 201)
  const { id } = await respuesta.json()
  assert.equal(peer.torrents[0].addPeer(`127.0.0.1:${semilla.torrentPort}`), true)
  let estado
  for (let i = 0; i < 200; i++) {
    estado = await (await pedir(`/sesiones/${id}`)).json()
    if (estado.estado !== 'preparando') break
    await new Promise(resolve => setTimeout(resolve, 10))
  }
  assert.equal(estado.estado, 'listo')
  assert.equal(estado.descargados, 0)
  assert.deepEqual(estado.videos, [{ indice: 0, tamano: contenido.length, tipo: 'video/mp4' }])
  const inicio = 32768; const fin = 40959
  const parcial = await pedir(`/sesiones/${id}/video/0`, { headers: { range: `bytes=${inicio}-${fin}` }, signal: AbortSignal.timeout(10000) })
  assert.equal(parcial.status, 206)
  assert.equal(parcial.headers.get('content-range'), `bytes ${inicio}-${fin}/${contenido.length}`)
  assert.equal(Number(parcial.headers.get('content-length')), fin - inicio + 1)
  assert.deepEqual(Buffer.from(await parcial.arrayBuffer()), contenido.subarray(inicio, fin + 1))
  const inicio_archivo = await pedir(`/sesiones/${id}/video/0`, { headers: { range: 'bytes=0-1023' }, signal: AbortSignal.timeout(10000) })
  assert.equal(inicio_archivo.status, 206)
  assert.deepEqual(Buffer.from(await inicio_archivo.arrayBuffer()), contenido.subarray(0, 1024))
  estado = await (await pedir(`/sesiones/${id}`)).json()
  assert.ok(estado.descargados > 0 && estado.descargados < contenido.length)
  assert.ok(estado.progreso > 0 && estado.progreso < 1)
})

// Cliente falso que sirve un vídeo real desde memoria (para probar la conversión de audio con ffmpeg de verdad).
const clienteConVideo = (contenido, nombre) => class extends EventEmitter {
  add () {
    const t = new EventEmitter()
    Object.assign(t, { progress: 1, downloaded: contenido.length, downloadSpeed: 0, numPeers: 1, files: [{
      name: nombre, length: contenido.length, select () {},
      createReadStream: ({ start, end }) => Readable.from([contenido.subarray(start, end + 1)])
    }] })
    queueMicrotask(() => t.emit('ready'))
    return t
  }
  remove (torrent, opciones, cb) { cb?.() }
  destroy (cb) { cb() }
}
const hayFfmpeg = (() => { try { return execFileSync('ffmpeg', ['-version']).length > 0 } catch { return false } })()

test('convierte un MKV con audio AC3 a MP4 con audio AAC que el navegador reproduce, y da su duración', { skip: !hayFfmpeg && 'ffmpeg no instalado', timeout: 30000 }, async t => {
  const dir = mkdtempSync(join(tmpdir(), 'tflix-ac3-')); t.after(() => rmSync(dir, { recursive: true, force: true }))
  execFileSync('ffmpeg', ['-v', 'error', '-i', new URL('./pruebas/video.mp4', import.meta.url).pathname, '-c:v', 'copy', '-c:a', 'ac3', join(dir, 'ac3.mkv')])
  const mkv = readFileSync(join(dir, 'ac3.mkv'))
  const { motor, pedir } = await iniciar(clienteConVideo(mkv, 'pelicula.mkv')); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()

  const convertido = await pedir(`/sesiones/${id}/video/0/compatible?inicio=1`)
  assert.equal(convertido.status, 200)
  assert.equal(convertido.headers.get('content-type'), 'video/mp4')
  assert.equal(convertido.headers.get('content-length'), null)
  writeFileSync(join(dir, 'salida.mp4'), Buffer.from(await convertido.arrayBuffer()))
  const pistas = execFileSync('ffprobe', ['-v', 'error', '-show_entries', 'stream=codec_type,codec_name', '-of', 'csv=p=0', join(dir, 'salida.mp4')]).toString().trim().split('\n').sort()
  assert.deepEqual(pistas, ['aac,audio', 'h264,video'])

  const { pistas: unica } = await (await pedir(`/sesiones/${id}/video/0/pistas`)).json()
  assert.deepEqual(unica.map(p => [p.indice, p.codec, p.canales]), [[0, 'ac3', 1]])

  const { duracion } = await (await pedir(`/sesiones/${id}/video/0/duracion`)).json()
  assert.ok(duracion > 1 && duracion < 60, `duración ${duracion}`)
})

test('la conversión valida el inicio, no admite consultas en otras rutas y avisa si falta ffmpeg', async t => {
  const { motor, pedir } = await iniciar(ClienteFalso, { ffmpeg: '/no/existe/ffmpeg', ffprobe: '/no/existe/ffprobe' }); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()
  for (const consulta of ['inicio=abc', 'inicio=-1', 'inicio=86401', 'inicio=01', 'otro=1', 'inicio=1&x=2', 'inicio=1&audio=32', 'inicio=1&audio=01', 'inicio=1&audio=-1', 'audio=1']) {
    assert.equal((await pedir(`/sesiones/${id}/video/0/compatible?${consulta}`)).status, 400, consulta)
  }
  assert.equal((await pedir(`/sesiones/${id}/video/0?inicio=1`)).status, 404)
  assert.equal((await pedir(`/sesiones/${id}?x=1`)).status, 404)
  assert.equal((await pedir(`/sesiones/${id}/video/0/compatible`)).status, 503)
  assert.equal((await pedir(`/sesiones/${id}/video/0/duracion`)).status, 503)
  assert.equal((await pedir(`/sesiones/${id}/video/0/pistas`)).status, 503)
  assert.equal((await pedir(`/sesiones/${id}/video/9/compatible`)).status, 404)
})

test('cerrar la conexión o borrar la sesión mata el ffmpeg en marcha', async t => {
  const procesos = []
  const lanzar = (orden, args) => {
    const p = new EventEmitter(); p.stdout = new Readable({ read () {} }); p.args = args
    if (orden === 'ffprobe') { p.kill = () => {}; p.stdout.on('end', () => p.emit('close', 0)); queueMicrotask(() => { p.stdout.push('h264\n'); p.stdout.push(null) }); return p }
    p.kill = () => { p.muerto = true; p.stdout.push(null); p.emit('close', null) }
    procesos.push(p); queueMicrotask(() => p.stdout.push(Buffer.from('ftyp-falso')))
    return p
  }
  const { motor, pedir } = await iniciar(ClienteFalso, { lanzar }); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()
  const control = new AbortController()
  const respuesta = await pedir(`/sesiones/${id}/video/0/compatible?inicio=125`, { signal: control.signal })
  assert.equal(respuesta.status, 200)
  const args = procesos[0].args
  assert.equal(args[args.indexOf('-ss') + 1], '125'); assert.ok(args.includes('-noaccurate_seek'))   // vídeo copiado: audio y vídeo arrancan juntos
  assert.equal(args[args.indexOf('-ss') + 1], '125'); assert.equal(args[args.indexOf('-c:a') + 1], 'aac'); assert.equal(args[args.indexOf('-c:v') + 1], 'copy')
  const entrada = args[args.indexOf('-i') + 1]
  assert.match(entrada, /^http:\/\/127\.0\.0\.1:\d+\/interno\/[a-f0-9]{64}$/)
  assert.equal(await (await fetch(entrada, { headers: { range: 'bytes=0-2' } })).text(), 'abc')   // ffmpeg lee por rangos sin el secreto
  assert.equal((await fetch(entrada.replace(/[a-f0-9]{64}$/, 'f'.repeat(64)))).status, 404)
  control.abort()
  for (let i = 0; i < 50 && !procesos[0].muerto; i++) await new Promise(resolve => setTimeout(resolve, 10))
  assert.equal(procesos[0].muerto, true)
  for (let i = 0; i < 50 && (await fetch(entrada)).status !== 404; i++) await new Promise(resolve => setTimeout(resolve, 10))
  assert.equal((await fetch(entrada)).status, 404)   // la ficha se libera

  await pedir(`/sesiones/${id}/video/0/compatible`)
  assert.equal((await pedir(`/sesiones/${id}`, { method: 'DELETE' })).status, 204)
  assert.equal(procesos[1].muerto, true)
})

test('recodifica a H.264 un AVI con XviD y MP3 (vídeo que el navegador no decodifica)', { skip: !hayFfmpeg && 'ffmpeg no instalado', timeout: 60000 }, async t => {
  const dir = mkdtempSync(join(tmpdir(), 'tflix-xvid-')); t.after(() => rmSync(dir, { recursive: true, force: true }))
  execFileSync('ffmpeg', ['-v', 'error', '-i', new URL('./pruebas/video.mp4', import.meta.url).pathname, '-c:v', 'mpeg4', '-vtag', 'XVID', '-c:a', 'ac3', join(dir, 'xvid.avi')])
  const { motor, pedir } = await iniciar(clienteConVideo(readFileSync(join(dir, 'xvid.avi')), 'pelicula.avi')); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()
  const convertido = await pedir(`/sesiones/${id}/video/0/compatible`)
  assert.equal(convertido.status, 200)
  writeFileSync(join(dir, 'salida.mp4'), Buffer.from(await convertido.arrayBuffer()))
  const pistas = execFileSync('ffprobe', ['-v', 'error', '-show_entries', 'stream=codec_type,codec_name', '-of', 'csv=p=0', join(dir, 'salida.mp4')]).toString().trim().split('\n').sort()
  assert.deepEqual(pistas, ['aac,audio', 'h264,video'])
})

test('elige la pista de audio y lista los idiomas del archivo', { skip: !hayFfmpeg && 'ffmpeg no instalado', timeout: 60000 }, async t => {
  const dir = mkdtempSync(join(tmpdir(), 'tflix-pistas-')); t.after(() => rmSync(dir, { recursive: true, force: true }))
  const origen = new URL('./pruebas/video.mp4', import.meta.url).pathname
  // Dos audios: castellano (440 Hz, ac3) e inglés (880 Hz, aac), con etiquetas de idioma.
  execFileSync('ffmpeg', ['-v', 'error', '-i', origen, '-f', 'lavfi', '-i', 'sine=frequency=440:duration=3', '-f', 'lavfi', '-i', 'sine=frequency=880:duration=3',
    '-map', '0:v', '-map', '1:a', '-map', '2:a', '-c:v', 'copy', '-c:a:0', 'ac3', '-c:a:1', 'aac',
    '-metadata:s:a:0', 'language=spa', '-metadata:s:a:0', 'title=Castellano 5.1', '-metadata:s:a:1', 'language=eng', join(dir, 'doble.mkv')])
  const { motor, pedir } = await iniciar(clienteConVideo(readFileSync(join(dir, 'doble.mkv')), 'pelicula.mkv')); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()
  const { pistas } = await (await pedir(`/sesiones/${id}/video/0/pistas`)).json()
  assert.deepEqual(pistas.map(p => [p.indice, p.idioma, p.titulo, p.codec]), [[0, 'spa', 'Castellano 5.1', 'ac3'], [1, 'eng', '', 'aac']])
  for (const [audio, hz] of [[0, 440], [1, 880]]) {
    const respuesta = await pedir(`/sesiones/${id}/video/0/compatible?inicio=0&audio=${audio}`)
    assert.equal(respuesta.status, 200)
    writeFileSync(join(dir, `salida${audio}.mp4`), Buffer.from(await respuesta.arrayBuffer()))
    const pista = execFileSync('ffprobe', ['-v', 'error', '-select_streams', 'a', '-show_entries', 'stream=codec_name', '-of', 'csv=p=0', join(dir, `salida${audio}.mp4`)]).toString().trim()
    assert.equal(pista, 'aac')
    // La frecuencia dominante identifica qué pista se mapeó.
    const f = execFileSync('ffmpeg', ['-v', 'error', '-i', join(dir, `salida${audio}.mp4`), '-t', '1', '-ac', '1', '-ar', '8000', '-f', 's16le', '-']).subarray(0, 16000)
    let cruces = 0; for (let i = 2; i < f.length; i += 2) if ((f.readInt16LE(i - 2) < 0) !== (f.readInt16LE(i) < 0)) cruces++
    const medido = cruces / 2 / (f.length / 2 / 8000)
    assert.ok(Math.abs(medido - hz) < 60, `pista ${audio}: ${medido} Hz, esperado ${hz}`)
  }
})

// ── Sincronía: vídeo con una rampa de brillo (16 + 8·t), audio con barrido de frecuencia (200 + 40·t Hz) y subtítulos en 13–14 s y 21–22 s.
function videoDeSincronia (dir) {
  const srt = '1\n00:00:13,000 --> 00:00:14,000\nTRECE\n\n2\n00:00:21,000 --> 00:00:22,000\nVEINTIUNO\n\n'
  writeFileSync(join(dir, 'subs.srt'), srt)
  execFileSync('ffmpeg', ['-v', 'error', '-y',
    '-f', 'lavfi', '-i', "color=c=black:s=64x64:r=25:d=25,format=gray,geq=lum='16+8*T'",
    '-f', 'lavfi', '-i', "aevalsrc='sin(2*PI*(200*t+20*t*t))':s=16000:d=25",
    '-i', join(dir, 'subs.srt'), '-map', '0:v', '-map', '1:a', '-map', '2:s',
    '-c:v', 'libx264', '-g', '125', '-keyint_min', '125', '-sc_threshold', '0', '-pix_fmt', 'yuv420p', '-c:a', 'ac3', '-c:s', 'srt',
    '-metadata:s:s:0', 'language=spa', '-metadata:s:s:0', 'title=Castellano', join(dir, 'sync.mkv')])
  return readFileSync(join(dir, 'sync.mkv'))
}
// Qué segundo del ORIGEN se ve / se oye en el instante tau de la salida (null si no hay nada que medir ahí).
const segundoVisto = (fichero, tau) => { const y = execFileSync('ffmpeg', ['-v', 'error', '-i', fichero, '-an', '-ss', String(tau), '-frames:v', '1', '-vf', 'scale=1:1,format=gray', '-f', 'rawvideo', '-']); return y.length ? (y[0] - 16) / 8 : null }
function segundoOido (fichero, tau) {
  const m = execFileSync('ffmpeg', ['-v', 'error', '-i', fichero, '-vn', '-ss', String(tau - 0.25), '-t', '0.5', '-ac', '1', '-ar', '16000', '-f', 's16le', '-'])
  if (!m.length) return null
  let cruces = 0; for (let i = 2; i < m.length; i += 2) if ((m.readInt16LE(i - 2) < 0) !== (m.readInt16LE(i) < 0)) cruces++
  return (cruces / 2 / (m.length / 2 / 16000) - 200) / 40
}
const origenVideo = (fichero) => segundoVisto(fichero, 1) - 1
const origenAudio = (fichero) => { const a = segundoOido(fichero, 1); return a === null ? null : a - 1 }

test('SINCRONÍA: tras saltar, vídeo y audio arrancan en el mismo segundo y es el que anuncia inicio-real', { skip: !hayFfmpeg && 'ffmpeg no instalado', timeout: 120000 }, async t => {
  const dir = mkdtempSync(join(tmpdir(), 'tflix-sync-')); t.after(() => rmSync(dir, { recursive: true, force: true }))
  const { motor, pedir } = await iniciar(clienteConVideo(videoDeSincronia(dir), 'pelicula.mkv')); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()

  for (const objetivo of [0, 3, 10, 12, 14.5, 20, 24.9]) {
    const { inicio } = await (await pedir(`/sesiones/${id}/video/0/inicio-real?inicio=${objetivo}`)).json()
    assert.ok(inicio <= objetivo + 0.001 && objetivo - inicio < 10.1, `objetivo ${objetivo}: aterriza en ${inicio}`)   // nunca después, y a menos de un GOP (+ el salto atrás de ffmpeg)
    const salida = join(dir, `s${objetivo}.mp4`)
    const respuesta = await pedir(`/sesiones/${id}/video/0/compatible?inicio=${objetivo}`)
    assert.equal(respuesta.status, 200)
    writeFileSync(salida, Buffer.from(await respuesta.arrayBuffer()))
    const { retardo } = await (await pedir(`/sesiones/${id}/video/0/inicio-real?inicio=${objetivo}`)).json()
    assert.ok(retardo >= 0 && retardo < 0.5, `retardo ${retardo}`)
    // En el instante 3 s de la salida se ve el segundo «inicio − retardo + 3» del archivo: así se mapean subtítulos y posición.
    const v = segundoVisto(salida, 3) - 3; const a = segundoOido(salida, 3) - 3
    assert.ok(retardo > 0.03, 'este vídeo de prueba tiene fotogramas B: el retardo debe medirse')   // la rampa de brillo resuelve 0,125 s por nivel: de ahí las tolerancias
    assert.ok(Math.abs(v - (inicio - retardo)) < 0.2, `objetivo ${objetivo}: el vídeo va ${(v - (inicio - retardo)).toFixed(2)} s respecto del origen compensado`)
    assert.ok(Math.abs(a - (inicio - retardo)) < 0.15, `objetivo ${objetivo}: el audio va ${(a - (inicio - retardo)).toFixed(2)} s respecto del origen compensado`)
    assert.ok(Math.abs(v - a) < 0.2, `objetivo ${objetivo}: desfase vídeo/audio de ${(v - a).toFixed(2)} s`)
  }
})

test('SINCRONÍA: sin -noaccurate_seek el audio y el vídeo copiado se desfasan (por eso el motor lo usa)', { skip: !hayFfmpeg && 'ffmpeg no instalado', timeout: 60000 }, async t => {
  const dir = mkdtempSync(join(tmpdir(), 'tflix-sync2-')); t.after(() => rmSync(dir, { recursive: true, force: true }))
  const { motor, pedir } = await iniciar(clienteConVideo(videoDeSincronia(dir), 'pelicula.mkv')); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()
  const mal = join(dir, 'sin-opcion.mp4')   // lo que hacía antes: salto con precisión de audio y vídeo copiado
  execFileSync('ffmpeg', ['-v', 'error', '-y', '-ss', '12', '-i', join(dir, 'sync.mkv'), '-map', '0:v:0', '-map', '0:a:0', '-c:v', 'copy', '-c:a', 'aac', '-f', 'mp4', '-movflags', 'frag_keyframe+empty_moov+default_base_moof', mal])
  const audioMal = origenAudio(mal)
  assert.ok(audioMal === null || Math.abs(origenVideo(mal) - audioMal) > 1, 'si esto deja de desfasar, -noaccurate_seek ya no hace falta')   // audio ausente o adelantado varios segundos
})

test('subtítulos: lista pistas de texto y extrae ventanas con los tiempos originales del archivo', { skip: !hayFfmpeg && 'ffmpeg no instalado', timeout: 60000 }, async t => {
  const dir = mkdtempSync(join(tmpdir(), 'tflix-subs-')); t.after(() => rmSync(dir, { recursive: true, force: true }))
  const { motor, pedir } = await iniciar(clienteConVideo(videoDeSincronia(dir), 'pelicula.mkv')); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()
  const { subtitulos } = await (await pedir(`/sesiones/${id}/video/0/subtitulos`)).json()
  assert.deepEqual(subtitulos.map(p => [p.indice, p.idioma, p.titulo, p.codec, p.texto, p.forzado]), [[0, 'spa', 'Castellano', 'subrip', true, false]])

  const completo = await pedir(`/sesiones/${id}/video/0/subtitulo/0?desde=0`)
  assert.equal(completo.status, 200); assert.match(completo.headers.get('content-type'), /^text\/vtt/)
  const texto = await completo.text()
  assert.match(texto, /^WEBVTT/)
  assert.match(texto, /00:13\.000 --> 00:14\.000\s+TRECE/); assert.match(texto, /00:21\.000 --> 00:22\.000\s+VEINTIUNO/)

  // Los tiempos son los del archivo, vengan de donde vengan: da igual dónde aterrice el salto de ffmpeg.
  for (const desde of [0, 10, 12.5, 15, 20]) {
    const vtt = await (await pedir(`/sesiones/${id}/video/0/subtitulo/0?desde=${desde}`)).text()
    assert.match(vtt, /00:21\.000 --> 00:22\.000\s+VEINTIUNO/, `desde ${desde}`)
    if (desde <= 13) assert.match(vtt, /00:13\.000 --> 00:14\.000\s+TRECE/, `desde ${desde}`)
  }
  assert.equal((await pedir(`/sesiones/${id}/video/0/subtitulo/5?desde=0`)).status, 503)   // pista inexistente
  for (const consulta of ['', 'desde=abc', 'desde=-1', 'desde=86401', 'desde=01', 'inicio=3']) assert.equal((await pedir(`/sesiones/${id}/video/0/subtitulo/0?${consulta}`)).status, 400, consulta)
  assert.equal((await pedir(`/sesiones/${id}/video/0/subtitulo/0`)).status, 400)
})

test('almacenamiento: mide y borra solo restos inactivos del propio motor', async t => {
  const base = mkdtempSync(join(tmpdir(), 'tflix-base-')); t.after(() => rmSync(base, { recursive: true, force: true }))
  const fuera = mkdtempSync(join(tmpdir(), 'tflix-fuera-')); t.after(() => rmSync(fuera, { recursive: true, force: true }))
  writeFileSync(join(fuera, 'importante.txt'), 'no tocar')
  const resto = (nombre, bytes, antiguedadSegundos) => {
    const ruta = join(base, nombre); mkdirSync(ruta); writeFileSync(join(ruta, 'piezas'), Buffer.alloc(bytes, 1))
    const fecha = new Date(Date.now() - antiguedadSegundos * 1000); utimesSync(ruta, fecha, fecha); return ruta
  }
  const viejo = resto('tflix-stream-AAAAAA', 8192, 3600)
  const reciente = resto('tflix-stream-BBBBBB', 8192, 5)
  mkdirSync(join(base, 'otra-carpeta')); writeFileSync(join(base, 'otra-carpeta', 'x'), 'ajena')
  mkdirSync(join(base, 'tflix-stream-mal')); symlinkSync(fuera, join(base, 'tflix-stream-CCCCCC'))
  const { motor, pedir } = await iniciar(ClienteFalso, { directorioBase: base, inactividadMinima: 600000 }); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()   // sesión viva: su carpeta no es un resto
  let r = await (await pedir('/almacenamiento')).json()
  assert.equal(r.activas.carpetas, 1)
  assert.equal(r.inactivas.carpetas, 2); assert.ok(r.inactivas.bytes >= 16384)
  assert.equal(r.eliminables.carpetas, 1); assert.ok(r.eliminables.bytes >= 8192 && r.eliminables.bytes < r.inactivas.bytes)
  assert.equal(r.minimo_segundos, 600)
  const limpieza = await (await pedir('/almacenamiento/limpiar', { method: 'POST' })).json()
  assert.equal(limpieza.borradas, 1); assert.ok(limpieza.bytes >= 8192)
  assert.equal(existsSync(viejo), false)
  assert.equal(existsSync(reciente), true, 'una carpeta reciente puede estar a punto de usarse')
  assert.equal(existsSync(join(base, 'otra-carpeta', 'x')), true); assert.equal(existsSync(join(base, 'tflix-stream-mal')), true)
  assert.equal(readFileSync(join(fuera, 'importante.txt'), 'utf8'), 'no tocar', 'no sigue enlaces simbólicos')
  assert.equal((await (await pedir(`/sesiones/${id}`)).json()).estado !== undefined, true, 'la sesión viva sigue en pie')
  r = await (await pedir('/almacenamiento')).json()
  assert.equal(r.eliminables.carpetas, 0); assert.equal(r.activas.carpetas, 1)
  assert.equal((await pedir('/almacenamiento/limpiar')).status, 404)   // solo POST
  assert.equal((await fetch(`http://127.0.0.1:${motor.servidor.address().port}/almacenamiento`)).status, 401)
})

test('miniaturas: tira JPEG de 12 fotogramas por ventana, guardada para no repetir el trabajo', { skip: !hayFfmpeg && 'ffmpeg no instalado', timeout: 60000 }, async t => {
  const dir = mkdtempSync(join(tmpdir(), 'tflix-mini-')); t.after(() => rmSync(dir, { recursive: true, force: true }))
  const lanzamientos = []
  const lanzar = (orden, args, opciones) => { lanzamientos.push(orden); return spawn(orden, args, opciones) }
  const { motor, pedir } = await iniciar(clienteConVideo(videoDeSincronia(dir), 'pelicula.mkv'), { lanzar }); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()
  const respuesta = await pedir(`/sesiones/${id}/video/0/miniaturas?ventana=0`)
  assert.equal(respuesta.status, 200); assert.equal(respuesta.headers.get('content-type'), 'image/jpeg')
  const imagen = Buffer.from(await respuesta.arrayBuffer())
  assert.deepEqual([...imagen.subarray(0, 3)], [0xff, 0xd8, 0xff])
  assert.ok(imagen.length < 524288)
  writeFileSync(join(dir, 'tira.jpg'), imagen)
  assert.equal(execFileSync('ffprobe', ['-v', 'error', '-select_streams', 'v', '-show_entries', 'stream=width,height', '-of', 'csv=s=x:p=0', join(dir, 'tira.jpg')]).toString().trim(), '1920x90')
  const antes = lanzamientos.filter(o => o === 'ffmpeg').length
  const repetida = Buffer.from(await (await pedir(`/sesiones/${id}/video/0/miniaturas?ventana=0`)).arrayBuffer())
  assert.deepEqual(repetida, imagen)
  assert.equal(lanzamientos.filter(o => o === 'ffmpeg').length, antes, 'la segunda petición sale de la caché')
  for (const consulta of ['', 'ventana=abc', 'ventana=-1', 'ventana=720', 'ventana=01', 'desde=1']) assert.equal((await pedir(`/sesiones/${id}/video/0/miniaturas?${consulta}`)).status, 400, consulta)
  assert.equal((await pedir(`/sesiones/${id}/video/0/miniaturas`)).status, 400)
})

test('miniaturas: una sola a la vez por sesión y 503 si ffmpeg falla', async t => {
  const { motor, pedir } = await iniciar(ClienteFalso, { ffmpeg: '/no/existe', ffprobe: '/no/existe' }); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()
  assert.equal((await pedir(`/sesiones/${id}/video/0/miniaturas?ventana=0`)).status, 503)
  const procesos = []
  const lanzar = () => { const p = new EventEmitter(); p.stdout = new Readable({ read () {} }); p.kill = () => { p.stdout.push(null); p.emit('close', null) }; procesos.push(p); return p }
  const otro = await iniciar(ClienteFalso, { lanzar }); t.after(() => otro.motor.cerrar())
  const { id: id2 } = await (await crear(otro.pedir)).json()
  const primera = otro.pedir(`/sesiones/${id2}/video/0/miniaturas?ventana=0`)
  while (!procesos.length) await new Promise(resolve => setTimeout(resolve, 10))
  assert.equal((await otro.pedir(`/sesiones/${id2}/video/0/miniaturas?ventana=1`)).status, 429)
  procesos[0].stdout.push(Buffer.from([0xff, 0xd8, 0xff, 1])); procesos[0].stdout.push(null); procesos[0].emit('close', 0)
  assert.equal((await primera).status, 200)
})

test('inicio-real y compatible validan los segundos (decimales de hasta 3 cifras)', async t => {
  const { motor, pedir } = await iniciar(ClienteFalso, { ffmpeg: '/no/existe', ffprobe: '/no/existe' }); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()
  for (const q of ['', 'inicio=abc', 'inicio=1.2345', 'inicio=.5', 'inicio=01', 'inicio=86401', 'desde=1']) assert.equal((await pedir(`/sesiones/${id}/video/0/inicio-real?${q}`)).status, 400, q)
  assert.equal((await pedir(`/sesiones/${id}/video/0/compatible?inicio=1.25`)).status, 503)   // decimal válido; falla solo por no haber ffmpeg
  assert.equal((await pedir(`/sesiones/${id}/video/0/compatible?inicio=1.2345`)).status, 400)
  assert.equal((await pedir(`/sesiones/${id}/video/0/subtitulos`)).status, 503)
})

// ── Subtítulos de imagen (PGS) incrustados ─────────────────────────────────────
// Genera una pista PGS mínima: rectángulo blanco (200×60 en 100,100) entre 13 y 14 s y gris-rojo (100×40 en 20,20) entre 21 y 22 s.
function crearPgs (W = 320, H = 240) {
  const seg = (pts, tipo, datos) => Buffer.concat([Buffer.from('PG'), (() => { const b = Buffer.alloc(8); b.writeUInt32BE(Math.round(pts * 90000), 0); return b })(), Buffer.from([tipo]), (() => { const b = Buffer.alloc(2); b.writeUInt16BE(datos.length); return b })(), datos])
  const u16 = (...v) => { const b = Buffer.alloc(v.length * 2); v.forEach((x, i) => b.writeUInt16BE(x, i * 2)); return b }
  const rle = (w, h, color) => { const linea = Buffer.from([0x00, 0xC0 | (w >> 8), w & 255, color, 0x00, 0x00]); return Buffer.concat(Array(h).fill(linea)) }
  const mostrar = (pts, num, x, y, w, h, color, Y) => {
    const pcs = Buffer.concat([u16(W, H), Buffer.from([0x10]), u16(num), Buffer.from([0x80, 0, 0, 1]), u16(0), Buffer.from([0, 0]), u16(x, y)])
    const wds = Buffer.concat([Buffer.from([1, 0]), u16(x, y, w, h)])
    const pal = Buffer.from([0, 0, color, Y, 128, 128, 255])
    const datos = rle(w, h, color)
    const ods = Buffer.concat([u16(0), Buffer.from([0, 0xC0]), Buffer.from([0, (datos.length + 4) >> 8, (datos.length + 4) & 255]), u16(w, h), datos])
    return Buffer.concat([seg(pts, 0x16, pcs), seg(pts, 0x17, wds), seg(pts, 0x14, pal), seg(pts, 0x15, ods), seg(pts, 0x80, Buffer.alloc(0))])
  }
  const borrar = (pts, num) => Buffer.concat([seg(pts, 0x16, Buffer.concat([u16(W, H), Buffer.from([0x10]), u16(num), Buffer.from([0x00, 0, 0, 0])])), seg(pts, 0x80, Buffer.alloc(0))])
  return Buffer.concat([borrar(0.04, 0), mostrar(13, 1, 100, 100, 200, 60, 1, 235), borrar(14, 2), mostrar(21, 3, 20, 20, 100, 40, 2, 81), borrar(22, 4)])
}

test('subtítulos de imagen: se listan como no convertibles y sub=N los incrusta en la imagen en el segundo correcto', { skip: !hayFfmpeg && 'ffmpeg no instalado', timeout: 120000 }, async t => {
  const dir = mkdtempSync(join(tmpdir(), 'tflix-pgs-')); t.after(() => rmSync(dir, { recursive: true, force: true }))
  writeFileSync(join(dir, 'p.sup'), crearPgs())
  execFileSync('ffmpeg', ['-v', 'error', '-y', '-f', 'lavfi', '-i', "color=c=black:s=320x240:r=25:d=30,format=gray,geq=lum='16+8*T'", '-f', 'lavfi', '-i', 'sine=d=30', '-i', join(dir, 'p.sup'),
    '-map', '0:v', '-map', '1:a', '-map', '2:s', '-c:v', 'libx264', '-g', '125', '-keyint_min', '125', '-sc_threshold', '0', '-pix_fmt', 'yuv420p', '-c:a', 'ac3', '-c:s', 'copy', join(dir, 'pgs.mkv')])
  const { motor, pedir } = await iniciar(clienteConVideo(readFileSync(join(dir, 'pgs.mkv')), 'pelicula.mkv')); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()

  const { subtitulos } = await (await pedir(`/sesiones/${id}/video/0/subtitulos`)).json()
  assert.deepEqual(subtitulos.map(p => [p.codec, p.texto]), [['hdmv_pgs_subtitle', false]])
  assert.equal((await pedir(`/sesiones/${id}/video/0/subtitulo/0?desde=0`)).status, 503)   // no se puede pasar a texto

  const salida = join(dir, 'incrustado.mp4')
  const respuesta = await pedir(`/sesiones/${id}/video/0/compatible?inicio=10&audio=0&sub=0`)
  assert.equal(respuesta.status, 200)
  writeFileSync(salida, Buffer.from(await respuesta.arrayBuffer()))
  const [W, H] = execFileSync('ffprobe', ['-v', 'error', '-select_streams', 'v', '-show_entries', 'stream=width,height', '-of', 'csv=s=x:p=0', salida]).toString().trim().split('x').map(Number)
  const pixel = (tau, x, y) => { const f = execFileSync('ffmpeg', ['-v', 'error', '-i', salida, '-an', '-ss', String(tau), '-frames:v', '1', '-pix_fmt', 'gray', '-f', 'rawvideo', '-'], { maxBuffer: 1 << 24 }); return f[y * W + x] }
  const blanco = tau => pixel(tau, 150, 120) > 240
  assert.equal(W, 320); assert.equal(H, 240)
  // El archivo muestra el subtítulo entre 13 y 14 s; el vídeo arranca en 10: debe verse entre τ=3 y τ=4 (±0,25 s por el retardo de reordenación).
  for (const tau of [0.5, 2.5, 2.7]) assert.equal(blanco(tau), false, `τ=${tau}: aún no`)
  for (const tau of [3.4, 3.7]) assert.equal(blanco(tau), true, `τ=${tau}: debe verse`)
  for (const tau of [4.4, 6, 10]) assert.equal(blanco(tau), false, `τ=${tau}: ya no`)
  assert.notEqual(pixel(11.5, 60, 40), pixel(11.5, 300, 230), 'el segundo subtítulo (21–22 s del archivo) se ve en τ=11,5')

  for (const q of ['inicio=1&sub=64', 'inicio=1&sub=01', 'sub=1&inicio=1', 'inicio=1&audio=0&sub=-1']) assert.equal((await pedir(`/sesiones/${id}/video/0/compatible?${q}`)).status, 400, q)
})

test('SALTOS: pedir otra posición mata la conversión anterior y cierra su respuesta (no se acumulan)', async t => {
  const procesos = []
  const lanzar = (orden, args) => {
    const p = new EventEmitter(); p.stdout = new Readable({ read () {} }); p.args = args
    if (orden === 'ffprobe') { p.kill = () => {}; p.stdout.on('end', () => p.emit('close', 0)); queueMicrotask(() => { p.stdout.push('h264\n'); p.stdout.push(null) }); return p }
    if (args.includes('framecrc')) { p.kill = () => {}; p.stdout.on('end', () => p.emit('close', 0)); queueMicrotask(() => { p.stdout.push('#tb 0: 1/1000\n0,   9920,  10000,  40,  36, 0x1\n'); p.stdout.push(null) }); return p }
    p.kill = () => { p.muerto = true; p.stdout.push(null); p.emit('close', null) }
    procesos.push(p); queueMicrotask(() => p.stdout.push(Buffer.from('ftyp-falso')))
    return p
  }
  const { motor, pedir } = await iniciar(ClienteFalso, { lanzar }); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()

  const a = await pedir(`/sesiones/${id}/video/0/compatible?inicio=0`)
  assert.equal(a.status, 200)
  const lectorA = a.body.getReader(); await lectorA.read()   // la conversión A está en marcha
  assert.equal((await pedir(`/sesiones/${id}/video/0/inicio-real?inicio=600`)).status, 200)   // el usuario salta
  assert.equal(procesos[0].muerto, true, 'la conversión anterior debe morir al pedir otra posición')
  const finA = await Promise.race([(async () => { try { while (!(await lectorA.read()).done); } catch {} return 'cerrada' })(), new Promise(r => setTimeout(() => r('abierta'), 2000))])   // fin normal o corte: las dos valen
  assert.equal(finA, 'cerrada', 'su respuesta debe cerrarse para liberar el trabajador de Laravel')

  const b = await pedir(`/sesiones/${id}/video/0/compatible?inicio=10`); assert.equal(b.status, 200)
  const c = await pedir(`/sesiones/${id}/video/0/compatible?inicio=20`); assert.equal(c.status, 200)   // varios saltos seguidos: nunca 429
  assert.equal(procesos[1].muerto, true)
  assert.equal(procesos[2].muerto, undefined, 'la última sigue viva')
  assert.equal(procesos.filter(p => !p.muerto).length, 1)
  await c.body.cancel().catch(() => {})
})

test('SALTOS: las lecturas internas de ffmpeg no agotan el límite de 4 flujos del navegador', async t => {
  // Archivo cuyas lecturas dan un byte y luego no terminan nunca (como un torrent esperando piezas).
  class Lento extends EventEmitter {
    add () { const t = new EventEmitter(); Object.assign(t, { progress: 0, downloaded: 0, downloadSpeed: 0, numPeers: 0, files: [{ name: 'p.mkv', length: 1000, select () {}, createReadStream: () => new Readable({ read () { if (!this.dado) { this.dado = true; this.push(Buffer.from('x')) } } }) }] }); queueMicrotask(() => t.emit('ready')); return t }
    remove (torrent, opciones, cb) { cb?.() }
    destroy (cb) { cb() }
  }
  let entrada
  const lanzar = (orden, args) => {
    const p = new EventEmitter(); p.stdout = new Readable({ read () {} }); p.kill = () => { p.stdout.push(null); p.emit('close', null) }
    if (orden === 'ffprobe') { p.stdout.on('end', () => p.emit('close', 0)); queueMicrotask(() => { p.stdout.push('h264\n'); p.stdout.push(null) }); return p }
    entrada = args[args.indexOf('-i') + 1]
    return p   // ffmpeg «esperando datos»: no produce salida
  }
  const { motor, pedir } = await iniciar(Lento, { lanzar }); t.after(() => motor.cerrar())
  const { id } = await (await crear(pedir)).json()
  const conversion = pedir(`/sesiones/${id}/video/0/compatible?inicio=0`)   // queda esperando
  for (let i = 0; i < 50 && !entrada; i++) await new Promise(r => setTimeout(r, 10))
  const internas = []
  for (let i = 0; i < 6; i++) internas.push(await fetch(entrada, { headers: { range: `bytes=${i * 10}-` } }))   // ffmpeg abre varias lecturas que no terminan
  assert.ok(internas.every(r => r.status === 206))
  const r = await pedir(`/sesiones/${id}/video/0`, { headers: { range: 'bytes=0-1' } })
  assert.notEqual(r.status, 429, 'las lecturas internas no deben contar como flujos del navegador')
  await r.body?.cancel().catch(() => {}); for (const i of internas) await i.body.cancel().catch(() => {})
  conversion.catch(() => {})
})

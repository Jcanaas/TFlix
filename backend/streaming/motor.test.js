import test from 'node:test'
import assert from 'node:assert/strict'
import { EventEmitter } from 'node:events'
import { Readable } from 'node:stream'
import { ServerResponse } from 'node:http'
import { createHash } from 'node:crypto'
import { mkdtempSync, rmSync, readFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import WebTorrent from 'webtorrent'
import { crearMotor } from './motor.js'
import { crearAlmacen } from './almacen.js'
import { validarTorrent } from './metadatos.js'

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
    this.opcionesTorrent = opciones
    const t = new EventEmitter()
    Object.assign(t, { progress: 0.5, downloaded: 5, downloadSpeed: 1, numPeers: 2, files: [{ name: 'pelicula.mp4', length: datos.length, createReadStream: ({ start, end }) => Readable.from([datos.subarray(start, end + 1)]) }, { name: 'mal.html', length: 2 }] })
    queueMicrotask(() => t.emit('ready'))
    return t
  }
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
  assert.equal(ClienteFalso.ultimo.destruido, true); assert.equal((await pedir(`/sesiones/${id}`)).status, 404)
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
  const { motor, pedir } = await iniciar(Local)
  t.after(() => motor.cerrar())
  const respuesta = await pedir('/sesiones', { method: 'POST', headers: { 'content-type': 'application/x-bittorrent' }, body: sembrado.torrentFile })
  assert.equal(respuesta.status, 201)
  const { id } = await respuesta.json()
  let estado
  for (let i = 0; i < 200; i++) {
    estado = await (await pedir(`/sesiones/${id}`)).json()
    if (estado.estado !== 'preparando') break
    await new Promise(resolve => setTimeout(resolve, 10))
  }
  assert.equal(estado.estado, 'listo')
  assert.equal(estado.descargados, 0)
  assert.deepEqual(estado.videos, [{ indice: 0, tamano: contenido.length, tipo: 'video/mp4' }])
  assert.equal(peer.torrents[0].addPeer(`127.0.0.1:${semilla.torrentPort}`), true)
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

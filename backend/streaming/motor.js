import http from 'node:http'
import { randomBytes, timingSafeEqual } from 'node:crypto'
import { mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, extname } from 'node:path'
import { validarTorrent } from './metadatos.js'
import { crearAlmacen } from './almacen.js'

const TIPOS = { '.mp4': 'video/mp4', '.webm': 'video/webm', '.mkv': 'video/x-matroska', '.m4v': 'video/mp4' }
const MAX_CUERPO = 1024 * 1024
const TTL = 5 * 60 * 1000

export function crearMotor ({ secreto, Cliente, trackersPermitidos = [], ttl = TTL, espera = 180000, maxSesiones = 4 }) {
  if (!/^[a-f0-9]{64,128}$/.test(secreto ?? '')) throw Error('Se requiere un secreto hexadecimal de 32 a 64 bytes')
  const sesiones = new Map(); const limpiezas = new Set(); let cerrando = false; let pendientes = 0
  const borrar = (s) => {
    if (!sesiones.delete(s.id)) return
    clearTimeout(s.temporizador)
    for (const flujo of s.flujos) flujo.destroy()
    const limpieza = new Promise(resolve => {
      const terminar = () => { try { rmSync(s.directorio, { recursive: true, force: true }) } catch {} resolve() }
      try { s.cliente.destroy(terminar) } catch { terminar() }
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
  const servidor = http.createServer((req, res) => {
    const auth = req.headers.authorization ?? ''
    const esperado = Buffer.from(`Bearer ${secreto}`); const recibido = Buffer.from(auth)
    if (recibido.length !== esperado.length || !timingSafeEqual(recibido, esperado) || req.headers.origin || req.headers['sec-fetch-site']) return responder(res, 401, { error: 'no autorizado' })
    if (cerrando) return responder(res, 503, { error: 'servicio cerrando' })
    if (req.url === '/sesiones' && req.method === 'POST') {
      if (sesiones.size + pendientes >= maxSesiones) { req.resume(); return responder(res, 429, { error: 'límite de sesiones' }) }
      if (req.headers['content-type'] !== 'application/x-bittorrent') return responder(res, 415, { error: 'tipo no admitido' })
      if (Number(req.headers['content-length']) > MAX_CUERPO) { req.resume(); return responder(res, 413, { error: 'torrent demasiado grande' }) }
      pendientes++
      let pendiente = true
      const liberar = () => { if (pendiente) { pendiente = false; pendientes-- } }
      req.on('close', liberar)
      let total = 0; const partes = []; let excedido = false
      req.on('data', parte => { total += parte.length; if (total > MAX_CUERPO) { excedido = true; partes.length = 0 } else if (!excedido) partes.push(parte) })
      req.on('end', () => {
        liberar()
        if (excedido) return responder(res, 413, { error: 'torrent demasiado grande' })
        if (sesiones.size >= maxSesiones) return responder(res, 429, { error: 'límite de sesiones' })
        const datos = Buffer.concat(partes)
        try { validarTorrent(datos, trackersPermitidos) } catch { return responder(res, 400, { error: 'torrent inválido o tracker no permitido' }) }
        let cliente; let directorio; let s
        try {
          directorio = mkdtempSync(join(tmpdir(), 'tflix-stream-'))
          cliente = new Cliente({ dht: false, lsd: false, utPex: false, natUpnp: false, natPmp: false, webSeeds: false, maxConns: 30 })
          s = { id: randomBytes(32).toString('hex'), cliente, directorio, estado: 'preparando', videos: [], flujos: new Set() }
          sesiones.set(s.id, s); tocar(s)
          cliente.on('error', () => { s.estado = 'error' })
          const torrent = cliente.add(datos, { store: crearAlmacen(directorio), deselect: true, destroyStoreOnDestroy: true, storeCacheSlots: 0 })
          s.torrent = torrent
          torrent.on('error', () => { s.estado = 'error' })
          torrent.on('ready', () => {
            if (!sesiones.has(s.id)) return
            s.videos = torrent.files.map((archivo, indice) => ({ archivo, indice, tipo: TIPOS[extname(archivo.name).toLowerCase()] })).filter(v => v.tipo && Number.isSafeInteger(v.archivo.length) && v.archivo.length > 0)
            s.estado = s.videos.length ? 'listo' : 'sin_video'
          })
          responder(res, 201, { id: s.id, estado: s.estado })
        } catch {
          if (s) { borrar(s); return responder(res, 500, { error: 'no se pudo iniciar' }) }
          if (cliente) { try { cliente.destroy(() => {}) } catch {} }
          if (directorio) { try { rmSync(directorio, { recursive: true, force: true }) } catch {} }
          return responder(res, 500, { error: 'no se pudo iniciar' })
        }
      })
      return
    }
    const coincidencia = /^\/sesiones\/([a-f0-9]{64})(?:\/(video)\/(0|[1-9]\d*))?$/.exec(req.url)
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
      s.flujos.add(flujo)
      const limpiar = () => { s.flujos.delete(flujo); flujo.destroy() }
      res.on('close', limpiar); flujo.on('error', () => res.destroy()); flujo.on('data', () => { tocar(s); res.setTimeout(espera) })
      res.setTimeout(espera, () => res.destroy())
      const cabeceras = { 'Content-Type': video.tipo, 'Content-Length': fin - inicio + 1, 'Accept-Ranges': 'bytes', 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff', 'Content-Disposition': 'inline' }
      if (rango !== undefined) cabeceras['Content-Range'] = `bytes ${inicio}-${fin}/${longitud}`
      res.writeHead(rango === undefined ? 200 : 206, cabeceras); flujo.pipe(res)
      return
    }
    responder(res, 405, { error: 'método no permitido' })
  })
  servidor.requestTimeout = 15000; servidor.headersTimeout = 10000; servidor.maxHeadersCount = 32
  return { servidor, cerrar: async () => { cerrando = true; for (const s of sesiones.values()) borrar(s); const cierre = new Promise(resolve => servidor.close(resolve)); servidor.closeAllConnections(); await cierre; await Promise.all(limpiezas) } }
}

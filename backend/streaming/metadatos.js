// Lector acotado: solo valida; WebTorrent recibe los bytes originales intactos.
export function validarTorrent (buffer, trackersPermitidos = []) {
  let i = 0; let nodos = 0
  function leer (profundidad = 0) {
    if (++nodos > 50000 || profundidad > 32 || i >= buffer.length) throw Error('metadatos')
    const inicio = i; const c = buffer[i++]
    if (c === 105) {
      const fin = buffer.indexOf(101, i)
      if (fin < 0) throw Error('entero')
      const texto = buffer.subarray(i, fin).toString('ascii')
      if (!/^(0|[1-9]\d*)$/.test(texto)) throw Error('entero')
      i = fin + 1; const n = Number(texto)
      if (!Number.isSafeInteger(n)) throw Error('entero')
      return n
    }
    if (c === 108 || c === 100) {
      const lista = []; const mapa = Object.create(null); let anterior = null
      while (i < buffer.length && buffer[i] !== 101) {
        if (c === 108) lista.push(leer(profundidad + 1))
        else {
          const clave = leer(profundidad + 1)
          if (!Buffer.isBuffer(clave) || (anterior && Buffer.compare(anterior, clave) >= 0)) throw Error('clave')
          anterior = clave; const nombre = clave.toString('utf8')
          if (Object.hasOwn(mapa, nombre)) throw Error('clave')
          mapa[nombre] = leer(profundidad + 1)
        }
      }
      if (buffer[i++] !== 101) throw Error('fin')
      return c === 108 ? lista : mapa
    }
    if (c < 48 || c > 57) throw Error('cadena')
    const dos = buffer.indexOf(58, inicio)
    if (dos < 0 || dos - inicio > 8) throw Error('cadena')
    const texto = buffer.subarray(inicio, dos).toString('ascii')
    if (!/^(0|[1-9]\d*)$/.test(texto)) throw Error('cadena')
    const fin = dos + 1 + Number(texto)
    if (fin > buffer.length) throw Error('cadena')
    i = fin; return buffer.subarray(dos + 1, fin)
  }
  const raiz = leer()
  const info = raiz?.info
  if (i !== buffer.length || !info || Array.isArray(info) || Buffer.isBuffer(info)) throw Error('info')
  const validarTracker = valor => {
    if (!Buffer.isBuffer(valor) || valor.length > 2048) throw Error('tracker')
    let url
    try { url = new URL(valor.toString('utf8')) } catch { throw Error('tracker') }
    if (!['https:', 'http:', 'udp:'].includes(url.protocol) || url.username || url.password || !trackersPermitidos.includes(url.hostname.toLowerCase())) throw Error('tracker')
  }
  if (raiz.announce !== undefined) validarTracker(raiz.announce)
  if (raiz['announce-list'] !== undefined) {
    if (!Array.isArray(raiz['announce-list']) || raiz['announce-list'].length > 50) throw Error('trackers')
    for (const nivel of raiz['announce-list']) {
      if (!Array.isArray(nivel) || nivel.length > 50) throw Error('trackers')
      for (const tracker of nivel) validarTracker(tracker)
    }
  }
  const componente = (v) => Buffer.isBuffer(v) && v.length > 0 && v.length <= 255 && !/[\/\\\0]/.test(v.toString('utf8')) && !['.', '..'].includes(v.toString('utf8'))
  if (!componente(info.name)) throw Error('nombre')
  let total = 0
  if (Array.isArray(info.files)) {
    if (!info.files.length || info.files.length > 1000) throw Error('archivos')
    for (const f of info.files) {
      if (!Number.isSafeInteger(f.length) || !Array.isArray(f.path) || !f.path.length || f.path.length > 32 || !f.path.every(componente)) throw Error('archivo')
      total += f.length
    }
  } else total = info.length
  const pieza = info['piece length']; const piezas = info.pieces
  if (!Number.isSafeInteger(total) || total < 1 || total > 20 * 1024 ** 3 || !Number.isSafeInteger(pieza) || pieza < 16384 || pieza > 4 * 1024 ** 2 || !Buffer.isBuffer(piezas) || piezas.length !== Math.ceil(total / pieza) * 20) throw Error('limites')
}

export function validarMagnet (magnet, trackersPermitidos = []) {
  if (typeof magnet !== 'string' || magnet.length > 16384 || !magnet.startsWith('magnet:?')) throw Error('magnet')
  let url
  try { url = new URL(magnet) } catch { throw Error('magnet') }
  if (url.protocol !== 'magnet:' || url.hostname || url.pathname || url.hash) throw Error('magnet')
  for (const clave of url.searchParams.keys()) if (!['xt', 'dn', 'tr'].includes(clave)) throw Error('magnet')
  const xt = url.searchParams.getAll('xt')
  if (xt.length !== 1 || !/^urn:btih:[a-f0-9]{40}$/i.test(xt[0])) throw Error('infohash')
  const nombre = url.searchParams.getAll('dn')
  if (nombre.length > 1 || (nombre[0] && (nombre[0].length > 500 || /[\x00-\x1f\x7f]/.test(nombre[0])))) throw Error('nombre')
  const trackers = url.searchParams.getAll('tr')
  if (!trackers.length || trackers.length > 20) throw Error('trackers')
  const permitidos = new Set(trackersPermitidos.map(host => String(host).toLowerCase()))
  for (const tracker of trackers) {
    if (tracker.length > 2048) throw Error('tracker')
    let destino
    try { destino = new URL(tracker) } catch { throw Error('tracker') }
    if (!['udp:', 'http:', 'https:', 'ws:', 'wss:'].includes(destino.protocol)
      || !/^(?=.{1,253}$)[a-z0-9-]+(?:\.[a-z0-9-]+)+$/i.test(destino.hostname)
      || !permitidos.has(destino.hostname.toLowerCase())
      || destino.username || destino.password || destino.search || destino.hash
      || (destino.port && (+destino.port < 1 || +destino.port > 65535))) throw Error('tracker')
  }
  return { infoHash: xt[0].slice('urn:btih:'.length).toLowerCase(), trackers }
}

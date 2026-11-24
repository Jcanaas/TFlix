import dns from 'node:dns'
import net from 'node:net'
import { pathToFileURL } from 'node:url'
import { Agent, fetch, setGlobalDispatcher } from 'undici'

const TRACKERS = [
  'udp://tracker.opentrackr.org:1337/announce',
  'udp://tracker.demonii.com:1337/announce',
  'udp://tracker.openbittorrent.com:6969/announce',
  'udp://tracker.torrent.eu.org:451/announce',
  'udp://exodus.desync.com:6969/announce',
  'udp://open.stealth.si:80/announce',
  'udp://tracker.dler.org:6969/announce'
]
const cacheDns = new Map()
const hosts1337x = ['1337x.to', '1337x.st', 'x1337x.ws', '1337xx.to']
let indiceHost1337x = 0

export async function resolverDoh (hostname) {
  if (cacheDns.has(hostname)) return cacheDns.get(hostname)
  for (const servidor of ['1.1.1.1', '1.0.0.1']) {
    try {
      const respuesta = await fetch(`https://${servidor}/dns-query?name=${encodeURIComponent(hostname)}&type=A`, {
        headers: { accept: 'application/dns-json' }, signal: AbortSignal.timeout(2500)
      })
      if (!respuesta.ok) continue
      const datos = await respuesta.json()
      const registro = datos.Answer?.find(item => item.type === 1 && typeof item.data === 'string' && net.isIPv4(item.data))
      if (registro) {
        const salida = { address: registro.data, family: 4 }
        cacheDns.set(hostname, salida)
        return salida
      }
    } catch {}
  }
  return null
}

export const lookup = (hostname, options, callback) => {
  if (net.isIP(hostname)) return dns.lookup(hostname, options, callback)
  resolverDoh(hostname).then(doh => {
    if (!doh) return dns.lookup(hostname, options, callback)
    if (options?.all) return callback(null, [{ address: doh.address, family: doh.family }])
    return callback(null, doh.address, doh.family)
  }).catch(() => dns.lookup(hostname, options, callback))
}

setGlobalDispatcher(new Agent({ connect: { lookup } }))

export async function fetchWithRetries (url, opciones = {}, reintentos = 2) {
  let ultimoError
  for (let intento = 0; intento <= reintentos; intento++) {
    const controlador = new AbortController()
    const temporizador = setTimeout(() => controlador.abort(), 6000)
    try {
      const respuesta = await fetch(url, {
        ...opciones,
        headers: { 'user-agent': 'TFlix/1.0', ...(opciones.headers || {}) },
        signal: controlador.signal
      })
      if (!respuesta.ok) throw new Error(`HTTP ${respuesta.status}`)
      return respuesta
    } catch (error) {
      ultimoError = error
    } finally {
      clearTimeout(temporizador)
    }
  }
  throw ultimoError || new Error('fuente no disponible')
}

export function parseSize (valor) {
  if (typeof valor === 'number' && Number.isFinite(valor) && valor >= 0) return Math.round(valor)
  if (typeof valor !== 'string') return null
  if (/^\d+$/.test(valor.trim())) {
    const bytes = Number(valor.trim())
    return Number.isSafeInteger(bytes) ? bytes : null
  }
  const coincidencia = valor.trim().replace(',', '.').match(/^([0-9]+(?:\.[0-9]+)?)\s*(B|KB|MB|GB|TB|KiB|MiB|GiB|TiB)$/i)
  if (!coincidencia) return null
  const unidad = coincidencia[2].toUpperCase()
  const potencia = { B: 0, KB: 1, MB: 2, GB: 3, TB: 4, KIB: 1, MIB: 2, GIB: 3, TIB: 4 }[unidad]
  const base = unidad.endsWith('IB') ? 1024 : 1000
  const bytes = Number(coincidencia[1]) * (base ** potencia)
  return Number.isSafeInteger(Math.round(bytes)) ? Math.round(bytes) : null
}

export function formatBytes (bytes) {
  if (!Number.isFinite(bytes) || bytes < 0) return 'desconocido'
  if (bytes < 1024) return `${bytes} B`
  const unidades = ['KiB', 'MiB', 'GiB', 'TiB']
  let tamano = bytes
  let indice = -1
  do { tamano /= 1024; indice++ } while (tamano >= 1024 && indice < unidades.length - 1)
  return `${tamano.toFixed(1)} ${unidades[indice]}`
}

export function unescapeEntities (texto = '') {
  return String(texto).replace(/&(#x[\da-f]+|#\d+|amp|quot|apos|#39|lt|gt);/gi, (entidad, codigo) => {
    const lower = codigo.toLowerCase()
    if (lower === 'amp') return '&'
    if (lower === 'quot') return '"'
    if (lower === 'apos' || lower === '#39') return "'"
    if (lower === 'lt') return '<'
    if (lower === 'gt') return '>'
    const numero = lower.startsWith('#x') ? Number.parseInt(lower.slice(2), 16) : Number.parseInt(lower.slice(1), 10)
    return Number.isFinite(numero) && numero >= 0 && numero <= 0x10ffff ? String.fromCodePoint(numero) : entidad
  })
}

export function buildMagnet (infoHash, nombre) {
  if (!/^[a-f\d]{40}$/i.test(infoHash)) throw new Error('infoHash inválido')
  return `magnet:?xt=urn:btih:${infoHash.toLowerCase()}&dn=${encodeURIComponent(nombre)}${TRACKERS.map(tracker => `&tr=${encodeURIComponent(tracker)}`).join('')}`
}

function fuente (nombre, infoHash, origen, tamano, semillas, leechers) {
  if (typeof nombre !== 'string' || !/^[a-f\d]{40}$/i.test(infoHash)) return null
  const nombreLimpio = unescapeEntities(nombre).replace(/[\x00-\x1f\x7f]/g, '').trim().slice(0, 500)
  if (!nombreLimpio || /https?:\/\/|magnet:|passkey|api[_ -]?key|authorization/i.test(nombreLimpio)) return null
  return {
    name: nombreLimpio, infoHash: infoHash.toLowerCase(), source: origen,
    sizeBytes: parseSize(tamano), seeders: numero(semillas), leechers: numero(leechers),
    magnet: buildMagnet(infoHash, nombreLimpio)
  }
}

function numero (valor) {
  const parsed = Number.parseInt(String(valor ?? ''), 10)
  return Number.isSafeInteger(parsed) && parsed >= 0 ? parsed : 0
}

async function yts (consulta) {
  for (const host of ['yts.rs', 'yts.am', 'yts.mx']) {
    try {
      const url = `https://${host}/api/v2/list_movies.json?limit=50&query_term=${encodeURIComponent(consulta)}`
      const datos = await (await fetchWithRetries(url)).json()
      if (datos.status !== 'ok' || !Array.isArray(datos.data?.movies)) return []
      return datos.data.movies.flatMap(movie => (Array.isArray(movie.torrents) ? movie.torrents : []).map(torrent => {
        const nombre = `${movie.title_long || movie.title || ''} [${torrent.quality || 'desconocida'} ${torrent.type || ''}]`.trim()
        return fuente(nombre, torrent.hash, 'yts', torrent.size_bytes ?? torrent.size, torrent.seeds, torrent.peers)
      }).filter(Boolean))
    } catch {}
  }
  return null
}

async function pirateBay (consulta, kind, sufijo = '') {
  try {
    const url = `https://apibay.org/q.php?q=${encodeURIComponent(`${consulta}${sufijo}`)}`
    const datos = await (await fetchWithRetries(url)).json()
    if (!Array.isArray(datos)) return []
    const categorias = kind === 'movie' ? new Set(['201', '202', '207', '209']) : new Set(['205', '208'])
    return datos.filter(torrent => torrent.info_hash && !/^0{40}$/.test(torrent.info_hash) && String(torrent.id) !== '0'
      && categorias.has(String(torrent.category)))
      .map(torrent => fuente(torrent.name, torrent.info_hash, 'thepiratebay', torrent.size, torrent.seeders, torrent.leechers))
      .filter(Boolean)
  } catch { return null }
}

function extraerCelda (fila, clase) {
  const celda = fila.match(new RegExp(`<td[^>]*class=["'][^"']*${clase}[^"']*["'][^>]*>([\\s\\S]*?)<\\/td>`, 'i'))
  return celda ? celda[1].replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim() : ''
}

function nombreEnlace (fila) {
  const ancla = fila.match(/<a[^>]+href=["']\/torrent\/[^"']+["'][^>]*>([\s\S]*?)<\/a>/i)
  return ancla ? ancla[1].replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim() : ''
}

function coincideConsulta (nombre, consulta) {
  const stop = new Set(['the', 'a', 'an', 'of', 'and', 'or', 'to'])
  const palabras = consulta.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').split(/[^a-z0-9]+/).filter(p => p && !stop.has(p))
  const destino = nombre.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
  return palabras.every(palabra => destino.includes(palabra))
}

async function buscar1337x (consulta, categoria) {
  const host = hosts1337x[indiceHost1337x++ % hosts1337x.length]
  const queryPath = consulta.trim().split(/\s+/).join('+')
  try {
    const html = await (await fetchWithRetries(`https://${host}/category-search/${queryPath}/${categoria}/1/`)).text()
    const filas = [...html.matchAll(/<tr\b[\s\S]*?<\/tr>/gi)].map(match => match[0])
    const candidatas = filas.flatMap(fila => {
      const href = fila.match(/href=["'](\/torrent\/[^"']+)["']/i)?.[1]
      const nombre = unescapeEntities(nombreEnlace(fila))
      if (!href || !nombre || !coincideConsulta(nombre, consulta)) return []
      return [{ href, nombre, semillas: numero(extraerCelda(fila, 'coll-2')), leechers: numero(extraerCelda(fila, 'coll-3')), tamano: extraerCelda(fila, 'coll-4') }]
    }).sort((a, b) => b.semillas - a.semillas).slice(0, 8)
    return (await Promise.all(candidatas.map(async item => {
      try {
        const detalle = await (await fetchWithRetries(`https://${host}${item.href}`)).text()
        const magnet = detalle.match(/magnet:\?xt=urn:btih:[^"'<>\s]+/i)?.[0]
        const hash = magnet?.match(/urn:btih:([a-f\d]{40})/i)?.[1]
        return hash ? fuente(item.nombre, hash, '1337x', item.tamano, item.semillas, item.leechers) : null
      } catch { return null }
    }))).filter(Boolean)
  } catch { return null }
}

function etiquetaXml (bloque, etiqueta) {
  const regex = new RegExp(`<${etiqueta}[^>]*>([\\s\\S]*?)<\\/${etiqueta}>`, 'i')
  return unescapeEntities(bloque.match(regex)?.[1]?.trim() || '')
}

async function nyaa (consulta) {
  let respondio = false
  const resultados = []
  for (const categoria of ['1_0', '1_3']) {
    try {
      const url = `https://nyaa.si/?page=rss&q=${encodeURIComponent(consulta)}&c=${categoria}&f=0&s=seeders&o=desc`
      const xml = await (await fetchWithRetries(url)).text()
      respondio = true
      for (const bloque of xml.match(/<item>[\s\S]*?<\/item>/gi) || []) {
        const nombre = etiquetaXml(bloque, 'title')
        const hash = etiquetaXml(bloque, 'nyaa:infoHash')
        const item = fuente(nombre, hash, 'nyaa', etiquetaXml(bloque, 'nyaa:size'), etiquetaXml(bloque, 'nyaa:seeders'), etiquetaXml(bloque, 'nyaa:leechers'))
        if (item) resultados.push(item)
      }
    } catch {}
  }
  return respondio ? resultados : null
}

export function subspleaseStreams (valor, salida = [], contexto = {}) {
  if (!valor) return salida
  if (typeof valor === 'string') {
    const hash = valor.match(/urn:btih:([a-f\d]{40})/i)?.[1]
    if (hash) salida.push(fuente(`${contexto.nombre || 'SubsPlease anime'}${contexto.resolucion ? ` [${contexto.resolucion}]` : ''}`, hash, 'subsplease', contexto.tamano, contexto.semillas, contexto.leechers))
    return salida
  }
  if (typeof valor !== 'object') return salida
  if (Array.isArray(valor)) {
    for (const elemento of valor) subspleaseStreams(elemento, salida, contexto)
    return salida
  }

  const nombre = valor.release || valor.name || valor.title || contexto.nombre
  const tamano = valor.release_size || valor.size || contexto.tamano
  const semillas = valor.seeders ?? contexto.semillas
  const leechers = valor.leechers ?? contexto.leechers
  const resoluciones = ['1080', '1080p', '720', '720p', '480', '480p']
  const mejor = resoluciones.find(resolucion => Object.hasOwn(valor, resolucion))
  if (mejor) {
    subspleaseStreams(valor[mejor], salida, { nombre, tamano, semillas, leechers, resolucion: mejor.replace(/p$/, '') })
    return salida
  }

  const magnet = Object.values(valor).find(item => typeof item === 'string' && /magnet:\?xt=urn:btih:[a-f\d]{40}/i.test(item))
  if (magnet) {
    subspleaseStreams(magnet, salida, { nombre, tamano, semillas, leechers, resolucion: contexto.resolucion })
    return salida.filter(Boolean)
  }
  for (const [clave, hijo] of Object.entries(valor)) {
    subspleaseStreams(hijo, salida, { ...contexto, nombre: nombre || clave, tamano, semillas, leechers })
  }
  return salida
}

async function subsplease () {
  try {
    const datos = await (await fetchWithRetries('https://subsplease.org/api/')).json()
    const candidatos = subspleaseStreams(datos)
    const peso = nombre => /1080/i.test(nombre) ? 0 : /720/i.test(nombre) ? 1 : /480/i.test(nombre) ? 2 : 3
    return candidatos.sort((a, b) => peso(a.name) - peso(b.name))
  } catch { return null }
}

export async function searchSources (consulta, kind, limit = 15, spanish = false) {
  const tareas = []
  if (kind === 'movie') {
    tareas.push(() => yts(consulta), () => pirateBay(consulta, kind), () => buscar1337x(consulta, 'Movies'))
  } else if (kind === 'tv') {
    tareas.push(() => pirateBay(consulta, kind), () => buscar1337x(consulta, 'TV'))
  } else if (kind === 'anime') {
    tareas.push(() => nyaa(consulta), () => subsplease(), () => buscar1337x(consulta, 'Anime'))
  } else {
    throw new Error('kind debe ser movie, tv o anime')
  }
  if (spanish && kind !== 'anime') {
    tareas.push(() => pirateBay(consulta, kind, ' castellano'), () => buscar1337x(`${consulta} castellano`, kind === 'movie' ? 'Movies' : 'TV'))
  }

  let respondidas = 0
  const encontrados = []
  const pendientes = tareas.map(tarea => tarea().then(items => {
    if (items !== null) {
      respondidas++
      encontrados.push(...items)
    }
  }).catch(() => {}))
  let temporizador
  await Promise.race([Promise.all(pendientes), new Promise(resolve => {
    temporizador = setTimeout(resolve, 9000)
    temporizador.unref()
  })])
  clearTimeout(temporizador)
  if (!respondidas) throw new Error('No respondió ninguna fuente de torrents.')

  const unicos = new Map()
  for (const item of encontrados) if (!unicos.has(item.infoHash)) unicos.set(item.infoHash, item)
  const salida = [...unicos.values()].map(item => ({
    ...item,
    spanish: /\b(castellano|español|espanol|spanish|espa|cast|dual)\b/i.test(item.name)
  })).sort((a, b) => (spanish ? Number(b.spanish) - Number(a.spanish) : 0) || b.seeders - a.seeders)

  return salida.slice(0, Math.max(1, Math.min(100, Number(limit) || 15))).map(({ name, magnet, seeders, leechers, sizeBytes, source, spanish: es }) => ({
    name, magnet, seeders, leechers, size: formatBytes(sizeBytes), source, spanish: es
  }))
}

function opciones (args) {
  const salida = { kind: null, limit: 15, json: false, spanish: false }
  for (let i = 0; i < args.length; i++) {
    if (args[i] === '--kind') salida.kind = args[++i]
    else if (args[i] === '--limit') salida.limit = Number(args[++i])
    else if (args[i] === '--json') salida.json = true
    else if (args[i] === '--spanish') salida.spanish = true
  }
  return salida
}

async function main () {
  const [accion, consulta, ...resto] = process.argv.slice(2)
  if (accion !== 'search' || !consulta?.trim() || consulta.length > 255) throw new Error('Uso: node search.mjs search "consulta" --kind movie|tv|anime --limit N --json [--spanish]')
  const config = opciones(resto)
  const resultados = await searchSources(consulta.trim(), config.kind, config.limit, config.spanish)
  process.stdout.write(`${JSON.stringify(resultados)}\n`)
  process.exit(0)
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  main().catch(error => {
    process.stderr.write(`${error.message || 'No se pudo buscar fuentes.'}\n`)
    process.exit(1)
  })
}

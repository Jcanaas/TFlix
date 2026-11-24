import test from 'node:test'
import assert from 'node:assert/strict'
import { MockAgent, getGlobalDispatcher, setGlobalDispatcher } from 'undici'
import { buildMagnet, formatBytes, lookup, parseSize, searchSources, subspleaseStreams, unescapeEntities } from './search.mjs'

test('utilidades de tamaño, entidades y magnet', () => {
  assert.equal(parseSize('1.5 GB'), Math.round(1.5 * 1000 ** 3))
  assert.equal(parseSize('2 GiB'), 2 * 1024 ** 3)
  assert.equal(parseSize('no size'), null)
  assert.equal(formatBytes(1024), '1.0 KiB')
  assert.equal(unescapeEntities('A&amp;B &#39;ok&#39; &lt;x&gt;'), "A&B 'ok' <x>")
  assert.match(buildMagnet('A'.repeat(40), 'Título y test'), /xt=urn:btih:a{40}&dn=T%C3%ADtulo%20y%20test/)
  assert.throws(() => buildMagnet('hash-no-valido', 'test'))
})

test('SubsPlease conserva solo la mejor resolución por release', () => {
  const datos = {
    release: 'Anime episode',
    1080: { magnet: `magnet:?xt=urn:btih:${'a'.repeat(40)}`, release_size: '1 GiB' },
    720: { magnet: `magnet:?xt=urn:btih:${'b'.repeat(40)}`, release_size: '700 MiB' },
  }
  const resultado = subspleaseStreams(datos)
  assert.equal(resultado.length, 1)
  assert.equal(resultado[0].infoHash, 'a'.repeat(40))
  assert.match(resultado[0].name, /1080/)
})

test('lookup usa DoH y respeta el callback all de Node', async t => {
  const anterior = getGlobalDispatcher()
  const agente = new MockAgent()
  agente.disableNetConnect()
  agente.get('https://1.1.1.1').intercept({ path: '/dns-query?name=doh-fixture.invalid&type=A' })
    .reply(200, { Answer: [{ type: 28, data: '::1' }, { type: 1, data: '203.0.113.8' }] })
  setGlobalDispatcher(agente)
  t.after(async () => { await agente.close(); setGlobalDispatcher(anterior) })
  const direcciones = await new Promise((resolve, reject) => lookup('doh-fixture.invalid', { all: true }, (error, salida) => error ? reject(error) : resolve(salida)))
  assert.deepEqual(direcciones, [{ address: '203.0.113.8', family: 4 }])
})

test('busca en paralelo y devuelve JSON ordenado con las fuentes contestadas', async t => {
  const anterior = getGlobalDispatcher()
  const agente = new MockAgent()
  agente.disableNetConnect()
  setGlobalDispatcher(agente)
  t.after(async () => { await agente.close(); setGlobalDispatcher(anterior) })

  agente.get('https://yts.rs').intercept({ path: requestPath => requestPath.startsWith('/api/v2/list_movies.json?') }).reply(200, {
    status: 'ok', data: { movies: [{ title_long: 'Matrix', torrents: [{ hash: 'a'.repeat(40), quality: '1080p', type: 'bluray', size_bytes: 1000, seeds: 10, peers: 2 }] }] },
  })
  agente.get('https://apibay.org').intercept({ path: requestPath => requestPath.startsWith('/q.php?') }).reply(200, [
    { id: '2', category: '201', info_hash: 'b'.repeat(40), name: 'Matrix castellano', size: '1 GB', seeders: '3', leechers: '1' },
    { id: '0', category: '201', info_hash: '0'.repeat(40), name: 'falso', size: '1 GB', seeders: '99' },
  ])
  agente.get('https://1337x.to').intercept({ path: '/category-search/Matrix/Movies/1/' }).reply(200, '<tr><td class="coll-1 name"><a href="/torrent/111/matrix">Matrix 1080p</a></td><td class="coll-2 seeds">15</td><td class="coll-3 leeches">2</td><td class="coll-4 size">1.2 GB</td></tr>')
  agente.get('https://1337x.to').intercept({ path: '/torrent/111/matrix' }).reply(200, `<a href="magnet:?xt=urn:btih:${'c'.repeat(40)}&dn=Matrix">Magnet</a>`)

  const resultados = await searchSources('Matrix', 'movie', 5, true)
  assert.equal(resultados.length, 3)
  assert.equal(resultados[0].source, 'thepiratebay')
  assert.equal(resultados[0].spanish, true)
  assert.equal(resultados[1].source, '1337x')
  assert.equal(resultados[2].source, 'yts')
  assert.match(resultados[0].magnet, /urn:btih:b{40}/)
})

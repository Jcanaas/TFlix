/* Service worker de TFlix: solo guarda recursos estáticos públicos (JS, CSS, fuentes e iconos
   con huella). Nunca toca vídeo, API, cuenta, imágenes subidas ni páginas: todo eso va a la red. */
const VERSION = 'tflix-estaticos-v1';
const PREFIJOS = ['/build/assets/', '/iconos/'];

function esRecursoEstatico(url, metodo, origen) {
    if (metodo !== 'GET') return false;
    let u;
    try { u = new URL(url, origen); } catch { return false; }
    if (u.origin !== origen || u.search) return false;
    return PREFIJOS.some((p) => u.pathname.startsWith(p) && u.pathname.length > p.length && !u.pathname.includes('..'));
}

if (typeof self !== 'undefined' && typeof self.addEventListener === 'function') {
    self.addEventListener('install', () => self.skipWaiting());
    self.addEventListener('activate', (e) => e.waitUntil(
        caches.keys()
            .then((claves) => Promise.all(claves.filter((c) => c !== VERSION).map((c) => caches.delete(c))))
            .then(() => self.clients.claim()),
    ));
    self.addEventListener('fetch', (e) => {
        const p = e.request;
        if (p.headers.has('range') || !esRecursoEstatico(p.url, p.method, self.location.origin)) return;
        e.respondWith(caches.open(VERSION).then(async (cache) => {
            const guardado = await cache.match(p);
            if (guardado) return guardado;
            const respuesta = await fetch(p);
            if (respuesta.ok && respuesta.type === 'basic' && respuesta.status === 200) cache.put(p, respuesta.clone());
            return respuesta;
        }));
    });
}

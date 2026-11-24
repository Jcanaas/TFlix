import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const codigo = readFileSync(new URL('../public/sw.js', import.meta.url), 'utf8');
const { esRecursoEstatico } = vm.runInContext(`${codigo}; ({ esRecursoEstatico })`, vm.createContext({ URL }));
const O = 'https://tflix.test';

test('el service worker solo admite recursos estáticos públicos GET del mismo origen', () => {
    assert.equal(esRecursoEstatico(`${O}/build/assets/app-abc.js`, 'GET', O), true);
    assert.equal(esRecursoEstatico(`${O}/iconos/icono-192.png`, 'GET', O), true);
});

test('nunca cachea vídeo, API, cuenta, imágenes subidas, páginas ni otros orígenes', () => {
    for (const ruta of ['/reproducciones/1/video/0', '/catalogo/peliculas', '/comunidad/usuario', '/comunidad/imagenes/a.png', '/', '/pelicula/550', '/sw.js', '/build/assets/', '/build/assets/../../.env']) {
        assert.equal(esRecursoEstatico(`${O}${ruta}`, 'GET', O), false, ruta);
    }
    assert.equal(esRecursoEstatico('https://otro.test/build/assets/app.js', 'GET', O), false);
    assert.equal(esRecursoEstatico(`${O}/build/assets/app.js`, 'POST', O), false);
    assert.equal(esRecursoEstatico(`${O}/build/assets/app.js?x=1`, 'GET', O), false);
});

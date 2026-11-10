<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FuentesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.lat_team.token' => 'lat-secret', 'services.torrenteros.token' => 'torrent-secret']);
        Http::preventStrayRequests();
    }

    private function fila(int $id, string $nombre, string $dominio = 'lat-team.com'): array
    {
        return ['id' => $id, 'attributes' => ['name' => $nombre, 'size' => 100, 'seeders' => 2,
            'download_link' => "https://$dominio/api/download/passkey-privada"]];
    }

    public function test_busca_en_ambos_proveedores_ordena_y_no_filtra_secretos(): void
    {
        Http::fake([
            'lat-team.com/*' => Http::response(['data' => [
                $this->fila(1, 'Otro Latino 2160p'), $this->fila(2, 'Serie Castellano 720p'),
                $this->fila(3, 'Serie VOSE Español España 2160p'), $this->fila(4, 'Serie torrent-secret 1080p'),
                $this->fila(5, 'Serie passkey-privada 1080p'), $this->fila(6, 'Serie https://ejemplo.test/token'),
            ]]),
            'torrenteros.org/*' => Http::response(['data' => [$this->fila(7, 'Serie Castellano 1080p', 'torrenteros.org')]]),
        ]);
        $respuesta = $this->getJson('/catalogo/fuentes?tipo=serie&id=42&nombre=Serie&temporada=0&episodio=1');
        $respuesta->assertOk()->assertJsonCount(4, 'fuentes')->assertJsonPath('fuentes.0.id', '7')
            ->assertJsonPath('fuentes.1.id', '2')->assertJsonPath('fuentes.2.idioma', 'latino')
            ->assertJsonPath('fuentes.3.idioma', 'desconocido')->assertJsonPath('proveedores.1.estado', 'ok');
        $this->assertSame(['proveedor', 'id', 'nombre', 'idioma', 'calidad', 'tamano', 'semillas', 'referencia'], array_keys($respuesta->json('fuentes.0')));
        $this->assertStringNotContainsString('secret', $respuesta->getContent());
        $this->assertStringNotContainsString('passkey', $respuesta->getContent());
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r['seasonNumber'] === 0 && $r['episodeNumber'] === 1 && $r['page'] === 1 && $r['tmdbId'] === 42);
    }

    public function test_busca_episodio_cero_en_ambos_proveedores(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);
        $this->getJson('/catalogo/fuentes?tipo=serie&id=42&nombre=Serie&temporada=0&episodio=0')
            ->assertOk()->assertExactJson(['fuentes' => [], 'proveedores' => [
                ['nombre' => 'lat-team', 'estado' => 'ok'], ['nombre' => 'torrenteros', 'estado' => 'ok'],
            ]]);
        foreach (['lat-team.com', 'torrenteros.org'] as $dominio) {
            Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://'.$dominio.'/')
                && $r['seasonNumber'] === 0 && $r['episodeNumber'] === 0 && $r['tmdbId'] === 42);
        }
        Http::assertSentCount(2);
    }

    #[DataProvider('consultasInvalidas')]
    public function test_rechaza_parametros_invalidos(string $consulta): void
    {
        Http::fake();
        $this->getJson('/catalogo/fuentes?'.$consulta)->assertStatus(422)->assertExactJson(['error' => 'Los parámetros de consulta no son válidos.']);
        Http::assertNothingSent();
    }

    public static function consultasInvalidas(): array
    {
        return array_map(fn ($q) => [$q], [
            '', 'tipo=pelicula&id=0&nombre=X', 'tipo=otro&id=1&nombre=X', 'tipo=pelicula&id=1&nombre=%20',
            'tipo=pelicula&id=1&nombre='.str_repeat('a', 201), 'tipo=pelicula&id=1&nombre=A%0AB',
            'tipo=pelicula&id=1&nombre=X&temporada=0', 'tipo=pelicula&id=1&nombre=X&episodio=',
            'tipo=serie&id=1&nombre=X', 'tipo=serie&id=1&nombre=X&temporada=0&episodio=-1',
            'tipo=serie&id=1&nombre=X&temporada=0&episodio=1000', 'tipo=serie&id=1&nombre=X&episodio=0',
            'tipo=serie&id=1&nombre=X&temporada=-1&episodio=1', 'tipo=pelicula&id=1&nombre=X&pagina=2',
        ]);
    }

    public function test_fallo_parcial_y_lista_vacia(): void
    {
        Http::fake(['lat-team.com/*' => Http::failedConnection('lat-secret passkey-privada'), 'torrenteros.org/*' => Http::response(['data' => []])]);
        $this->getJson('/catalogo/fuentes?tipo=pelicula&id=1&nombre=X')->assertOk()->assertExactJson([
            'fuentes' => [], 'proveedores' => [['nombre' => 'lat-team', 'estado' => 'no_disponible'], ['nombre' => 'torrenteros', 'estado' => 'ok']],
        ]);
    }

    public function test_limita_peticiones(): void
    {
        config(['services.lat_team.token' => null, 'services.torrenteros.token' => null]);
        for ($i = 0; $i < 10; $i++) {
            $this->getJson('/catalogo/fuentes?tipo=pelicula&id=1&nombre=X')->assertOk();
        }
        $this->getJson('/catalogo/fuentes?tipo=pelicula&id=1&nombre=X')->assertStatus(429);
    }
}

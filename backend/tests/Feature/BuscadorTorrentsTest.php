<?php

namespace Tests\Feature;

use App\Servicios\BuscadorTorrents;
use Tests\TestCase;

class BuscadorTorrentsTest extends TestCase
{
    public function test_ejecuta_node_lee_json_utf8_y_extrae_un_magnet_opaco(): void
    {
        $hash = str_repeat('a', 40);
        $json = json_encode([[
            'name' => 'Película española ñ', 'magnet' => 'magnet:?xt=urn:btih:'.$hash.'&dn=Pel%C3%ADcula',
            'seeders' => 12, 'leechers' => 3, 'size' => '1.0 MiB', 'source' => '1337x', 'spanish' => true,
        ]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $ejecutable = tempnam(sys_get_temp_dir(), 'tflix-node-');
        file_put_contents($ejecutable, "#!/bin/sh\nprintf '%s\\n' ".escapeshellarg($json)."\n");
        chmod($ejecutable, 0700);

        try {
            config(['services.node.binary' => $ejecutable]);
            $resultados = app(BuscadorTorrents::class)->buscar('Título', 'pelicula', 15, true);
            $this->assertSame($hash, $resultados[0]['info_hash']);
            $this->assertSame('Película española ñ', $resultados[0]['nombre']);
            $this->assertSame('castellano', $resultados[0]['idioma']);
            $this->assertSame(1048576, $resultados[0]['tamano']);
            $this->assertNull($resultados[0]['file_index']);
            $this->assertArrayNotHasKey('magnet', $resultados[0]);
        } finally {
            @unlink($ejecutable);
        }
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CacheConcurrenteTest extends TestCase
{
    public function test_los_contadores_sqlite_admiten_escritores_concurrentes(): void
    {
        $archivo = tempnam(storage_path('framework/testing'), 'cache-concurrente-');
        $configuracion = array_replace(config('database.connections.sqlite'), [
            'url' => null, 'database' => $archivo, 'busy_timeout' => 3000,
        ]);
        config(['database.connections.cache_prueba' => $configuracion]);
        $conexion = DB::connection('cache_prueba');
        $proceso = null;
        $tuberias = [];

        try {
            $conexion->statement('CREATE TABLE cache (key TEXT PRIMARY KEY, value TEXT NOT NULL, expiration INTEGER NOT NULL)');
            $cache = new DatabaseStore($conexion, 'cache');
            $cache->put('contador', 0, 60);

            // El primer escritor se detiene tras leer el contador. El segundo debe esperar
            // antes de leerlo, evitando el interbloqueo al convertir dos lecturas en escritura.
            $codigo = <<<'PHP'
                require 'vendor/autoload.php';
                $configuracion = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
                $pdo = (new Illuminate\Database\Connectors\SQLiteConnector)->connect($configuracion);
                $conexion = new Illuminate\Database\SQLiteConnection($pdo, $configuracion['database'], '', $configuracion);
                $conexion->setEventDispatcher(new Illuminate\Events\Dispatcher);
                $conexion->listen(function ($consulta) {
                    if (str_starts_with($consulta->sql, 'select')) {
                        fwrite(STDOUT, "leyendo\n");
                        fflush(STDOUT);
                        usleep(300000);
                    }
                });
                (new Illuminate\Cache\DatabaseStore($conexion, 'cache'))->increment('contador');
                PHP;
            $proceso = proc_open([PHP_BINARY, '-r', $codigo, json_encode($configuracion, JSON_THROW_ON_ERROR)], [
                0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
            ], $tuberias, base_path());
            $this->assertIsResource($proceso);
            fclose($tuberias[0]);
            stream_set_timeout($tuberias[1], 5);
            $this->assertSame("leyendo\n", fgets($tuberias[1]));

            $cache->increment('contador');
            $errores = stream_get_contents($tuberias[2]);
            $salida = proc_close($proceso);
            $proceso = null;
            $this->assertSame(0, $salida, $errores);
            $this->assertSame(2, $cache->get('contador'));
        } finally {
            if (is_resource($proceso)) {
                proc_terminate($proceso);
                proc_close($proceso);
            }
            foreach ($tuberias as $tuberia) {
                if (is_resource($tuberia)) {
                    fclose($tuberia);
                }
            }
            DB::purge('cache_prueba');
            unlink($archivo);
        }
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ProxyConfiableTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('web')->get('/_prueba-proxy', fn () => response()->json(['seguro' => request()->isSecure(), 'ip' => request()->ip()]));
    }

    public function test_detras_de_nginx_local_se_respeta_el_https_y_la_ip_real(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->getJson('/_prueba-proxy', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '203.0.113.9'])
            ->assertOk()->assertJson(['seguro' => true, 'ip' => '203.0.113.9']);
    }

    public function test_desde_cualquier_otra_direccion_se_ignoran_las_cabeceras_reenviadas(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->getJson('/_prueba-proxy', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '203.0.113.9'])
            ->assertOk()->assertJson(['seguro' => false, 'ip' => '198.51.100.7']);
    }
}

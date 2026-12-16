<?php

namespace Tests\Unit\Agent\Tools;

use App\Models\Currency;
use App\Models\Product;
use App\Models\User;
use App\Services\Agent\ToolContext;
use App\Services\Agent\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Prueba obligatoria #2 — Búsqueda de productos (tool buscar_producto).
 */
class BuscarProductoTest extends TestCase
{
    use RefreshDatabase;

    private ToolRegistry $registry;
    private ToolContext $adminContext;
    private int $currencyId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = ToolRegistry::make();
        $this->adminContext = new ToolContext(User::factory()->create(['role' => 'admin']));
        // La BD :memory: se recrea por test: la moneda debe crearse en setUp,
        // no con una variable static dentro del método (quedaría colgada).
        $this->currencyId = Currency::create(['name' => 'Peso', 'symbol' => '$', 'rate' => 1, 'factor' => 0])->id;
    }

    private function product(array $attrs = []): Product
    {
        return Product::create(array_merge([
            'name'          => 'Bolsa de cemento 50kg',
            'code'          => 'CEM-50',
            'description'   => 'Cemento Portland',
            'precio_lista'  => 1000,
            'price'         => 1210,
            'impuesto'      => 21,
            'profit_margin' => 10,
            'currency_id'   => $this->currencyId,
            'stock'         => 30,
            'visibility'    => 'all',
        ], $attrs));
    }

    public function test_encuentra_producto_por_nombre_multi_palabra(): void
    {
        $this->product();
        $this->product(['name' => 'Disco de corte 7 pulgadas', 'code' => 'DIS-7']);

        // Multi-palabra AND (igual que ProductController): ambas deben coincidir.
        $result = $this->registry->execute('buscar_producto', json_encode(['consulta' => 'bolsa cemento']), $this->adminContext);

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['total']);
        $this->assertSame('Bolsa de cemento 50kg', $result['productos'][0]['name']);
        $this->assertSame('CEM-50', $result['productos'][0]['code']);
    }

    public function test_encuentra_por_codigo(): void
    {
        $this->product();

        $result = $this->registry->execute('buscar_producto', json_encode(['consulta' => 'CEM-50']), $this->adminContext);

        $this->assertSame(1, $result['total']);
    }

    public function test_devuelve_stock_y_precio_para_admin(): void
    {
        $this->product();

        $result = $this->registry->execute('buscar_producto', json_encode(['consulta' => 'cemento']), $this->adminContext);

        $this->assertSame(30, $result['productos'][0]['stock']);
        $this->assertArrayHasKey('precio_lista', $result['productos'][0]);
    }

    public function test_varias_coincidencias_senala_ambiguedad(): void
    {
        $this->product();
        $this->product(['name' => 'Cemento blanco 25kg', 'code' => 'CEM-25B']);

        $result = $this->registry->execute('buscar_producto', json_encode(['consulta' => 'cemento']), $this->adminContext);

        $this->assertSame(2, $result['total']);
        $this->assertNotNull($result['nota']);
    }

    public function test_sin_resultados(): void
    {
        $result = $this->registry->execute('buscar_producto', json_encode(['consulta' => 'producto-inexistente-xyz']), $this->adminContext);

        $this->assertTrue($result['ok']);
        $this->assertSame(0, $result['total']);
    }
}

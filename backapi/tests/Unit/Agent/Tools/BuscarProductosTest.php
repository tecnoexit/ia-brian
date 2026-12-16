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
 * FASE 9 — Tool buscar_productos (búsqueda en lote para pedidos informales)
 * y tolerancia de buscar_producto a plurales/unidades/cantidades.
 */
class BuscarProductosTest extends TestCase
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
        $this->currencyId = Currency::create(['name' => 'Peso', 'symbol' => '$', 'rate' => 1, 'factor' => 0])->id;

        $this->product(['name' => 'Bolsa de cemento 50kg', 'code' => 'CEM-50', 'description' => 'Cemento Portland']);
        $this->product(['name' => 'Cemento blanco 25kg', 'code' => 'CEM-25B', 'description' => 'Cemento blanco de albañilería']);
        $this->product(['name' => 'Disco de corte 7 pulgadas', 'code' => 'DIS-7', 'description' => 'Disco abrasivo para metal']);
        $this->product(['name' => 'Caño PVC 3/4 x 6mts', 'code' => 'CAN-34', 'description' => 'Caño PVC']);
    }

    private function product(array $attrs = []): Product
    {
        return Product::create(array_merge([
            'name'          => 'Producto',
            'code'          => 'P-' . uniqid(),
            'description'   => 'Descripción',
            'precio_lista'  => 1000,
            'price'         => 1210,
            'impuesto'      => 21,
            'profit_margin' => 10,
            'currency_id'   => $this->currencyId,
            'stock'         => 30,
            'visibility'    => 'all',
        ], $attrs));
    }

    public function test_busqueda_en_lote_clasifica_unico_varios_y_sin_resultados(): void
    {
        $result = $this->registry->execute('buscar_productos', json_encode([
            'items' => [
                ['descripcion' => 'bolsas de cemento'],
                ['descripcion' => 'cemento'],
                ['descripcion' => 'producto inexistente xyz'],
            ],
        ]), $this->adminContext);

        $this->assertTrue($result['ok']);
        $this->assertSame(3, $result['total_items']);
        $res = $result['resultados'];

        $this->assertSame('unico', $res[0]['estado']);
        $this->assertSame('Bolsa de cemento 50kg', $res[0]['productos'][0]['name']);

        $this->assertSame('varios', $res[1]['estado']);
        $this->assertSame(2, $res[1]['total']);
        $this->assertStringContainsString('aclare', $result['nota']);

        $this->assertSame('sin_resultados', $res[2]['estado']);
        $this->assertSame(0, $res[2]['total']);
    }

    public function test_tolera_plurales_y_mayusculas(): void
    {
        $result = $this->registry->execute('buscar_productos', json_encode([
            'items' => [
                ['descripcion' => 'DISCOS DE CORTE'],
                ['descripcion' => 'caños pvc'],
            ],
        ]), $this->adminContext);

        $res = $result['resultados'];
        $this->assertSame('unico', $res[0]['estado']);
        $this->assertSame('Disco de corte 7 pulgadas', $res[0]['productos'][0]['name']);

        $this->assertSame('unico', $res[1]['estado']);
        $this->assertSame('Caño PVC 3/4 x 6mts', $res[1]['productos'][0]['name']);
    }

    public function test_cantidad_incluida_no_rompe_y_prioriza_mejor_coincidencia(): void
    {
        // Aunque el LLM incluya el número de cantidad, el fallback OR ordena
        // por cantidad de tokens significativos: "Bolsa de cemento" primero.
        $result = $this->registry->execute('buscar_productos', json_encode([
            'items' => [['descripcion' => '10 bolsas de cemento']],
        ]), $this->adminContext);

        $res = $result['resultados'][0];
        $this->assertGreaterThanOrEqual(1, $res['total']);
        $this->assertSame('Bolsa de cemento 50kg', $res['productos'][0]['name']);
    }

    public function test_respeta_visibilidad_y_oculta_precios_a_deposito(): void
    {
        $this->product([
            'name' => 'Producto solo distribuidor', 'description' => 'Especial 123',
            'visibility' => 'distribuidor_only',
        ]);

        // Admin ve y tiene precios.
        $admin = $this->registry->execute('buscar_producto', json_encode(['consulta' => 'especial 123']), $this->adminContext);
        $this->assertSame(1, $admin['total']);
        $this->assertArrayHasKey('precio_lista', $admin['productos'][0]);

        // Depósito no ve precios.
        $deposito = new ToolContext(User::factory()->create(['role' => 'deposito']));
        $dep = $this->registry->execute('buscar_producto', json_encode(['consulta' => 'especial 123']), $deposito);
        $this->assertSame(1, $dep['total']);
        $this->assertArrayNotHasKey('precio_lista', $dep['productos'][0]);

        // Cliente no ve productos exclusivos de distribuidor.
        $cliente = new ToolContext(User::factory()->create(['role' => 'cliente']));
        $cli = $this->registry->execute('buscar_producto', json_encode(['consulta' => 'especial 123']), $cliente);
        $this->assertSame(0, $cli['total']);
    }

    public function test_valida_argumentos_del_lote(): void
    {
        $vacio = $this->registry->execute('buscar_productos', json_encode(['items' => []]), $this->adminContext);
        $this->assertFalse($vacio['ok']);
        $this->assertStringContainsString('Argumentos inválidos', $vacio['error']);

        $sinDesc = $this->registry->execute('buscar_productos', json_encode(['items' => [['otro' => 'x']]]), $this->adminContext);
        $this->assertFalse($sinDesc['ok']);

        $malJson = $this->registry->execute('buscar_productos', '{no-json', $this->adminContext);
        $this->assertFalse($malJson['ok']);
    }
}

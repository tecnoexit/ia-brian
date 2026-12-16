<?php

namespace Tests\Unit\Agent\Tools;

use App\Models\Client;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Quote;
use App\Models\User;
use App\Services\Agent\ToolContext;
use App\Services\Agent\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FASE 9 — Tool analizar_pedido: resuelve un pedido informal en una sola
 * llamada enfocándose en productos/cantidades/cliente. Sin precios ni stock
 * (los importes los calcula crear_presupuesto al crear).
 */
class AnalizarPedidoTest extends TestCase
{
    use RefreshDatabase;

    private ToolRegistry $registry;
    private ToolContext $context;
    private int $clientId;
    private int $cementoId;
    private int $discoId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = ToolRegistry::make();
        $this->context = new ToolContext(User::factory()->create(['role' => 'vendedor']));

        $currency = Currency::create(['name' => 'Peso', 'symbol' => '$', 'rate' => 1, 'factor' => 0]);

        $this->cementoId = Product::create([
            'name' => 'Bolsa de cemento 50kg', 'code' => 'CEM-50', 'description' => 'Cemento Portland',
            'precio_lista' => 1000, 'price' => 1210, 'impuesto' => 21, 'profit_margin' => 10,
            'currency_id' => $currency->id, 'stock' => 30, 'visibility' => 'all',
        ])->id;
        Product::create([
            'name' => 'Cemento blanco 25kg', 'code' => 'CEM-25B', 'description' => 'Cemento blanco',
            'precio_lista' => 800, 'price' => 968, 'impuesto' => 21, 'profit_margin' => 10,
            'currency_id' => $currency->id, 'stock' => 10, 'visibility' => 'all',
        ]);
        $this->discoId = Product::create([
            'name' => 'Disco de corte 7 pulgadas', 'code' => 'DIS-7', 'description' => 'Disco abrasivo',
            'precio_lista' => 500, 'price' => 605, 'impuesto' => 21, 'profit_margin' => 10,
            'currency_id' => $currency->id, 'stock' => 20, 'visibility' => 'all',
        ])->id;

        $this->clientId = Client::create(['name' => 'Juan Pérez', 'type' => 'regular', 'active' => true])->id;
    }

    public function test_todo_resuelto_devuelve_propuesta_con_ids_y_cantidades_sin_precios_ni_crear_nada(): void
    {
        $result = $this->registry->execute('analizar_pedido', json_encode([
            'cliente' => 'Juan Pérez',
            'items'   => [
                ['descripcion' => 'bolsas de cemento', 'cantidad' => 2],
                ['descripcion' => 'discos de corte', 'cantidad' => 1],
            ],
        ]), $this->context);

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['listo_para_crear']);
        $this->assertSame([], $result['faltantes']);
        $this->assertSame('unico', $result['cliente']['estado']);
        $this->assertSame($this->clientId, $result['cliente_id']);
        $this->assertSame('Juan Pérez', $result['cliente_nombre']);
        $this->assertSame('regular', $result['cliente_tipo']);

        $prop = $result['propuesta'];
        $this->assertSame($this->clientId, $prop['customer_id']);
        $this->assertSame('Juan Pérez', $prop['customer_name']);
        $this->assertCount(2, $prop['items']);
        $this->assertSame([
            'product_id' => $this->cementoId,
            'producto'   => 'Bolsa de cemento 50kg',
            'codigo'     => 'CEM-50',
            'cantidad'   => 2,
        ], $prop['items'][0]);
        $this->assertSame($this->discoId, $prop['items'][1]['product_id']);
        $this->assertSame('Disco de corte 7 pulgadas', $prop['items'][1]['producto']);
        $this->assertSame(1, $prop['items'][1]['cantidad']);

        // Enfoque cantidad/productos/cliente: sin precios, totales, IVA ni stock.
        foreach (['subtotal', 'tax_rate', 'tax_amount', 'total', 'stock_warnings', 'tax_rate_note'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $result, "No debe exponer {$forbidden}");
            $this->assertArrayNotHasKey($forbidden, $prop, "No debe exponer {$forbidden}");
        }
        foreach (['precio_unitario', 'total_linea', 'price', 'stock'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $prop['items'][0]);
        }
        // Los candidatos sólo traen id, nombre y código.
        $this->assertSame(['id', 'name', 'code'], array_keys($result['items'][0]['productos'][0]));

        // Analizar NUNCA crea documentos.
        $this->assertSame(0, Quote::count());
        $this->assertSame(0, Invoice::count());
    }

    public function test_faltan_cliente_y_hay_items_ambiguos_y_lo_indica_para_preguntar_al_vendedor(): void
    {
        $result = $this->registry->execute('analizar_pedido', json_encode([
            'items' => [
                ['descripcion' => 'cemento', 'cantidad' => 1],
            ],
        ]), $this->context);

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['listo_para_crear']);
        $this->assertSame('sin_datos', $result['cliente']['estado']);
        $this->assertSame('varios', $result['items'][0]['estado']);
        $this->assertSame(2, $result['items'][0]['total']);
        $this->assertArrayNotHasKey('propuesta', $result);

        $faltantes = implode(' | ', $result['faltantes']);
        $this->assertStringContainsString('cliente', $faltantes);
        $this->assertStringContainsString('vendedor', $faltantes);
        $this->assertStringContainsString('cemento', $faltantes);
        $this->assertStringContainsString('elegir', $faltantes);
        $this->assertStringContainsString('Preguntale al vendedor', $result['nota']);
        $this->assertStringContainsString('NO crees', $result['nota']);
    }

    public function test_cliente_inexistente_y_producto_sin_resultados(): void
    {
        $result = $this->registry->execute('analizar_pedido', json_encode([
            'cliente' => 'cliente inexistente xyz',
            'items'   => [
                ['descripcion' => 'bolsas de cemento', 'cantidad' => 1],
                ['descripcion' => 'producto inexistente xyz', 'cantidad' => 1],
            ],
        ]), $this->context);

        $this->assertFalse($result['listo_para_crear']);
        $this->assertSame('sin_resultados', $result['cliente']['estado']);
        $this->assertSame('unico', $result['items'][0]['estado']);
        $this->assertSame('sin_resultados', $result['items'][1]['estado']);

        $faltantes = implode(' | ', $result['faltantes']);
        $this->assertStringContainsString('cliente inexistente xyz', $faltantes);
        $this->assertStringContainsString('producto inexistente xyz', $faltantes);
        $this->assertStringContainsString('vendedor', $faltantes);
    }

    public function test_no_advierte_stock_ni_expone_stock_aunque_la_cantidad_supere_el_stock(): void
    {
        $result = $this->registry->execute('analizar_pedido', json_encode([
            'cliente' => 'Juan Pérez',
            'items'   => [['descripcion' => 'discos de corte', 'cantidad' => 99]],
        ]), $this->context);

        $this->assertTrue($result['listo_para_crear']);
        $this->assertArrayNotHasKey('stock_warnings', $result);
        $this->assertArrayNotHasKey('stock', $result['items'][0]['productos'][0]);
        $this->assertSame(99, $result['propuesta']['items'][0]['cantidad']);
        $this->assertStringContainsString('SIN precios ni stock', $result['nota']);
    }

    public function test_valida_argumentos(): void
    {
        $sinCantidad = $this->registry->execute('analizar_pedido', json_encode([
            'items' => [['descripcion' => 'cemento']],
        ]), $this->context);
        $this->assertFalse($sinCantidad['ok']);
        $this->assertStringContainsString('Argumentos inválidos', $sinCantidad['error']);

        $cero = $this->registry->execute('analizar_pedido', json_encode([
            'items' => [['descripcion' => 'cemento', 'cantidad' => 0]],
        ]), $this->context);
        $this->assertFalse($cero['ok']);

        $vacio = $this->registry->execute('analizar_pedido', json_encode(['items' => []]), $this->context);
        $this->assertFalse($vacio['ok']);

        $this->assertSame(0, Quote::count());
    }

    public function test_admin_recibe_lista_de_vendedores_y_vendedor_no(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Admin Uno']);
        $seller = User::factory()->create(['role' => 'vendedor', 'name' => 'Vendedor Uno']);
        $deposito = User::factory()->create(['role' => 'deposito', 'name' => 'Depo']);

        $payload = json_encode([
            'cliente' => 'Juan Pérez',
            'items'   => [['descripcion' => 'bolsas de cemento', 'cantidad' => 1]],
        ]);

        $adminRes = $this->registry->execute('analizar_pedido', $payload, new ToolContext($admin));
        $this->assertTrue($adminRes['listo_para_crear']);
        $this->assertArrayHasKey('vendedores', $adminRes);

        $ids = collect($adminRes['vendedores'])->pluck('id')->all();
        $this->assertContains($admin->id, $ids);
        $this->assertContains($seller->id, $ids);
        $this->assertNotContains($deposito->id, $ids);

        $actual = collect($adminRes['vendedores'])->firstWhere('actual', true);
        $this->assertNotNull($actual);
        $this->assertSame($admin->id, $actual['id']);
        $this->assertSame('admin', $actual['role']);
        $this->assertSame('Administrador', $actual['role_label']);

        $sellerRow = collect($adminRes['vendedores'])->firstWhere('id', $seller->id);
        $this->assertSame('Vendedor', $sellerRow['role_label']);
        $this->assertFalse($sellerRow['actual']);

        $this->assertStringContainsString('vendedor', mb_strtolower($adminRes['nota']));
        $this->assertStringContainsString('seller_id', $adminRes['nota']);
        $this->assertStringContainsString('actual=true', $adminRes['nota']);

        // Un vendedor no recibe la lista de vendedores ni la instrucción de asignar.
        $vendedorRes = $this->registry->execute('analizar_pedido', $payload, $this->context);
        $this->assertTrue($vendedorRes['listo_para_crear']);
        $this->assertArrayNotHasKey('vendedores', $vendedorRes);
        $this->assertStringNotContainsString('seller_id', $vendedorRes['nota']);
    }
}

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
 * llamada (cliente + productos + precios si todo es único) sin crear nada.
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

    public function test_todo_resuelto_devuelve_propuesta_con_ids_precios_y_totales_sin_crear_nada(): void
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
        $this->assertSame(2, count($prop['items']));
        $this->assertSame($this->cementoId, $prop['items'][0]['product_id']);
        // 1000*1.21*1.10 = 1331.00; 500*1.21*1.10 = 665.50
        $this->assertSame(1331.0, $prop['items'][0]['precio_unitario']);
        $this->assertSame(2662.0, $prop['items'][0]['total_linea']);
        $this->assertSame($this->discoId, $prop['items'][1]['product_id']);
        $this->assertSame(665.5, $prop['items'][1]['precio_unitario']);
        $this->assertSame(3327.5, $prop['subtotal']);
        $this->assertSame(0.0, $prop['tax_amount']);
        $this->assertSame(3327.5, $prop['total']);

        // Analizar NUNCA crea documentos.
        $this->assertSame(0, Quote::count());
        $this->assertSame(0, Invoice::count());
    }

    public function test_faltan_cliente_y_hay_items_ambiguos(): void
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
        $this->assertStringContainsString('cemento', $faltantes);
        $this->assertStringContainsString('elegir', $faltantes);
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
    }

    public function test_tax_rate_fraccion_se_normaliza_en_la_propuesta(): void
    {
        $result = $this->registry->execute('analizar_pedido', json_encode([
            'cliente'  => 'Juan Pérez',
            'tax_rate' => 0.21,
            'items'    => [['descripcion' => 'bolsas de cemento', 'cantidad' => 1]],
        ]), $this->context);

        $this->assertTrue($result['listo_para_crear']);
        $this->assertSame(21.0, $result['tax_rate']);
        $this->assertStringContainsString('21', (string) $result['tax_rate_note']);
        $this->assertSame(21.0, $result['propuesta']['tax_rate']);
        // 1331 * 21% = 279.51
        $this->assertSame(279.51, $result['propuesta']['tax_amount']);
        $this->assertSame(1610.51, $result['propuesta']['total']);
    }

    public function test_advierte_stock_insuficiente_en_la_propuesta(): void
    {
        $result = $this->registry->execute('analizar_pedido', json_encode([
            'cliente' => 'Juan Pérez',
            'items'   => [['descripcion' => 'discos de corte', 'cantidad' => 99]],
        ]), $this->context);

        $this->assertTrue($result['listo_para_crear']);
        $this->assertCount(1, $result['stock_warnings']);
        $this->assertStringContainsString('stock', $result['stock_warnings'][0]);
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
}

<?php

namespace Tests\Unit\Agent\Tools;

use App\Models\AgentActionLog;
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
 * FASE 9 — Tool crear_presupuesto: arma un presupuesto real (quotes +
 * quote_items) con precios calculados en el servidor, sin facturas ni stock.
 */
class CrearPresupuestoTest extends TestCase
{
    use RefreshDatabase;

    private ToolRegistry $registry;
    private ToolContext $context;
    private User $user;
    private int $regularId;
    private int $distribuidorId;
    private int $productId;
    private int $discoId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = ToolRegistry::make();
        $this->user = User::factory()->create(['role' => 'vendedor']);
        $this->context = new ToolContext($this->user);

        $currency = Currency::create(['name' => 'Peso', 'symbol' => '$', 'rate' => 1, 'factor' => 0]);

        $this->productId = Product::create([
            'name' => 'Bolsa de cemento', 'code' => 'CEM-50', 'precio_lista' => 1000,
            'price' => 1210, 'impuesto' => 21, 'profit_margin' => 10,
            'currency_id' => $currency->id, 'stock' => 30, 'visibility' => 'all',
            'distribuidor_discount_enabled' => true, 'distribuidor_discount_percent' => 20,
        ])->id;

        $this->discoId = Product::create([
            'name' => 'Disco de corte 7 pulgadas', 'code' => 'DIS-7', 'precio_lista' => 500,
            'price' => 605, 'impuesto' => 21, 'profit_margin' => 10,
            'currency_id' => $currency->id, 'stock' => 2, 'visibility' => 'all',
        ])->id;

        $this->regularId = Client::create(['name' => 'Juan Regular', 'type' => 'regular', 'active' => true])->id;
        $this->distribuidorId = Client::create(['name' => 'Dist SA', 'type' => 'distribuidor', 'active' => true])->id;
    }

    public function test_crea_presupuesto_con_precios_calculados_en_servidor(): void
    {
        // Regular: cemento 1000*1.21*1.10 = 1331.00; disco 500*1.21*1.10 = 665.50
        $result = $this->registry->execute('crear_presupuesto', json_encode([
            'customer_id'    => $this->regularId,
            'tax_rate'       => 21,
            'payment_method' => 'transferencia',
            'notes'          => 'Pedido informal por WhatsApp',
            'items'          => [
                ['product_id' => $this->productId, 'quantity' => 2],
                ['product_id' => $this->discoId, 'quantity' => 1],
            ],
        ]), $this->context);

        $this->assertTrue($result['ok']);
        $this->assertSame('pendiente', $result['status']);
        $this->assertSame(3327.50, $result['subtotal']);
        $this->assertSame(698.78, $result['tax_amount']);
        $this->assertSame(4026.28, $result['total']);
        $this->assertSame(21.0, $result['tax_rate']);
        $quoteId = $result['quote_id'];

        $quote = Quote::with('items')->findOrFail($quoteId);
        $this->assertSame($this->user->id, $quote->seller_id);
        $this->assertSame('Juan Regular', $quote->client_name);
        $this->assertSame('regular', $quote->client_type);
        $this->assertSame('pendiente', $quote->estado);
        $this->assertSame('transferencia', $quote->payment_method);
        $this->assertSame('Pedido informal por WhatsApp', $quote->notes);
        $this->assertFalse((bool) $quote->sin_precios);
        $this->assertSame(3327.50, (float) $quote->subtotal);
        $this->assertSame(698.78, (float) $quote->tax_amount);
        $this->assertSame(4026.28, (float) $quote->total);
        $this->assertSame(21.0, (float) $quote->tax_rate);
        $this->assertSame(now()->addDays(15)->toDateString(), $quote->valid_until->toDateString());

        $this->assertCount(2, $quote->items);
        $cemento = $quote->items->firstWhere('product_id', $this->productId);
        $this->assertSame('Bolsa de cemento', $cemento->product_name);
        $this->assertSame(2, $cemento->quantity);
        $this->assertSame(1210.0, (float) $cemento->base_unit_price);
        $this->assertSame(10.0, (float) $cemento->price_adjust_percent);
        $this->assertSame(1331.0, (float) $cemento->unit_price);
        $this->assertSame(2662.0, (float) $cemento->total_price);

        $disco = $quote->items->firstWhere('product_id', $this->discoId);
        $this->assertSame(665.5, (float) $disco->unit_price);

        // Auditoría enlazada al presupuesto y CERO facturas.
        $this->assertDatabaseHas('agent_action_logs', [
            'action'   => 'crear_presupuesto',
            'status'   => 'ok',
            'quote_id' => $quoteId,
            'user_id'  => $this->user->id,
        ]);
        $this->assertSame(0, Invoice::count());
    }

    public function test_aplica_precio_de_distribuidor(): void
    {
        // Distribuidor con descuento habilitado 20%: 1210 * 1.20 = 1452.00
        $result = $this->registry->execute('crear_presupuesto', json_encode([
            'customer_id' => $this->distribuidorId,
            'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
        ]), $this->context);

        $this->assertTrue($result['ok']);
        $this->assertSame('distribuidor', $result['customer_type']);
        $quote = Quote::with('items')->findOrFail($result['quote_id']);
        $this->assertSame('distribuidor', $quote->client_type);
        $this->assertSame(1452.0, (float) $quote->items->first()->unit_price);
        $this->assertSame(20.0, (float) $quote->items->first()->price_adjust_percent);
        $this->assertSame(1452.0, (float) $quote->total);
    }

    public function test_tax_rate_como_fraccion_se_normaliza(): void
    {
        $result = $this->registry->execute('crear_presupuesto', json_encode([
            'customer_id' => $this->regularId,
            'tax_rate'    => 0.21,
            'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
        ]), $this->context);

        $this->assertTrue($result['ok']);
        $this->assertSame(21.0, $result['tax_rate']);
        $this->assertStringContainsString('21', (string) $result['tax_rate_note']);
        $quote = Quote::findOrFail($result['quote_id']);
        $this->assertSame(21.0, (float) $quote->tax_rate);
        // 1331 * 21% = 279.51
        $this->assertSame(279.51, (float) $quote->tax_amount);
        $this->assertSame(1610.51, (float) $quote->total);
        $this->assertArrayNotHasKey('stock_warnings', $result);
    }

    public function test_defaults_sin_tax_rate_efectivo_y_15_dias(): void
    {
        $result = $this->registry->execute('crear_presupuesto', json_encode([
            'customer_id' => $this->regularId,
            'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
        ]), $this->context);

        $this->assertTrue($result['ok']);
        $quote = Quote::findOrFail($result['quote_id']);
        $this->assertSame(0.0, (float) $quote->tax_rate);
        $this->assertSame(0.0, (float) $quote->tax_amount);
        $this->assertSame('efectivo', $quote->payment_method);
        $this->assertNull($quote->notes);
        $this->assertSame(now()->addDays(15)->toDateString(), $quote->valid_until->toDateString());
    }

    public function test_ignora_importes_que_intente_inyectar_el_llm(): void
    {
        $result = $this->registry->execute('crear_presupuesto', json_encode([
            'customer_id' => $this->regularId,
            'total'       => 1,
            'subtotal'    => 1,
            'items'       => [[
                'product_id'   => $this->productId,
                'quantity'     => 1,
                'unit_price'   => 0.01,
                'total_price'  => 0.01,
                'product_name' => 'Hackeado',
            ]],
        ]), $this->context);

        $this->assertTrue($result['ok']);
        $quote = Quote::with('items')->findOrFail($result['quote_id']);
        $this->assertSame(1331.0, (float) $quote->total);
        $this->assertSame(1331.0, (float) $quote->items->first()->unit_price);
        $this->assertSame('Bolsa de cemento', $quote->items->first()->product_name);
    }

    public function test_no_advierte_ni_bloquea_por_stock(): void
    {
        $result = $this->registry->execute('crear_presupuesto', json_encode([
            'customer_id' => $this->regularId,
            'items'       => [['product_id' => $this->discoId, 'quantity' => 50]],
        ]), $this->context);

        $this->assertTrue($result['ok']);
        $this->assertArrayNotHasKey('stock_warnings', $result);
        $this->assertSame(1, Quote::count());
        $quote = Quote::findOrFail($result['quote_id']);
        // 50 × 665.50 = 33275.00
        $this->assertSame(33275.0, (float) $quote->total);
    }

    public function test_rechaza_cliente_inactivo(): void
    {
        $inactivo = Client::create(['name' => 'Cerrado', 'type' => 'regular', 'active' => false]);

        $result = $this->registry->execute('crear_presupuesto', json_encode([
            'customer_id' => $inactivo->id,
            'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
        ]), $this->context);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('inactivo', $result['error']);
        $this->assertSame(0, Quote::count());
    }

    public function test_rechaza_cantidades_invalidas_items_vacios_y_producto_inexistente(): void
    {
        foreach ([0, -1, 'mucho'] as $badQuantity) {
            $result = $this->registry->execute('crear_presupuesto', json_encode([
                'customer_id' => $this->regularId,
                'items'       => [['product_id' => $this->productId, 'quantity' => $badQuantity]],
            ]), $this->context);

            $this->assertFalse($result['ok'], 'Cantidad inválida aceptada: ' . var_export($badQuantity, true));
            $this->assertStringContainsString('Argumentos inválidos', $result['error']);
        }

        $vacio = $this->registry->execute('crear_presupuesto', json_encode([
            'customer_id' => $this->regularId,
            'items'       => [],
        ]), $this->context);
        $this->assertFalse($vacio['ok']);

        $inexistente = $this->registry->execute('crear_presupuesto', json_encode([
            'customer_id' => $this->regularId,
            'items'       => [['product_id' => 999999, 'quantity' => 1]],
        ]), $this->context);
        $this->assertFalse($inexistente['ok']);

        $this->assertSame(0, Quote::count());
        $this->assertSame(0, AgentActionLog::where('status', 'ok')->count());
    }

    public function test_admin_debe_indicar_vendedor_y_se_asigna_el_presupuesto(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Admin Test']);
        $adminCtx = new ToolContext($admin);
        $args = [
            'customer_id' => $this->regularId,
            'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
        ];

        // Sin seller_id: falla pidiendo preguntar al admin y devuelve opciones.
        $missing = $this->registry->execute('crear_presupuesto', json_encode($args), $adminCtx);
        $this->assertFalse($missing['ok']);
        $this->assertStringContainsString('seller_id', $missing['error']);
        $this->assertStringContainsString('preguntale', $missing['error']);
        $this->assertNotEmpty($missing['vendedores']);
        $actual = collect($missing['vendedores'])->firstWhere('actual', true);
        $this->assertNotNull($actual);
        $this->assertSame($admin->id, $actual['id']);
        $this->assertSame('admin', $actual['role']);
        $this->assertSame(0, Quote::count());

        // Con seller_id de un vendedor: el presupuesto queda asignado a ese vendedor.
        $seller = User::factory()->create(['role' => 'vendedor', 'name' => 'Vendedor Dos']);
        $ok = $this->registry->execute(
            'crear_presupuesto',
            json_encode($args + ['seller_id' => $seller->id]),
            $adminCtx
        );
        $this->assertTrue($ok['ok']);
        $this->assertSame($seller->id, $ok['seller_id']);
        $this->assertSame('Vendedor Dos', $ok['seller_name']);

        $quote = Quote::findOrFail($ok['quote_id']);
        $this->assertSame($seller->id, $quote->seller_id);
        $this->assertSame(1, Quote::count());

        // Un seller_id con rol no habilitado (depósito) se rechaza.
        $deposito = User::factory()->create(['role' => 'deposito']);
        $bad = $this->registry->execute(
            'crear_presupuesto',
            json_encode($args + ['seller_id' => $deposito->id]),
            $adminCtx
        );
        $this->assertFalse($bad['ok']);
        $this->assertStringContainsString('no corresponde', $bad['error']);
        $this->assertSame(1, Quote::count());
    }

    public function test_vendedor_autenticado_no_puede_asignar_a_otro_vendedor(): void
    {
        $otro = User::factory()->create(['role' => 'vendedor']);

        $result = $this->registry->execute('crear_presupuesto', json_encode([
            'customer_id' => $this->regularId,
            'seller_id'   => $otro->id,
            'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
        ]), $this->context);

        $this->assertTrue($result['ok']);
        $quote = Quote::findOrFail($result['quote_id']);
        // El vendedor autenticado factura/presupuesta siempre a su propio nombre.
        $this->assertSame($this->user->id, $quote->seller_id);
        $this->assertSame($this->user->id, $result['seller_id']);
    }
}

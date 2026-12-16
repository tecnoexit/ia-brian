<?php

namespace Tests\Feature\Invoice;

use App\Models\Client;
use App\Models\Currency;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * FASE 5 — Regresión del flujo MANUAL de facturación (POST /api/invoices
 * y PUT /api/invoices/{id}) ANTES y DESPUÉS de extraer InvoiceService.
 *
 * Si estas pruebas passan tras el refactor, el comportamiento del flujo
 * existente es idéntico (criterio de aceptación global #1).
 */
class InvoiceStoreRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $vendedor;
    private User $admin;
    private int $clientId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vendedor = User::factory()->create(['role' => 'vendedor']);
        $this->admin = User::factory()->create(['role' => 'admin']);

        $currency = Currency::create(['name' => 'Peso', 'symbol' => '$', 'rate' => 1, 'factor' => 0]);
        $this->clientId = Client::create([
            'name' => 'Juan Pérez', 'phone' => '11-4444-0001', 'email' => 'jp@example.com',
            'type' => 'regular', 'active' => true,
        ])->id;
        $this->productId = Product::create([
            'name' => 'Bolsa de cemento', 'code' => 'CEM-50', 'precio_lista' => 1000,
            'price' => 1210, 'impuesto' => 21, 'profit_margin' => 10,
            'currency_id' => $currency->id, 'stock' => 30, 'visibility' => 'all',
        ])->id;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'client_id'      => $this->clientId,
            'client_name'    => 'Juan Pérez',
            'client_phone'   => '11-4444-0001',
            'client_email'   => 'jp@example.com',
            'payment_method' => 'efectivo',
            'tax_rate'       => 21,
            'items'          => [[
                'product_id'          => $this->productId,
                'product_name'        => 'Bolsa de cemento',
                'product_code'        => 'CEM-50',
                'quantity'            => 2,
                'unit_price'          => 1331.00,
                'base_unit_price'     => 1210.00,
                'price_adjust_percent' => 10,
            ]],
        ], $overrides);
    }

    public function test_store_crea_factura_con_totales_y_snapshot(): void
    {
        Sanctum::actingAs($this->vendedor);

        $response = $this->postJson('/api/invoices', $this->payload());

        $response->assertStatus(201)
            ->assertJsonPath('client_name', 'Juan Pérez')
            ->assertJsonPath('client_type', 'regular')
            ->assertJsonPath('seller_id', $this->vendedor->id)
            ->assertJsonPath('payment_method', 'efectivo');
        $this->assertSame(21.0, (float) $response->json('tax_rate'));

        // subtotal = 2*1331 = 2662; IVA 21% = 559.02; total = 3221.02
        $this->assertSame(2662.0, (float) $response->json('subtotal'));
        $this->assertSame(559.02, (float) $response->json('tax_amount'));
        $this->assertSame(3221.02, (float) $response->json('total'));

        // Ítem: itemPrices() recalcula unit = round(base*(1+pct/100),2)
        $item = $response->json('items.0');
        $this->assertSame(1331.00, (float) $item['unit_price']);
        $this->assertSame(2662.0, (float) $item['total_price']);
        $this->assertSame(1210.0, (float) $item['base_unit_price']);

        $this->assertDatabaseHas('invoices', ['id' => $response->json('id'), 'void_status' => 'vigente']);
    }

    public function test_store_tax_rate_default_es_21_si_no_viene(): void
    {
        Sanctum::actingAs($this->vendedor);

        $payload = $this->payload();
        unset($payload['tax_rate']);

        $response = $this->postJson('/api/invoices', $payload);

        $response->assertStatus(201);
        $this->assertSame(21, (int) $response->json('tax_rate'));
        // 2662 * 21% = 559.02
        $this->assertSame(559.02, (float) $response->json('tax_amount'));
    }

    public function test_store_tax_rate_cero_sin_iva(): void
    {
        Sanctum::actingAs($this->vendedor);

        $response = $this->postJson('/api/invoices', $this->payload(['tax_rate' => 0]));

        $response->assertStatus(201);
        $this->assertSame(0.0, (float) $response->json('tax_amount'));
        $this->assertSame(2662.0, (float) $response->json('total'));
    }

    public function test_item_prices_redondea_y_usa_unit_price_como_base_si_falta_base(): void
    {
        Sanctum::actingAs($this->vendedor);

        // Sin base_unit_price → base = unit_price y pct aplica encima.
        $response = $this->postJson('/api/invoices', $this->payload([
            'tax_rate' => 0,
            'items' => [[
                'product_id'   => $this->productId,
                'product_name' => 'Bolsa de cemento',
                'quantity'     => 1,
                'unit_price'   => 100.00,
                'price_adjust_percent' => 10,
            ]],
        ]));

        $response->assertStatus(201);
        // unit = round(100 * 1.10, 2) = 110.00
        $this->assertSame(110.0, (float) $response->json('items.0.unit_price'));
        $this->assertSame(100.0, (float) $response->json('items.0.base_unit_price'));

        // Redondeo a 2 decimales: base 33.33 con pct 33.33 → 44.44...
        $response2 = $this->postJson('/api/invoices', $this->payload([
            'tax_rate' => 0,
            'items' => [[
                'product_id'   => $this->productId,
                'product_name' => 'X',
                'quantity'     => 3,
                'unit_price'   => 100.00,
                'base_unit_price' => 33.33,
                'price_adjust_percent' => 33.33,
            ]],
        ]));
        $response2->assertStatus(201);
        // round(33.33 * 1.3333, 2) = round(44.438889, 2) = 44.44
        $this->assertSame(44.44, (float) $response2->json('items.0.unit_price'));
        $this->assertSame(133.32, (float) $response2->json('subtotal'));
    }

    public function test_vendedor_factura_bajo_su_id_y_admin_puede_atribuir_a_otro_vendedor(): void
    {
        $otroVendedor = User::factory()->create(['role' => 'vendedor']);

        Sanctum::actingAs($this->vendedor);
        $r1 = $this->postJson('/api/invoices', $this->payload());
        $this->assertSame($this->vendedor->id, $r1->json('seller_id'));

        // Admin sin seller_id → su propio id (comportamiento actual).
        Sanctum::actingAs($this->admin);
        $r2 = $this->postJson('/api/invoices', $this->payload());
        $this->assertSame($this->admin->id, $r2->json('seller_id'));

        // Admin con seller_id explícito → se conserva el vendedor indicado.
        $r3 = $this->postJson('/api/invoices', $this->payload(['seller_id' => $otroVendedor->id]));
        $this->assertSame($otroVendedor->id, $r3->json('seller_id'));
    }

    public function test_store_resuelve_client_type_desde_el_cliente(): void
    {
        $dist = Client::create(['name' => 'Dist SA', 'type' => 'distribuidor', 'active' => true]);
        Sanctum::actingAs($this->vendedor);

        $response = $this->postJson('/api/invoices', $this->payload([
            'client_id'   => $dist->id,
            'client_name' => 'Dist SA',
        ]));

        $response->assertStatus(201);
        $this->assertSame('distribuidor', $response->json('client_type'));
    }

    public function test_update_reemplaza_items_y_recalcula_solo_admin(): void
    {
        Sanctum::actingAs($this->vendedor);
        $invoiceId = $this->postJson('/api/invoices', $this->payload())->json('id');

        // Vendedor no puede editar (403).
        Sanctum::actingAs($this->vendedor);
        $this->putJson("/api/invoices/{$invoiceId}", $this->payload([
            'tax_rate' => 0,
            'modification_reason' => 'cambio',
        ]))->assertStatus(403);

        // Admin edita: 1 ítem de 1 unidad a 100, sin IVA.
        Sanctum::actingAs($this->admin);
        $response = $this->putJson("/api/invoices/{$invoiceId}", $this->payload([
            'tax_rate' => 0,
            'modification_reason' => 'cambio de precio',
            'items' => [[
                'product_id'   => $this->productId,
                'product_name' => 'Bolsa de cemento',
                'quantity'     => 1,
                'unit_price'   => 100.00,
            ]],
        ]));

        $response->assertOk();
        $this->assertSame(100.0, (float) $response->json('subtotal'));
        $this->assertSame(0.0, (float) $response->json('tax_amount'));
        $this->assertSame('cambio de precio', $response->json('modification_reason'));
        // Conserva el vendedor original.
        $this->assertSame($this->vendedor->id, $response->json('seller_id'));
        $this->assertSame(1, $response->json('items') ? count($response->json('items')) : 0);
    }

    public function test_store_rechaza_items_invalidos(): void
    {
        Sanctum::actingAs($this->vendedor);

        // quantity 0 → 422 (validación existente).
        $this->postJson('/api/invoices', $this->payload([
            'items' => [[
                'product_id'   => $this->productId,
                'product_name' => 'X',
                'quantity'     => 0,
                'unit_price'   => 100,
            ]],
        ]))->assertStatus(422);

        // Sin items → 422.
        $this->postJson('/api/invoices', $this->payload(['items' => []]))->assertStatus(422);

        // payment_method fuera del enum → 422.
        $this->postJson('/api/invoices', $this->payload(['payment_method' => 'bitcoin']))
            ->assertStatus(422);
    }

    public function test_roles_sin_facturacion_no_pueden(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'deposito']));
        $this->postJson('/api/invoices', $this->payload())->assertStatus(403);
    }
}

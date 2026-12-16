<?php

namespace Tests\Feature\Quote;

use App\Models\Client;
use App\Models\Currency;
use App\Models\Product;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * FASE 9 — Regresión del flujo MANUAL de presupuestos (POST/PUT /api/quotes)
 * ANTES y DESPUÉS de extraer QuoteService (criterio de aceptación global #1).
 */
class QuoteStoreRegressionTest extends TestCase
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
                'product_id'           => $this->productId,
                'product_name'         => 'Bolsa de cemento',
                'product_code'         => 'CEM-50',
                'quantity'             => 2,
                'unit_price'           => 1331.00,
                'base_unit_price'      => 1210.00,
                'price_adjust_percent' => 10,
            ]],
        ], $overrides);
    }

    public function test_store_crea_presupuesto_con_totales_y_snapshot(): void
    {
        Sanctum::actingAs($this->vendedor);

        $response = $this->postJson('/api/quotes', $this->payload());

        $response->assertStatus(201)
            ->assertJsonPath('client_name', 'Juan Pérez')
            ->assertJsonPath('client_type', 'regular')
            ->assertJsonPath('seller_id', $this->vendedor->id)
            ->assertJsonPath('payment_method', 'efectivo')
            ->assertJsonPath('estado', 'pendiente');

        $this->assertSame(21.0, (float) $response->json('tax_rate'));
        // subtotal = 2*1331 = 2662; IVA 21% = 559.02; total = 3221.02
        $this->assertSame(2662.0, (float) $response->json('subtotal'));
        $this->assertSame(559.02, (float) $response->json('tax_amount'));
        $this->assertSame(3221.02, (float) $response->json('total'));

        $item = $response->json('items.0');
        $this->assertSame(1331.00, (float) $item['unit_price']);
        $this->assertSame(2662.0, (float) $item['total_price']);
        $this->assertSame(1210.0, (float) $item['base_unit_price']);
        $this->assertSame(10.0, (float) $item['price_adjust_percent']);

        // Validez por defecto: +15 días.
        $quote = Quote::findOrFail($response->json('id'));
        $this->assertSame(now()->addDays(15)->toDateString(), $quote->valid_until->toDateString());
        $this->assertFalse((bool) $quote->sin_precios);
    }

    public function test_store_tax_rate_default_es_cero(): void
    {
        Sanctum::actingAs($this->vendedor);

        $payload = $this->payload();
        unset($payload['tax_rate']);

        $response = $this->postJson('/api/quotes', $payload);

        $response->assertStatus(201);
        $this->assertSame(0.0, (float) $response->json('tax_rate'));
        $this->assertSame(0.0, (float) $response->json('tax_amount'));
        $this->assertSame(2662.0, (float) $response->json('total'));
    }

    public function test_item_prices_redondea_y_usa_unit_price_como_base_si_falta_base(): void
    {
        Sanctum::actingAs($this->vendedor);

        $response = $this->postJson('/api/quotes', $this->payload([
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
        // unit = round(100 * 1.10, 2) = 110.00; base = unit_price porque no vino base.
        $this->assertSame(110.0, (float) $response->json('items.0.unit_price'));
        $this->assertSame(100.0, (float) $response->json('items.0.base_unit_price'));
        $this->assertSame(110.0, (float) $response->json('total'));

        $response2 = $this->postJson('/api/quotes', $this->payload([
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
        $this->assertSame(44.44, (float) $response2->json('items.0.unit_price'));
        $this->assertSame(133.32, (float) $response2->json('subtotal'));
    }

    public function test_vendedor_crea_bajo_su_id_y_admin_puede_atribuir_a_otro(): void
    {
        $otro = User::factory()->create(['role' => 'vendedor']);

        Sanctum::actingAs($this->vendedor);
        $r1 = $this->postJson('/api/quotes', $this->payload());
        $this->assertSame($this->vendedor->id, $r1->json('seller_id'));

        Sanctum::actingAs($this->admin);
        $r2 = $this->postJson('/api/quotes', $this->payload());
        $this->assertSame($this->admin->id, $r2->json('seller_id'));

        $r3 = $this->postJson('/api/quotes', $this->payload(['seller_id' => $otro->id]));
        $this->assertSame($otro->id, $r3->json('seller_id'));
    }

    public function test_update_reemplaza_items_y_recalcula_solo_dueno_o_admin(): void
    {
        Sanctum::actingAs($this->vendedor);
        $quoteId = $this->postJson('/api/quotes', $this->payload())->json('id');

        // Otro vendedor no puede editar (403).
        Sanctum::actingAs(User::factory()->create(['role' => 'vendedor']));
        $this->putJson("/api/quotes/{$quoteId}", $this->payload(['tax_rate' => 0]))->assertStatus(403);

        // Admin edita: 1 ítem de 1 unidad a 100, sin IVA.
        Sanctum::actingAs($this->admin);
        $response = $this->putJson("/api/quotes/{$quoteId}", $this->payload([
            'tax_rate' => 0,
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
        $this->assertSame(100.0, (float) $response->json('total'));
        $this->assertSame($this->vendedor->id, $response->json('seller_id'));
        $this->assertCount(1, $response->json('items'));
    }

    public function test_store_rechaza_items_invalidos(): void
    {
        Sanctum::actingAs($this->vendedor);

        $this->postJson('/api/quotes', $this->payload([
            'items' => [[
                'product_id'   => $this->productId,
                'product_name' => 'X',
                'quantity'     => 0,
                'unit_price'   => 100,
            ]],
        ]))->assertStatus(422);

        $this->postJson('/api/quotes', $this->payload(['items' => []]))->assertStatus(422);
        $this->postJson('/api/quotes', $this->payload(['payment_method' => 'bitcoin']))
            ->assertStatus(422);
    }

    public function test_deposito_guarda_sin_precios_y_oculta_importes(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'deposito']));

        $response = $this->postJson('/api/quotes', $this->payload(['tax_rate' => 0]));

        $response->assertStatus(201)
            ->assertJsonMissingPath('total')
            ->assertJsonPath('sin_precios', true);

        $quote = Quote::with('items')->findOrFail($response->json('id'));
        $this->assertSame(0.0, (float) $quote->total);
        $this->assertSame(0.0, (float) $quote->items->first()->unit_price);
    }

    public function test_show_solo_permite_dueno_o_admin(): void
    {
        Sanctum::actingAs($this->vendedor);
        $quoteId = $this->postJson('/api/quotes', $this->payload())->json('id');

        $this->getJson("/api/quotes/{$quoteId}")->assertOk()->assertJsonPath('id', $quoteId);

        Sanctum::actingAs(User::factory()->create(['role' => 'vendedor']));
        $this->getJson("/api/quotes/{$quoteId}")->assertStatus(403);

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/quotes/{$quoteId}")->assertOk();
    }
}

<?php

namespace Tests\Feature\Agent;

use App\Models\AgentDraft;
use App\Models\AgentDraftItem;
use App\Models\Client;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * FASE 5 — Pruebas obligatorias #10 (confirmación crea factura vía el
 * servicio de facturación), #11 (doble confirmación imposible) y #14
 * (revalidación de precios/stock al confirmar), más ownership, TTL,
 * roles y funcionamiento con el agente deshabilitado.
 */
class DraftConfirmTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private int $clientId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'agent.enabled' => true,
            'agent.roles'   => ['admin', 'vendedor'],
        ]);

        $this->user = User::factory()->create(['role' => 'vendedor']);
        $this->clientId = Client::create([
            'name' => 'Juan Pérez', 'phone' => '11-4444-0001', 'email' => 'jp@example.com',
            'type' => 'regular', 'active' => true,
        ])->id;
        $this->productId = $this->makeProduct(['precio_lista' => 1000, 'stock' => 30]);
    }

    private function makeProduct(array $attrs = []): int
    {
        static $currencyId = null;
        if ($currencyId === null || ! Currency::query()->whereKey($currencyId)->exists()) {
            $currencyId = Currency::create(['name' => 'Peso', 'symbol' => '$', 'rate' => 1, 'factor' => 0])->id;
        }

        return Product::create(array_merge([
            'name' => 'Bolsa de cemento', 'code' => 'CEM-50', 'precio_lista' => 1000,
            'price' => 1210, 'impuesto' => 21, 'profit_margin' => 10,
            'currency_id' => $currencyId, 'stock' => 30, 'visibility' => 'all',
        ], $attrs))->id;
    }

    /** Borrador consistente con el flujo del agente: 2 × 1331 = 2662 + IVA 21%. */
    private function makeDraft(array $overrides = [], array $itemOverrides = []): AgentDraft
    {
        $draft = AgentDraft::create(array_merge([
            'user_id'       => $this->user->id,
            'client_id'     => $this->clientId,
            'client_name'   => 'Juan Pérez',
            'client_type'   => 'regular',
            'payment_method'=> 'efectivo',
            'tax_rate'      => 21,
            'subtotal'      => 2662.00,
            'tax_amount'    => 559.02,
            'total'         => 3221.02,
            'status'        => AgentDraft::STATUS_PENDING,
            'expires_at'    => now()->addDay(),
        ], $overrides));

        AgentDraftItem::create(array_merge([
            'draft_id'             => $draft->id,
            'product_id'           => $this->productId,
            'product_name'         => 'Bolsa de cemento',
            'product_code'         => 'CEM-50',
            'quantity'             => 2,
            'base_unit_price'      => 1210.00,
            'price_adjust_percent' => 10,
            'unit_price'           => 1331.00,
            'total_price'          => 2662.00,
        ], $itemOverrides));

        return $draft;
    }

    // ---------------------------------------------------------- #10

    public function test_confirmar_borrador_crea_factura_con_totales(): void
    {
        $draft = $this->makeDraft();
        Sanctum::actingAs($this->user);

        $response = $this->postJson("/api/agent/drafts/{$draft->id}/confirm");

        $response->assertStatus(201)
            ->assertJsonPath('invoice.client_name', 'Juan Pérez')
            ->assertJsonPath('invoice.seller_id', $this->user->id)
            ->assertJsonPath('invoice.payment_method', 'efectivo');

        $invoice = Invoice::findOrFail($response->json('invoice.id'));
        $this->assertSame(2662.0, (float) $invoice->subtotal);
        $this->assertSame(559.02, (float) $invoice->tax_amount);
        $this->assertSame(3221.02, (float) $invoice->total);
        $this->assertSame(21, (int) $invoice->tax_rate);
        $this->assertCount(1, $invoice->items);
        $this->assertSame(1331.00, (float) $invoice->items->first()->unit_price);

        // Estado + vínculo con SU factura.
        $draft->refresh();
        $this->assertSame(AgentDraft::STATUS_CONFIRMED, $draft->status);
        $this->assertSame($invoice->id, $draft->confirmed_invoice_id);
        $this->assertNotNull($draft->confirmed_at);

        // Auditoría de la confirmación (acción del usuario, con factura enlazada).
        $this->assertDatabaseHas('agent_action_logs', [
            'action'     => 'confirmar_borrador',
            'status'     => 'ok',
            'draft_id'   => $draft->id,
            'invoice_id' => $invoice->id,
            'user_id'    => $this->user->id,
        ]);
    }

    // ---------------------------------------------------------- #11

    public function test_doble_confirmacion_es_imposible(): void
    {
        $draft = $this->makeDraft();
        Sanctum::actingAs($this->user);

        $this->postJson("/api/agent/drafts/{$draft->id}/confirm")->assertStatus(201);
        $second = $this->postJson("/api/agent/drafts/{$draft->id}/confirm");

        $second->assertStatus(409);
        $this->assertStringContainsString('ya fue facturado', $second->json('message'));

        // Exactamente UNA factura y un solo vínculo.
        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, Invoice::where('id', $draft->fresh()->confirmed_invoice_id)->count());
    }

    // ---------------------------------------------------------- #14

    public function test_revalida_precios_vigentes_y_pide_reconfirmar(): void
    {
        $draft = $this->makeDraft(); // snapshot: unit 1331 (precio_lista 1000)
        Sanctum::actingAs($this->user);

        // El precio del catálogo cambia DESPUÉS de preparar el borrador.
        Product::findOrFail($this->productId)->update(['precio_lista' => 2000]);

        // 1er intento: 409 price_changed, SIN factura; el borrador se
        // actualiza al precio vigente (2000*1.21*1.10 = 2662.00).
        $first = $this->postJson("/api/agent/drafts/{$draft->id}/confirm");

        $first->assertStatus(409)
            ->assertJsonPath('price_changed', true);

        $this->assertSame(0, Invoice::count());
        $changes = $first->json('price_changes');
        $this->assertCount(1, $changes);
        $this->assertSame(1331.0, (float) $changes[0]['old_unit_price']);
        $this->assertSame(2662.0, (float) $changes[0]['new_unit_price']);

        // El borrador quedó actualizado y sigue pendiente.
        $fresh = $draft->fresh('items');
        $this->assertSame(AgentDraft::STATUS_PENDING, $fresh->status);
        $this->assertSame(5324.0, (float) $fresh->subtotal);
        $this->assertSame(2662.0, (float) $fresh->items->first()->unit_price);

        // 2do intento (usuario revisó y confirma): factura al precio vigente.
        $second = $this->postJson("/api/agent/drafts/{$draft->id}/confirm");
        $second->assertStatus(201);

        $invoice = Invoice::findOrFail($second->json('invoice.id'));
        $this->assertSame(5324.0, (float) $invoice->subtotal);
        $this->assertSame(2662.00, (float) $invoice->items->first()->unit_price);
        $this->assertSame(1, Invoice::count());
    }

    public function test_stock_insuficiente_advierte_sin_bloquear(): void
    {
        Product::findOrFail($this->productId)->update(['stock' => 1]); // borrador pide 2
        $draft = $this->makeDraft();
        Sanctum::actingAs($this->user);

        $response = $this->postJson("/api/agent/drafts/{$draft->id}/confirm");

        // D2: advierte, no bloquea.
        $response->assertStatus(201);
        $this->assertCount(1, $response->json('stock_warnings'));
        $this->assertSame(1, Invoice::count());
    }

    // ---------------------------------------------------------- controles

    public function test_borrador_vencido_da_409_sin_facturar(): void
    {
        $draft = $this->makeDraft(['expires_at' => now()->subHour()]);
        Sanctum::actingAs($this->user);

        $this->postJson("/api/agent/drafts/{$draft->id}/confirm")
            ->assertStatus(409)
            ->assertJsonPath('message', 'El borrador venció. Prepará uno nuevo.');

        $this->assertSame(0, Invoice::count());
        $this->assertSame(AgentDraft::STATUS_EXPIRED, $draft->fresh()->status);
    }

    public function test_borrador_cancelado_da_409(): void
    {
        $draft = $this->makeDraft(['status' => AgentDraft::STATUS_CANCELLED]);
        Sanctum::actingAs($this->user);

        $this->postJson("/api/agent/drafts/{$draft->id}/confirm")->assertStatus(409);
        $this->assertSame(0, Invoice::count());
    }

    public function test_borrador_ajeno_no_se_puede_confirmar(): void
    {
        $draft = $this->makeDraft();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->postJson("/api/agent/drafts/{$draft->id}/confirm")->assertStatus(404);
        $this->assertSame(0, Invoice::count());
        $this->assertSame(AgentDraft::STATUS_PENDING, $draft->fresh()->status);
    }

    public function test_confirm_funciona_con_agente_deshabilitado(): void
    {
        // Un borrador ya preparado debe poder facturarse aunque el LLM
        // esté apagado: la confirmación es del usuario, no del agente.
        config(['agent.enabled' => false]);
        $draft = $this->makeDraft();
        Sanctum::actingAs($this->user);

        $this->postJson("/api/agent/drafts/{$draft->id}/confirm")->assertStatus(201);
        $this->assertSame(1, Invoice::count());
    }

    public function test_rol_sin_permiso_da_403(): void
    {
        $draft = $this->makeDraft();
        Sanctum::actingAs(User::factory()->create(['role' => 'deposito']));

        $this->postJson("/api/agent/drafts/{$draft->id}/confirm")->assertStatus(403);
        $this->assertSame(0, Invoice::count());
    }

    public function test_sin_token_da_401(): void
    {
        $draft = $this->makeDraft();
        $this->postJson("/api/agent/drafts/{$draft->id}/confirm")->assertStatus(401);
        $this->assertSame(0, Invoice::count());
    }
}

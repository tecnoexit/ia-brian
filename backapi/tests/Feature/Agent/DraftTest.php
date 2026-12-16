<?php

namespace Tests\Feature\Agent;

use App\Models\AgentDraft;
use App\Models\Client;
use App\Models\Currency;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pruebas obligatorias #7 (creación de borradores) y #8 (cantidades
 * inválidas rechazadas), más propiedad, TTL y borrador vistos desde el
 * endpoint GET /api/agent/drafts/{id}.
 */
class DraftTest extends TestCase
{
    use RefreshDatabase;

    private const LLM_URL = 'http://127.0.0.1:8080/v1/chat/completions';

    private User $user;
    private int $clientId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'agent.enabled'         => true,
            'agent.llm.base_url'    => 'http://127.0.0.1:8080/v1',
            'agent.llm.model'       => 'test-model',
            'agent.roles'           => ['admin', 'vendedor'],
            'agent.draft_ttl_hours' => 24,
        ]);

        $this->user = User::factory()->create(['role' => 'vendedor']);

        $currency = Currency::create(['name' => 'Peso', 'symbol' => '$', 'rate' => 1, 'factor' => 0]);
        $this->clientId = Client::create([
            'name' => 'Juan Pérez', 'type' => 'regular', 'active' => true,
        ])->id;
        $this->productId = Product::create([
            'name' => 'Bolsa de cemento', 'code' => 'CEM-50', 'precio_lista' => 1000,
            'price' => 1210, 'impuesto' => 21, 'profit_margin' => 10,
            'currency_id' => $currency->id, 'stock' => 30, 'visibility' => 'all',
        ])->id;
    }

    private function toolCall(string $tool, array $args): array
    {
        return [
            'choices' => [[
                'message' => [
                    'role'       => 'assistant',
                    'content'    => null,
                    'tool_calls' => [[
                        'id'       => 'call_1',
                        'type'     => 'function',
                        'function' => ['name' => $tool, 'arguments' => json_encode($args)],
                    ]],
                ],
            ]],
        ];
    }

    private function chatWithTool(string $tool, array $args, string $finalReply = 'Listo.')
    {
        Http::fake([
            self::LLM_URL => Http::sequence()
                ->push($this->toolCall($tool, $args))
                ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => $finalReply]]]]),
        ]);

        return $this->postJson('/api/agent/chat', ['message' => 'preparar venta']);
    }

    public function test_preparar_borrador_persiste_snapshot_importes_y_ttl(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->chatWithTool('preparar_borrador', [
            'customer_id' => $this->clientId,
            'tax_rate'    => 21,
            'items'       => [['product_id' => $this->productId, 'quantity' => 3]],
        ]);

        $response->assertOk();
        $draftId = $response->json('draft_id');
        $this->assertNotNull($draftId, 'La respuesta debe referenciar el borrador creado');

        $draft = AgentDraft::with('items')->findOrFail($draftId);

        // Ownership y snapshot (prueba #7).
        $this->assertSame($this->user->id, $draft->user_id);
        $this->assertSame('Juan Pérez', $draft->client_name);
        $this->assertSame('regular', $draft->client_type);
        $this->assertSame(AgentDraft::STATUS_PENDING, $draft->status);

        // Importes: 3 × 1331 = 3993; IVA 21% = 838.53; total = 4831.53.
        $this->assertSame(3993.00, $draft->subtotal);
        $this->assertSame(838.53, $draft->tax_amount);
        $this->assertSame(4831.53, $draft->total);

        // Ítem con snapshot y fórmula del servidor.
        $this->assertCount(1, $draft->items);
        $item = $draft->items->first();
        $this->assertSame(3, $item->quantity);
        $this->assertSame(1210.00, $item->base_unit_price);
        $this->assertSame(10.0, $item->price_adjust_percent);
        $this->assertSame(1331.00, $item->unit_price);
        $this->assertSame(3993.00, $item->total_price);

        // TTL configurado.
        $this->assertNotNull($draft->expires_at);
        $this->assertTrue($draft->expires_at->isFuture());

        // El borrador queda vinculado al mensaje tool de la conversación.
        $this->assertDatabaseHas('agent_messages', [
            'conversation_id' => $response->json('conversation_id'),
            'role'            => 'tool',
            'draft_id'        => $draftId,
        ]);

        // Auditoría con el draft_id.
        $this->assertDatabaseHas('agent_action_logs', [
            'action'  => 'preparar_borrador',
            'status'  => 'ok',
            'draft_id' => $draftId,
        ]);
    }

    public function test_preparar_borrador_con_cantidades_invalidas_falla_sin_persistir(): void
    {
        Sanctum::actingAs($this->user);

        // Un solo fake: el tool call se construye a partir del propio request
        // y un contador alterna las 2 respuestas por turno de chat
        // (evita que Http::fake acumule sequences ya consumidas).
        $step = 0;
        Http::fake(function ($request) use (&$step) {
            $body = $request->data();
            if ($step++ % 2 === 0) {
                $items = json_decode($body['message'] ?? '{}', true)['items']
                    ?? [['product_id' => $this->productId, 'quantity' => 0]];

                return Http::response($this->toolCall('preparar_borrador', [
                    'customer_id' => $this->clientId,
                    'items'       => $items,
                ]));
            }

            return Http::response(
                ['choices' => [['message' => ['role' => 'assistant', 'content' => 'No pude guardarlo.']]]]
            );
        });

        foreach ([0, -1, 'mucho'] as $badQuantity) {
            $response = $this->postJson('/api/agent/chat', [
                'message' => json_encode([
                    'items' => [['product_id' => $this->productId, 'quantity' => $badQuantity]],
                ]),
            ]);

            $response->assertOk();
            $this->assertNull($response->json('draft_id'), "No debe crear borrador con cantidad {$badQuantity}");

            // El resultado del tool devuelto al modelo es un error de validación.
            $toolMsg = \App\Models\AgentConversation::find($response->json('conversation_id'))
                ->messages()->where('role', 'tool')->first();
            $this->assertFalse($toolMsg->tool_result['ok']);
            $this->assertStringContainsString('Argumentos inválidos', $toolMsg->tool_result['error']);
        }

        // Ni un solo borrador en la BD.
        $this->assertSame(0, AgentDraft::count());
        $this->assertSame(0, \App\Models\AgentActionLog::where('status', 'ok')->count());
    }

    public function test_borrador_de_cliente_inactivo_se_rechaza(): void
    {
        $inactive = Client::create(['name' => 'Cerrado', 'type' => 'regular', 'active' => false]);
        Sanctum::actingAs($this->user);

        $response = $this->chatWithTool('preparar_borrador', [
            'customer_id' => $inactive->id,
            'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
        ]);

        $response->assertOk();
        $this->assertNull($response->json('draft_id'));
        $this->assertSame(0, AgentDraft::count());
    }

    public function test_tax_rate_como_fraccion_se_normaliza_en_el_borrador(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->chatWithTool('preparar_borrador', [
            'customer_id' => $this->clientId,
            'tax_rate'    => 0.21,
            'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
        ]);
        $response->assertOk();

        $draft = AgentDraft::findOrFail($response->json('draft_id'));
        // 1331 * 21% = 279.51 (NO 1331 * 0.21% como pasó en el primer test real).
        $this->assertSame(21.0, $draft->tax_rate);
        $this->assertSame(279.51, $draft->tax_amount);
        $this->assertSame(1610.51, $draft->total);
    }

    public function test_get_borrador_propio_devuelve_detalle(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->chatWithTool('preparar_borrador', [
            'customer_id' => $this->clientId,
            'items'       => [['product_id' => $this->productId, 'quantity' => 2]],
        ]);
        $draftId = $response->json('draft_id');

        $this->getJson("/api/agent/drafts/{$draftId}")
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('client_name', 'Juan Pérez')
            ->assertJsonStructure(['id', 'items' => [['product_name', 'unit_price']], 'expires_at']);
    }

    public function test_borrador_ajeno_no_es_visible(): void
    {
        Sanctum::actingAs($this->user);
        $response = $this->chatWithTool('preparar_borrador', [
            'customer_id' => $this->clientId,
            'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
        ]);
        $draftId = $response->json('draft_id');

        // Otro usuario con permiso: 404 (sin filtrar existence).
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson("/api/agent/drafts/{$draftId}")->assertStatus(404);
    }

    public function test_consultar_borrador_herramienta_respeta_ownership(): void
    {
        // Borrador creado directamente a nombre de $user (sin pasar por chat:
        // evita acumular stubs de Http::fake dentro del mismo test).
        $draft = AgentDraft::create([
            'user_id'    => $this->user->id,
            'client_id'  => $this->clientId,
            'client_name' => 'Juan Pérez',
            'client_type' => 'regular',
            'subtotal'   => 1331.00,
            'tax_amount' => 0.0,
            'total'      => 1331.00,
            'status'     => AgentDraft::STATUS_PENDING,
            'expires_at' => now()->addDay(),
        ]);

        // Un solo fake para ambas fases: una bandera decide qué tool pide el
        // "modelo" (el primer stub de URL manda; fakes acumulados fallarían
        // con "sequence is empty").
        $askOwningUser = false;
        Http::fake(function () use (&$askOwningUser, $draft) {
            static $step = 0;
            if ($step++ % 2 === 0) {
                return Http::response($this->toolCall('consultar_borrador', ['draft_id' => $draft->id]));
            }

            return Http::response(
                ['choices' => [['message' => ['role' => 'assistant', 'content' => $askOwningUser ? 'Ahí está.' : 'No lo encuentro.']]]]
            );
        });

        // Usuario ajeno intenta verlo vía tool (contexto = usuario autenticado).
        $other = User::factory()->create(['role' => 'vendedor']);
        Sanctum::actingAs($other);
        $resp = $this->postJson('/api/agent/chat', ['message' => 'ver borrador ' . $draft->id]);
        $resp->assertOk();

        $toolMsg = \App\Models\AgentConversation::find($resp->json('conversation_id'))
            ->messages()->where('role', 'tool')->first();
        $this->assertFalse($toolMsg->tool_result['ok']);
        $this->assertStringContainsString('no encontrado', $toolMsg->tool_result['error']);

        // Y el dueño sí puede verlo con la misma herramienta.
        $askOwningUser = true;
        Sanctum::actingAs($this->user);
        $resp2 = $this->postJson('/api/agent/chat', ['message' => 'ver borrador']);
        $resp2->assertOk();

        $toolMsg2 = \App\Models\AgentConversation::find($resp2->json('conversation_id'))
            ->messages()->where('role', 'tool')->first();
        $this->assertTrue($toolMsg2->tool_result['ok']);
        $this->assertSame($draft->id, $toolMsg2->tool_result['draft_id']);
    }

    public function test_borrador_vencido_reporta_expired_perezosamente(): void
    {
        Sanctum::actingAs($this->user);
        $response = $this->chatWithTool('preparar_borrador', [
            'customer_id' => $this->clientId,
            'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
        ]);
        $draftId = $response->json('draft_id');

        // Simula el paso del TTL.
        AgentDraft::findOrFail($draftId)->update(['expires_at' => now()->subHour()]);

        $this->getJson("/api/agent/drafts/{$draftId}")
            ->assertOk()
            ->assertJsonPath('status', 'expired');

        $this->assertSame('expired', AgentDraft::findOrFail($draftId)->status);
    }

    public function test_borradores_solo_de_rol_habilitado(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'deposito']));
        $this->getJson('/api/agent/drafts/1')->assertStatus(403);
    }
}

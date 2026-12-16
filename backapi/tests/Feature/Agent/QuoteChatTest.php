<?php

namespace Tests\Feature\Agent;

use App\Models\AgentConversation;
use App\Models\Client;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * FASE 9 — Flujo conversacional: listado informal de pedido → búsqueda en
 * lote → confirmación del cliente → creación del presupuesto (quote_id en
 * la respuesta, mensaje tool, auditoría e historial). LLM simulado.
 */
class QuoteChatTest extends TestCase
{
    use RefreshDatabase;

    private const LLM_URL = 'http://127.0.0.1:8080/v1/chat/completions';

    private User $user;
    private int $clientId;
    private int $cementoId;
    private int $discoId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'agent.enabled'         => true,
            'agent.llm.base_url'    => 'http://127.0.0.1:8080/v1',
            'agent.llm.model'       => 'test-model',
            'agent.max_tool_rounds' => 5,
            'agent.roles'           => ['admin', 'vendedor'],
        ]);

        $this->user = User::factory()->create(['role' => 'vendedor']);

        $currency = Currency::create(['name' => 'Peso', 'symbol' => '$', 'rate' => 1, 'factor' => 0]);
        $this->clientId = Client::create([
            'name' => 'Juan Pérez', 'phone' => '11-4444-0001', 'email' => 'jp@example.com',
            'type' => 'regular', 'active' => true,
        ])->id;

        $this->cementoId = Product::create([
            'name' => 'Bolsa de cemento 50kg', 'code' => 'CEM-50', 'description' => 'Cemento Portland',
            'precio_lista' => 1000, 'price' => 1210, 'impuesto' => 21, 'profit_margin' => 10,
            'currency_id' => $currency->id, 'stock' => 30, 'visibility' => 'all',
        ])->id;

        $this->discoId = Product::create([
            'name' => 'Disco de corte 7 pulgadas', 'code' => 'DIS-7', 'description' => 'Disco abrasivo',
            'precio_lista' => 500, 'price' => 605, 'impuesto' => 21, 'profit_margin' => 10,
            'currency_id' => $currency->id, 'stock' => 20, 'visibility' => 'all',
        ])->id;
    }

    private function toolCall(string $tool, array $args, string $id = 'call_1'): array
    {
        return [
            'choices' => [[
                'message' => [
                    'role'       => 'assistant',
                    'content'    => null,
                    'tool_calls' => [[
                        'id'       => $id,
                        'type'     => 'function',
                        'function' => ['name' => $tool, 'arguments' => json_encode($args)],
                    ]],
                ],
            ]],
        ];
    }

    private function text(string $content): array
    {
        return ['choices' => [['message' => ['role' => 'assistant', 'content' => $content]]]];
    }

    public function test_flujo_pedido_informal_pregunta_confirmacion_y_crea_presupuesto(): void
    {
        Sanctum::actingAs($this->user);

        // Un solo Http::fake con contador para ambos turnos (Http::fake
        // acumula stubs entre llamadas dentro del mismo test).
        $step = 0;
        $responses = [
            1 => $this->toolCall('analizar_pedido', [
                'cliente' => 'Juan Pérez',
                'items'   => [
                    ['descripcion' => 'bolsas de cemento', 'cantidad' => 10],
                    ['descripcion' => 'discos de corte', 'cantidad' => 5],
                ],
            ]),
            2 => $this->text('Encontré los productos y el cliente Juan Pérez. ¿Confirmás que arme el presupuesto?'),
            3 => $this->toolCall('analizar_pedido', [
                'cliente' => 'Juan Pérez',
                'items'   => [
                    ['descripcion' => 'bolsas de cemento', 'cantidad' => 10],
                    ['descripcion' => 'discos de corte', 'cantidad' => 5],
                ],
            ]),
            4 => $this->toolCall('crear_presupuesto', [
                'customer_id' => $this->clientId,
                'items'       => [
                    ['product_id' => $this->cementoId, 'quantity' => 10],
                    ['product_id' => $this->discoId, 'quantity' => 5],
                ],
            ]),
            5 => $this->text('Listo, creé el presupuesto para Juan Pérez por un total de $16.637,50.'),
        ];

        Http::fake(function () use (&$step, $responses) {
            $step++;

            return Http::response($responses[$step] ?? $responses[5]);
        });

        $first = $this->postJson('/api/agent/chat', [
            'message' => "Pedido Juan Pérez:\n10 bolsas de cemento\n5 discos de corte",
        ]);

        $first->assertOk()
            ->assertJsonPath('quote_id', null);
        $this->assertSame(['analizar_pedido'], $first->json('used_tools'));
        $this->assertStringContainsString('Confirmás', $first->json('reply'));
        $this->assertSame(0, Quote::count(), 'No debe crear el presupuesto antes de la confirmación');

        $conversation = AgentConversation::findOrFail($first->json('conversation_id'));
        $toolMessages = $conversation->messages()->where('role', 'tool')->get();
        $this->assertSame('analizar_pedido', $toolMessages[0]->tool_name);
        $this->assertTrue($toolMessages[0]->tool_result['listo_para_crear']);
        $this->assertSame($this->cementoId, $toolMessages[0]->tool_result['propuesta']['items'][0]['product_id']);
        $this->assertSame(10, $toolMessages[0]->tool_result['propuesta']['items'][0]['cantidad']);
        $this->assertSame($this->discoId, $toolMessages[0]->tool_result['propuesta']['items'][1]['product_id']);
        $this->assertSame(5, $toolMessages[0]->tool_result['propuesta']['items'][1]['cantidad']);
        $this->assertArrayNotHasKey('total', $toolMessages[0]->tool_result['propuesta']);
        $this->assertArrayNotHasKey('stock_warnings', $toolMessages[0]->tool_result);

        // Turno 2: el vendedor confirma → recién ahora se crea el presupuesto.
        $second = $this->postJson('/api/agent/chat', [
            'conversation_id' => $first->json('conversation_id'),
            'message'         => 'Sí, confirmado: es para Juan Pérez, armá el presupuesto.',
        ]);

        $second->assertOk();
        $quoteId = $second->json('quote_id');
        $this->assertNotNull($quoteId, 'La respuesta debe incluir quote_id');
        $this->assertSame(['analizar_pedido', 'crear_presupuesto'], $second->json('used_tools'));

        $quote = Quote::with('items')->findOrFail($quoteId);
        $this->assertSame($this->user->id, $quote->seller_id);
        $this->assertSame('Juan Pérez', $quote->client_name);
        $this->assertSame('pendiente', $quote->estado);
        $this->assertCount(2, $quote->items);
        $this->assertSame(10, $quote->items->firstWhere('product_id', $this->cementoId)->quantity);
        $this->assertSame(5, $quote->items->firstWhere('product_id', $this->discoId)->quantity);
        // 10 × 1331 + 5 × 665.50 = 16637.50 (sin IVA, default 0)
        $this->assertSame(16637.5, (float) $quote->subtotal);
        $this->assertSame(0.0, (float) $quote->tax_amount);
        $this->assertSame(16637.5, (float) $quote->total);

        $cementoItem = $quote->items->firstWhere('product_id', $this->cementoId);
        $this->assertSame(1331.0, (float) $cementoItem->unit_price);
        $this->assertSame(13310.0, (float) $cementoItem->total_price);

        // Auditoría y mensaje tool enlazados al presupuesto; CERO facturas.
        $this->assertDatabaseHas('agent_action_logs', [
            'action'   => 'crear_presupuesto',
            'status'   => 'ok',
            'quote_id' => $quoteId,
            'user_id'  => $this->user->id,
        ]);
        $this->assertDatabaseHas('agent_messages', [
            'conversation_id' => $first->json('conversation_id'),
            'role'            => 'tool',
            'tool_name'       => 'crear_presupuesto',
            'quote_id'        => $quoteId,
        ]);
        $this->assertSame(0, Invoice::count());

        // El historial expone quote_id para renderizar la tarjeta al reabrir.
        $history = $this->getJson('/api/agent/conversations/' . $first->json('conversation_id') . '/messages');
        $history->assertOk();
        $quoteMessage = collect($history->json('messages'))->firstWhere('quote_id', $quoteId);
        $this->assertNotNull($quoteMessage);
        $this->assertSame('tool', $quoteMessage['role']);

        // La tarjeta usa GET /api/quotes/{id} (endpoint existente): dueño sí, ajeno 403.
        $this->getJson("/api/quotes/{$quoteId}")
            ->assertOk()
            ->assertJsonPath('id', $quoteId)
            ->assertJsonPath('client_name', 'Juan Pérez');
        Sanctum::actingAs(User::factory()->create(['role' => 'vendedor']));
        $this->getJson("/api/quotes/{$quoteId}")->assertStatus(403);
    }

    public function test_crear_presupuesto_con_cantidad_invalida_no_persiste_ni_crea_factura(): void
    {
        Sanctum::actingAs($this->user);

        Http::fake([
            self::LLM_URL => Http::sequence()
                ->push($this->toolCall('crear_presupuesto', [
                    'customer_id' => $this->clientId,
                    'items'       => [['product_id' => $this->cementoId, 'quantity' => 0]],
                ]))
                ->push($this->text('No pude crear el presupuesto: la cantidad debe ser mayor a cero.')),
        ]);

        $response = $this->postJson('/api/agent/chat', ['message' => 'Armá el presupuesto']);
        $response->assertOk()->assertJsonPath('quote_id', null);

        $this->assertSame(0, Quote::count());
        $this->assertSame(0, Invoice::count());

        $toolMsg = AgentConversation::findOrFail($response->json('conversation_id'))
            ->messages()->where('role', 'tool')->first();
        $this->assertFalse($toolMsg->tool_result['ok']);
        $this->assertStringContainsString('Argumentos inválidos', $toolMsg->tool_result['error']);
        $this->assertSame(0, \App\Models\AgentActionLog::where('status', 'ok')->count());
    }
}

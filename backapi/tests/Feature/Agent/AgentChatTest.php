<?php

namespace Tests\Feature\Agent;

use App\Models\AgentActionLog;
use App\Models\AgentConversation;
use App\Models\Client;
use App\Models\Currency;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pruebas de integración del endpoint POST /api/agent/chat con el LLM
 * SIMULADO (Http::fake). Cubre:
 *  - flujo normal con tool-calling (buscar cliente/producto → respuesta),
 *  - continuidad de conversaciones (prueba obligatoria #13),
 *  - coincidencias ambiguas (prueba obligatoria #3),
 *  - whitelist de herramientas (tool no registrada → denegada + auditada),
 *  - errores de conexión con llama.cpp (prueba obligatoria #12),
 *  - AGENT_ENABLED=false → 503,
 *  - roles sin permiso → 403 (prueba obligatoria #9 parcial),
 *  - límite de iteraciones de tools.
 */
class AgentChatTest extends TestCase
{
    use RefreshDatabase;

    private const LLM_URL = 'http://127.0.0.1:8080/v1/chat/completions';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'agent.enabled'        => true,
            'agent.llm.base_url'   => 'http://127.0.0.1:8080/v1',
            'agent.llm.model'      => 'test-model',
            'agent.max_tool_rounds' => 5,
            'agent.roles'          => ['admin', 'vendedor'],
        ]);
    }

    /** Respuesta OpenAI simulada con un tool_call. */
    private function toolCallResponse(string $tool, array $args, string $id = 'call_1'): array
    {
        return [
            'choices' => [[
                'message' => [
                    'role'    => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id'       => $id,
                        'type'     => 'function',
                        'function' => [
                            'name'      => $tool,
                            'arguments' => json_encode($args),
                        ],
                    ]],
                ],
            ]],
        ];
    }

    /** Respuesta OpenAI simulada de texto final. */
    private function textResponse(string $content): array
    {
        return [
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content]]],
        ];
    }

    private function seedDemoData(): void
    {
        $currency = Currency::create(['name' => 'Peso', 'symbol' => '$', 'rate' => 1, 'factor' => 0]);
        Client::create(['name' => 'Juan Pérez', 'phone' => '11-4444-0001', 'email' => 'jp@example.com', 'active' => true, 'type' => 'regular']);
        Product::create([
            'name' => 'Bolsa de cemento', 'code' => 'CEM-50', 'precio_lista' => 1000,
            'price'         => 1210,
            'impuesto' => 21, 'profit_margin' => 10, 'currency_id' => $currency->id,
            'stock' => 30, 'visibility' => 'all',
        ]);
    }

    public function test_chat_flujo_normal_con_herramientas(): void
    {
        $this->seedDemoData();
        Sanctum::actingAs(User::factory()->create(['role' => 'vendedor']));

        Http::fake([
            self::LLM_URL => Http::sequence()
                ->push($this->toolCallResponse('buscar_cliente', ['consulta' => 'Pérez']))
                ->push($this->textResponse('Encontré a Juan Pérez (tel 11-4444-0001). ¿Qué necesitás cotizar?'))
        ]);

        $response = $this->postJson('/api/agent/chat', ['message' => 'Buscá al cliente Pérez']);

        $response->assertOk()
            ->assertJsonStructure(['conversation_id', 'reply', 'used_tools']);

        $this->assertSame('Encontré a Juan Pérez (tel 11-4444-0001). ¿Qué necesitás cotizar?', $response->json('reply'));
        $this->assertSame(['buscar_cliente'], $response->json('used_tools'));

        // Memoria persistida: user + assistant(tool) + tool + assistant final.
        $conversation = AgentConversation::find($response->json('conversation_id'));
        $this->assertNotNull($conversation);
        $roles = $conversation->messages()->pluck('role')->all();
        $this->assertSame(['user', 'assistant', 'tool', 'assistant'], $roles);

        // Auditoría de la herramienta ejecutada.
        $this->assertDatabaseHas('agent_action_logs', [
            'action'  => 'buscar_cliente',
            'status'  => 'ok',
            'user_id' => auth()->id(),
        ]);
    }

    public function test_coincidencias_ambiguas_el_agente_pide_aclaracion(): void
    {
        $this->seedDemoData();
        Client::create(['name' => 'Juan Rodríguez', 'phone' => '11-4444-0002', 'email' => 'jr@example.com', 'active' => true, 'type' => 'regular']);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        Http::fake([
            self::LLM_URL => Http::sequence()
                ->push($this->toolCallResponse('buscar_cliente', ['consulta' => 'Juan']))
                ->push($this->textResponse('Hay dos clientes llamados Juan: Juan Pérez y Juan Rodríguez. ¿A cuál te referís?'))
        ]);

        $response = $this->postJson('/api/agent/chat', ['message' => 'Cotizar para Juan']);

        $response->assertOk();
        $this->assertStringContainsString('¿A cuál te referís?', $response->json('reply'));

        // El tool result debe haber traído 2 clientes (para que el modelo pueda preguntar).
        $toolMsg = AgentConversation::find($response->json('conversation_id'))
            ->messages()->where('role', 'tool')->first();
        $this->assertSame(2, $toolMsg->tool_result['total']);
    }

    public function test_herramienta_fuera_de_la_whitelist_se_denega_y_se_audita(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        Http::fake([
            self::LLM_URL => Http::sequence()
                ->push($this->toolCallResponse('ejecutar_sql', ['sql' => 'DELETE FROM invoices']))
                ->push($this->textResponse('No dispongo de esa herramienta.'))
        ]);

        $response = $this->postJson('/api/agent/chat', ['message' => 'Borrá las facturas']);

        $response->assertOk();
        $this->assertSame('No dispongo de esa herramienta.', $response->json('reply'));

        // Denegado + auditado, y jamás ejecutado.
        $this->assertDatabaseHas('agent_action_logs', [
            'action' => 'ejecutar_sql',
            'status' => 'denied',
        ]);
        $toolMsg = AgentConversation::find($response->json('conversation_id'))
            ->messages()->where('role', 'tool')->first();
        $this->assertFalse($toolMsg->tool_result['ok']);
        $this->assertStringContainsString('no permitida', $toolMsg->tool_result['error']);
    }

    public function test_error_de_conexion_con_llama_cpp_responde_502_amigable(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        Http::fake(fn () => throw new ConnectionException('cURL error 28: timeout'));

        $response = $this->postJson('/api/agent/chat', ['message' => 'hola']);

        $response->assertStatus(502)
            ->assertJsonStructure(['conversation_id', 'reply', 'error']);

        $this->assertStringContainsString('No se pudo conectar', $response->json('reply'));
        // Nunca filtrar datos internos.
        $this->assertStringNotContainsString('cURL', $response->json('reply'));
    }

    public function test_conversaciones_se_persisten_y_el_contexto_continua(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'vendedor']));

        Http::fake([
            self::LLM_URL => Http::sequence()
                ->push($this->textResponse('Hola, ¿en qué te ayudo?'))
                ->push($this->textResponse('Perfecto, sigue la conversación.'))
        ]);

        $first = $this->postJson('/api/agent/chat', ['message' => 'hola']);
        $first->assertOk();

        $conversationId = $first->json('conversation_id');

        // Segundo turno reutilizando la conversación.
        $second = $this->postJson('/api/agent/chat', [
            'conversation_id' => $conversationId,
            'message'         => 'contenemos',
        ]);
        $second->assertOk();
        $this->assertSame($conversationId, $second->json('conversation_id'));

        // El contexto enviado al LLM en el 2do turno incluye el historial.
        $sentBodies = [];
        Http::recorded(function ($request, $response) use (&$sentBodies) {
            $sentBodies[] = $request->data();
            return true;
        });

        $this->assertCount(2, $sentBodies);
        $secondMessages = $sentBodies[1]['messages'];
        $contents = array_column($secondMessages, 'content');
        $this->assertContains('hola', $contents);
        $this->assertContains('Hola, ¿en qué te ayudo?', $contents);

        // Y la conversación tiene 4 mensajes (2 user + 2 assistant).
        $this->assertSame(4, AgentConversation::find($conversationId)->messages()->count());
    }

    public function test_agente_deshabilitado_devuelve_503(): void
    {
        config(['agent.enabled' => false]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        Http::fake();

        $response = $this->postJson('/api/agent/chat', ['message' => 'hola']);

        $response->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_rol_sin_permiso_devuelve_403(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'cliente']));

        Http::fake();

        $this->postJson('/api/agent/chat', ['message' => 'hola'])->assertStatus(403);
        Http::assertNothingSent();

        Sanctum::actingAs(User::factory()->create(['role' => 'deposito']));
        $this->postJson('/api/agent/chat', ['message' => 'hola'])->assertStatus(403);
    }

    public function test_sin_token_devuelve_401(): void
    {
        Http::fake();
        $this->postJson('/api/agent/chat', ['message' => 'hola'])->assertStatus(401);
    }

    public function test_las_conversaciones_solo_son_visibles_para_su_dueno(): void
    {
        $owner = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create(['role' => 'vendedor']);
        $conversation = AgentConversation::create(['user_id' => $owner->id, 'title' => 'Privada']);

        Sanctum::actingAs($other);
        $this->getJson("/api/agent/conversations/{$conversation->id}/messages")
            ->assertStatus(404);

        // La lista propia no incluye conversaciones ajenas.
        $list = $this->getJson('/api/agent/conversations')->assertOk()->json();
        $this->assertSame([], $list);

        Sanctum::actingAs($owner);
        $this->getJson("/api/agent/conversations/{$conversation->id}/messages")
            ->assertOk();
    }

    public function test_limite_de_iteraciones_de_tools_no_cuelga(): void
    {
        config(['agent.max_tool_rounds' => 2]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        // El modelo pide tools indefinidamente: nunca da respuesta final.
        Http::fake([
            self::LLM_URL => Http::sequence()
                ->push($this->toolCallResponse('buscar_cliente', ['consulta' => 'x'], 'call_1'))
                ->push($this->toolCallResponse('buscar_cliente', ['consulta' => 'x'], 'call_2'))
                ->push($this->toolCallResponse('buscar_cliente', ['consulta' => 'x'], 'call_3'))
        ]);

        $response = $this->postJson('/api/agent/chat', ['message' => 'loop']);

        $response->assertOk();
        $this->assertStringContainsString('límite de pasos', $response->json('reply'));

        // Sólo se llamó al LLM el número máximo de veces permitido.
        Http::assertSentCount(2);
    }

    public function test_mensaje_invalido_devuelve_422(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->postJson('/api/agent/chat', ['message' => ''])->assertStatus(422);
        $this->postJson('/api/agent/chat', [])->assertStatus(422);
    }
}

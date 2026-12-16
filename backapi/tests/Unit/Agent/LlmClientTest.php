<?php

namespace Tests\Unit\Agent;

use App\Services\Agent\LlmClient;
use App\Services\Agent\LlmException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * FASE 2 — Integración con llama.cpp.
 * Todas las respuestas del LLM están simuladas con Http::fake:
 * ninguna prueba toca un servidor real ni datos comerciales.
 */
class LlmClientTest extends TestCase
{
    private const BASE_URL = 'http://127.0.0.1:8080/v1';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'agent.enabled'         => true,
            'agent.llm.base_url'    => self::BASE_URL,
            'agent.llm.model'       => 'test-model',
            'agent.llm.api_key'     => 'test-key',
            'agent.llm.timeout'     => 5,
            'agent.llm.max_tokens'  => 1000,
        ]);
    }

    public function test_chat_devuelve_el_mensaje_del_asistente(): void
    {
        Http::fake([
            self::BASE_URL . '/chat/completions' => Http::response([
                'choices' => [
                    ['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Hola, ¿en qué te ayudo?']],
                ],
            ]),
        ]);

        $message = app(LlmClient::class)->chat([
            ['role' => 'user', 'content' => 'hola'],
        ]);

        $this->assertSame('Hola, ¿en qué te ayudo?', $message['content']);
        $this->assertSame('assistant', $message['role']);

        Http::assertSent(function ($request) {
            return $request['model'] === 'test-model'
                && $request['messages'] === [['role' => 'user', 'content' => 'hola']]
                && $request['max_tokens'] === 1000
                && $request['stream'] === false
                && ! array_key_exists('tools', $request->data())
                && $request->hasHeader('Authorization', 'Bearer test-key');
        });
    }

    public function test_chat_envia_las_herramientas_cuando_se_indican(): void
    {
        Http::fake([
            self::BASE_URL . '/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['role' => 'assistant', 'content' => null]],
                ],
            ]),
        ]);

        $tools = [[
            'type' => 'function',
            'function' => [
                'name' => 'buscar_producto',
                'description' => 'Busca productos',
                'parameters' => ['type' => 'object', 'properties' => []],
            ],
        ]];

        app(LlmClient::class)->chat([['role' => 'user', 'content' => 'x']], $tools);

        Http::assertSent(fn ($request) => $request['tools'] === $tools
            && $request['tool_choice'] === 'auto');
    }

    public function test_error_de_conexion_genera_excepcion_amigable_sin_datos_sensibles(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        try {
            app(LlmClient::class)->chat([
                ['role' => 'user', 'content' => 'clave-secreta-no-debe-filtrarse'],
            ]);
            $this->fail('Se esperaba una LlmException');
        } catch (LlmException $e) {
            $this->assertStringContainsString('No se pudo conectar', $e->getMessage());
            $this->assertStringNotContainsString('clave-secreta-no-debe-filtrarse', $e->getMessage());
        }
    }

    public function test_error_http_500_genera_excepcion(): void
    {
        Http::fake([
            self::BASE_URL . '/chat/completions' => Http::response('error interno', 500),
        ]);

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('HTTP 500');

        app(LlmClient::class)->chat([['role' => 'user', 'content' => 'hola']]);
    }

    public function test_error_http_401_genera_excepcion(): void
    {
        Http::fake([
            self::BASE_URL . '/chat/completions' => Http::response(['error' => 'unauthorized'], 401),
        ]);

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('HTTP 401');

        app(LlmClient::class)->chat([['role' => 'user', 'content' => 'hola']]);
    }

    public function test_respuesta_no_json_genera_excepcion(): void
    {
        Http::fake([
            self::BASE_URL . '/chat/completions' => Http::response('<html>proxy</html>', 200),
        ]);

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('inválida');

        app(LlmClient::class)->chat([['role' => 'user', 'content' => 'hola']]);
    }

    public function test_respuesta_sin_choices_genera_excepcion(): void
    {
        Http::fake([
            self::BASE_URL . '/chat/completions' => Http::response(['foo' => 'bar'], 200),
        ]);

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('inválida');

        app(LlmClient::class)->chat([['role' => 'user', 'content' => 'hola']]);
    }

    public function test_tool_calls_malformados_generan_excepcion(): void
    {
        Http::fake([
            self::BASE_URL . '/chat/completions' => Http::response([
                'choices' => [
                    ['message' => [
                        'role' => 'assistant',
                        'content' => null,
                        // Le falta 'id' y 'type': el backend no debe procesarlo.
                        'tool_calls' => [['function' => ['name' => 'buscar_producto']]],
                    ]],
                ],
            ]),
        ]);

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('inválida');

        app(LlmClient::class)->chat([['role' => 'user', 'content' => 'hola']]);
    }

    public function test_tool_calls_validos_se_devuelven(): void
    {
        Http::fake([
            self::BASE_URL . '/chat/completions' => Http::response([
                'choices' => [
                    ['message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_1',
                            'type' => 'function',
                            'function' => ['name' => 'buscar_producto', 'arguments' => '{"consulta":"cemento"}'],
                        ]],
                    ]],
                ],
            ]),
        ]);

        $message = app(LlmClient::class)->chat([['role' => 'user', 'content' => 'hola']]);

        $this->assertNull($message['content']);
        $this->assertSame('buscar_producto', $message['tool_calls'][0]['function']['name']);
        $this->assertSame('{"consulta":"cemento"}', $message['tool_calls'][0]['function']['arguments']);
    }

    public function test_ping_devuelve_true_cuando_el_servidor_responde(): void
    {
        Http::fake([
            self::BASE_URL . '/models' => Http::response(['data' => [['id' => 'test-model']]]),
        ]);

        $this->assertTrue(app(LlmClient::class)->ping());
    }

    public function test_ping_devuelve_false_en_error_http(): void
    {
        Http::fake([
            self::BASE_URL . '/models' => Http::response('caído', 503),
        ]);

        $this->assertFalse(app(LlmClient::class)->ping());
    }

    public function test_ping_devuelve_false_si_no_hay_conexion(): void
    {
        Http::fake(fn () => throw new ConnectionException('sin red'));

        $this->assertFalse(app(LlmClient::class)->ping());
    }

    public function test_is_enabled_reflecte_la_configuracion(): void
    {
        config(['agent.enabled' => false]);
        $this->assertFalse(app(LlmClient::class)->isEnabled());

        config(['agent.enabled' => true]);
        $this->assertTrue(app(LlmClient::class)->isEnabled());
    }

    public function test_las_excepciones_no_exponen_la_api_key(): void
    {
        Http::fake(fn () => throw new ConnectionException('Bearer super-secret-key'));

        try {
            app(LlmClient::class)->chat([['role' => 'user', 'content' => 'hola']]);
            $this->fail('Se esperaba una LlmException');
        } catch (LlmException $e) {
            $this->assertStringNotContainsString('super-secret-key', $e->getMessage());
        }
    }
}

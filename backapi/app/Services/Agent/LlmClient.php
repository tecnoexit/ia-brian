<?php

namespace App\Services\Agent;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente HTTP configurable para un LLM con API compatible OpenAI
 * (llama.cpp server en /v1).
 *
 * Responsabilidades (FASE 2):
 *  - Enviar chat completions con mensajes y, opcionalmente, tools.
 *  - Manejar errores HTTP, timeout y sin conexión.
 *  - Validar la estructura de la respuesta antes de devolverla.
 *  - Registrar errores sin exponer datos sensibles (prompts, contenido
 *    de la conversación o la API key).
 *  - Controlar la disponibilidad del servidor (ping).
 *
 * El orquestador (FASE 3) decide el bucle de tool-calling; este cliente
 * solo ejecuta una llamada y devuelve el mensaje del asistente.
 */
class LlmClient
{
    /**
     * Ejecuta una petición de chat.
     *
     * @param  array  $messages  Mensajes OpenAI-compatible (role/content).
     * @param  array  $tools     Definiciones de herramientas (OpenAI tools).
     * @return array             message del assistant: role, content?, tool_calls?
     *
     * @throws LlmException Ante cualquier fallo (conexión, HTTP, respuesta inválida).
     */
    public function chat(array $messages, array $tools = []): array
    {
        $payload = [
            'model'      => (string) config('agent.llm.model'),
            'messages'   => $messages,
            'max_tokens' => (int) config('agent.llm.max_tokens', 1000),
            'stream'     => false,
        ];

        if ($tools !== []) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        $startedAt = microtime(true);

        try {
            $response = Http::withHeaders($this->headers())
                ->timeout((int) config('agent.llm.timeout', 120))
                ->post($this->endpoint('/chat/completions'), $payload);
        } catch (ConnectionException $e) {
            // Timeout o sin conexión: nunca logueamos el prompt ni la excepción
            // completa (puede contener la URL con credenciales).
            Log::error('LLM: sin conexión con el servidor', [
                'endpoint'  => $this->baseUrl(),
                'duration_ms' => (int) ((microtime(true) - $startedAt) * 1000),
                'error'     => class_basename($e),
            ]);

            throw LlmException::connection();
        }

        if (! $response->successful()) {
            Log::error('LLM: respuesta HTTP fallida', [
                'endpoint'  => $this->baseUrl(),
                'status'    => $response->status(),
                'duration_ms' => (int) ((microtime(true) - $startedAt) * 1000),
            ]);

            throw LlmException::http($response->status());
        }

        $data = $response->json();
        $message = is_array($data) ? ($data['choices'][0]['message'] ?? null) : null;

        if (! is_array($message) || ! isset($message['role']) || ! is_string($message['role'])) {
            Log::error('LLM: respuesta con estructura inválida', [
                'endpoint' => $this->baseUrl(),
                'status'   => $response->status(),
                'keys'     => is_array($data) ? array_keys($data) : ['no-json'],
            ]);

            throw LlmException::invalidResponse();
        }

        // content debe ser string o null (llama.cpp puede devolver null con tool_calls).
        if (array_key_exists('content', $message) && $message['content'] !== null
            && ! is_string($message['content'])) {
            throw LlmException::invalidResponse();
        }

        if (array_key_exists('tool_calls', $message) && ! $this->validToolCalls($message['tool_calls'])) {
            Log::error('LLM: tool_calls malformados', [
                'endpoint' => $this->baseUrl(),
            ]);

            throw LlmException::invalidResponse();
        }

        return $message;
    }

    /**
     * Control de disponibilidad del servidor LLM (GET /models).
     * Devuelve true si responde con HTTP 2xx dentro del tiempo acotado.
     */
    public function ping(): bool
    {
        try {
            return Http::withHeaders($this->headers())
                ->timeout(min((int) config('agent.llm.timeout', 120), 5))
                ->get($this->endpoint('/models'))
                ->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /** El agente está habilitado por configuración (AGENT_ENABLED). */
    public function isEnabled(): bool
    {
        return (bool) config('agent.enabled', false);
    }

    /**
     * Valida la estructura OpenAI de tool_calls.
     * Cada elemento: {id: string, type: "function", function: {name: string, arguments: string}}.
     */
    private function validToolCalls($toolCalls): bool
    {
        if (! is_array($toolCalls) || $toolCalls === []) {
            return false;
        }

        foreach ($toolCalls as $call) {
            if (! is_array($call)
                || ! isset($call['id'], $call['type'], $call['function'])
                || ! is_string($call['id'])
                || $call['type'] !== 'function'
                || ! is_array($call['function'])
                || ! isset($call['function']['name'], $call['function']['arguments'])
                || ! is_string($call['function']['name'])
                || ! is_string($call['function']['arguments'])) {
                return false;
            }
        }

        return true;
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('agent.llm.base_url'), '/');
    }

    private function endpoint(string $path): string
    {
        return $this->baseUrl() . $path;
    }

    private function headers(): array
    {
        return [
            'Authorization' => 'Bearer ' . (string) config('agent.llm.api_key', 'local'),
            'Accept'        => 'application/json',
        ];
    }
}

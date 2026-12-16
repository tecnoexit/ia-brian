<?php

namespace App\Services\Agent;

use App\Models\AgentActionLog;
use App\Services\Agent\Tools\AnalizarPedido;
use App\Services\Agent\Tools\BuscarCliente;
use App\Services\Agent\Tools\BuscarProducto;
use App\Services\Agent\Tools\BuscarProductos;
use App\Services\Agent\Tools\CalcularVenta;
use App\Services\Agent\Tools\ConsultarBorrador;
use App\Services\Agent\Tools\ConsultarPrecio;
use App\Services\Agent\Tools\ConsultarStock;
use App\Services\Agent\Tools\CrearPresupuesto;
use App\Services\Agent\Tools\PrepararBorrador;
use App\Services\Agent\Tools\Tool;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Registro de herramientas: LISTA BLANCA estricta del agente.
 *
 * - Sólo se pueden invocar herramientas registradas acá (nada de SQL,
 *   archivos, comandos ni métodos arbitrarios).
 * - Los argumentos SIEMPRE se validan con reglas Laravel antes de
 *   ejecutar (nunca se confía en lo que el LLM envía).
 * - Toda ejecución, denegación o error queda auditada en agent_action_logs.
 * - Los resultados se acotan antes de devolverlos al modelo.
 */
class ToolRegistry
{
    /** @var array<string, Tool> */
    private array $tools = [];

    /**
     * @param  Tool  ...$tools  Lista blanca exhaustiva. Agregar aquí = exponer al LLM.
     */
    public function __construct(Tool ...$tools)
    {
        foreach ($tools as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    /**
     * Binding explícito de la whitelist (evita registro automático de
     * cualquier clase que implemente Tool).
     *
     * @return self
     */
    public static function make(): self
    {
        return new self(
            app(BuscarCliente::class),
            app(BuscarProducto::class),
            app(BuscarProductos::class),
            app(AnalizarPedido::class),
            app(ConsultarPrecio::class),
            app(ConsultarStock::class),
            app(CalcularVenta::class),
            app(PrepararBorrador::class),
            app(ConsultarBorrador::class),
            app(CrearPresupuesto::class),
        );
    }

    /** @return string[] Nombres de herramientas permitidas. */
    public function names(): array
    {
        return array_keys($this->tools);
    }

    /**
     * Definiciones OpenAI (tools) para enviar al LLM.
     */
    public function definitions(): array
    {
        $definitions = [];

        foreach ($this->tools as $tool) {
            $definitions[] = [
                'type'        => 'function',
                'function'    => [
                    'name'        => $tool->name(),
                    'description' => $tool->description(),
                    'parameters'  => $tool->parameters(),
                ],
            ];
        }

        return $definitions;
    }

    /**
     * Ejecuta una herramienta invocada por el LLM con validación total
     * del servidor. Nunca lanza: devuelve un resultado array (ok o error)
     * para que el orquestador se lo devuelva al modelo como tool result.
     *
     * @param  string  $name         Nombre reportado por el LLM.
     * @param  string  $argsJson     Argumentos como string JSON (formato OpenAI).
     * @param  ToolContext  $context Usuario autenticado + conversación.
     * @return array                 ['ok' => bool, ...] listo para json_encode.
     */
    public function execute(string $name, string $argsJson, ToolContext $context): array
    {
        // 1. Whitelist: cualquier nombre fuera de la lista → denegado + log.
        $tool = $this->tools[$name] ?? null;
        if ($tool === null) {
            $this->audit($name, $this->safeArgs($argsJson), 'denied', $context);

            return [
                'ok'    => false,
                'error' => "Herramienta no permitida: {$name}. "
                    . 'Sólo puedes usar las herramientas disponibles.',
            ];
        }

        // 2. Decodificar argumentos.
        $args = json_decode($argsJson ?: '[]', true);
        if (! is_array($args)) {
            $this->audit($name, ['_malformed_json' => true], 'error', $context);

            return ['ok' => false, 'error' => 'Argumentos inválidos: no es JSON válido.'];
        }

        // 3. Validación Laravel de todos los argumentos.
        $validator = Validator::make($args, $tool->rules());
        if ($validator->fails()) {
            $this->audit($name, $this->truncate($args), 'denied', $context);

            return [
                'ok'    => false,
                'error' => 'Argumentos inválidos: '
                    . implode(' | ', $validator->errors()->all()),
            ];
        }

        // 4. Ejecución con captura de errores (nada de 500 al LLM).
        try {
            $result = $tool->execute($validator->validate(), $context);
            $this->audit($name, $this->truncate($args), 'ok', $context, $result);

            return $this->truncate($result);
        } catch (Throwable $e) {
            Log::error('Agente: error en herramienta', [
                'tool'  => $name,
                'error' => class_basename($e),
            ]);
            $this->audit($name, $this->truncate($args), 'error', $context);

            return [
                'ok'    => false,
                'error' => "Error al ejecutar {$name}. Informá al usuario y no inventes datos.",
            ];
        }
    }

    /**
     * Auditoría de la acción (sin prompts ni datos sensibles).
     * Si el resultado referencia un borrador/factura, queda enlazado.
     */
    private function audit(string $action, array $args, string $status, ToolContext $context, ?array $result = null): void
    {
        try {
            AgentActionLog::create([
                'user_id'         => $context->user->id,
                'conversation_id' => $context->conversationId,
                'action'          => $action,
                'args'            => $args,
                'status'          => $status,
                'draft_id'        => $result['draft_id'] ?? null,
                'invoice_id'      => $result['invoice_id'] ?? null,
                'quote_id'        => $result['quote_id'] ?? null,
            ]);
        } catch (Throwable $e) {
            // La auditoría nunca debe tumbar la ejecución.
            Log::error('Agente: fallo al auditar acción', ['error' => class_basename($e)]);
        }
    }

    /**
     * JSON de argumentos robusto para auditoría (si es inválido, marca el hecho).
     */
    private function safeArgs(string $argsJson): array
    {
        $args = json_decode($argsJson ?: '[]', true);

        return is_array($args) ? $this->truncate($args) : ['_malformed_json' => true];
    }

    /**
     * Acota estructuras para no meter basura gigante en logs/LLM:
     * máximo 20 claves, strings de hasta 500 chars, listas de 50 ítems.
     */
    private function truncate($value, int $depth = 0): array|string|float|int|bool|null
    {
        if ($depth > 4) {
            return is_scalar($value) ? $value : '…';
        }

        if (is_array($value)) {
            $count = 0;
            $out = [];
            foreach ($value as $k => $v) {
                if ($count++ >= 50) {
                    $out['…'] = 'truncado';
                    break;
                }
                $out[$k] = $this->truncate($v, $depth + 1);
            }

            return $out;
        }

        if (is_string($value)) {
            return mb_strlen($value) > 500 ? mb_substr($value, 0, 500) . '…' : $value;
        }

        return $value;
    }
}

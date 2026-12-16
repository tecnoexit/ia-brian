<?php

namespace App\Services\Agent\Tools;

use App\Services\Agent\ToolContext;

/**
 * Contrato de las herramientas (tools) permitidas para el agente IA.
 *
 * LISTA BLANCA EXHAUSTIVA: el LLM sólo puede invocar herramientas
 * registradas en ToolRegistry que implementen esta interfaz. No existe
 * (ni existirá) acceso a SQL, archivos, comandos ni métodos arbitrarios.
 */
interface Tool
{
    /**
     * Nombre único expuesto al LLM (snake_case, en español).
     */
    public function name(): string;

    /**
     * Descripción para el modelo (qué hace, cuándo usarla).
     */
    public function description(): string;

    /**
     * Esquema JSON de argumentos (OpenAI function parameters).
     */
    public function parameters(): array;

    /**
     * Reglas de validación Laravel para los argumentos. Se validan en el
     * servidor SIEMPRE, antes de ejecutar (nunca se confía en el LLM).
     *
     * @return array<string, string>
     */
    public function rules(): array;

    /**
     * Ejecuta la herramienta con los argumentos ya validados.
     *
     * @param  array  $args    Argumentos validados.
     * @return array           Resultado serializable (se acota antes de devolverlo).
     *
     * @throws \Throwable Ante errores internos (el registry lo captura y loguea).
     */
    public function execute(array $args, ToolContext $context): array;
}

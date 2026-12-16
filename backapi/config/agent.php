<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Agente IA conversacional
    |--------------------------------------------------------------------------
    | FASE 2 — Integración con llama.cpp (API compatible OpenAI).
    | El agente arranca deshabilitado: sin AGENT_ENABLED=true no se expone
    | ninguna ruta ni se llama al LLM.
    */

    'enabled' => (bool) env('AGENT_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | LLM local (llama.cpp server)
    |--------------------------------------------------------------------------
    | base_url incluye el prefijo /v1. El cliente agrega /chat/completions
    | y /models. Nunca exponer este servidor a Internet.
    */

    'llm' => [
        'base_url'   => env('LLM_BASE_URL', 'http://127.0.0.1:8080/v1'),
        'model'      => env('LLM_MODEL', 'local-model'),
        'api_key'    => env('LLM_API_KEY', 'local'),
        'timeout'    => (int) env('LLM_TIMEOUT', 120),
        'max_tokens' => (int) env('LLM_MAX_TOKENS', 1000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Límites del orquestador
    |--------------------------------------------------------------------------
    | max_tool_rounds: iteraciones máximas de tool-calling por mensaje.
    | roles: roles con acceso al asistente (separados por coma).
    | draft_ttl_hours: validez de los borradores antes de expirar.
    */

    'max_tool_rounds'  => (int) env('AGENT_MAX_TOOL_ROUNDS', 5),
    'roles'            => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('AGENT_ROLES', 'admin,vendedor'))
    ))),
    'draft_ttl_hours'  => (int) env('AGENT_DRAFT_TTL_HOURS', 24),

];

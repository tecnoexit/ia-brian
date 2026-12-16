<?php

namespace App\Services\Agent;

use RuntimeException;

/**
 * Error controlado de la capa LLM.
 *
 * El mensaje NUNCA incluye prompts, contenido de la conversación, tokens
 * ni datos de negocio: solo estados/diagnóstico aptos para mostrar al
 * usuario y registrar en logs.
 */
class LlmException extends RuntimeException
{
    /** Sin conexión, DNS o timeout hacia el servidor local. */
    public static function connection(): static
    {
        return new static(
            'No se pudo conectar con el servidor de IA local. Verificá que esté en ejecución y disponible.',
            0
        );
    }

    /** Respuesta HTTP 4xx/5xx del servidor LLM. */
    public static function http(int $status): static
    {
        $message = $status >= 500
            ? "El servidor de IA respondió con un error interno (HTTP {$status})."
            : "El servidor de IA rechazó la solicitud (HTTP {$status}).";

        return new static($message, $status);
    }

    /** 200 pero con estructura inválida o tool_calls malformados. */
    public static function invalidResponse(): static
    {
        return new static('El servidor de IA devolvió una respuesta inválida o incompleta.');
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FASE 3 — Mensajes de las conversaciones del agente.
 * role: user | assistant | tool
 *  - user/assistant: texto conversacional (se reenvía al LLM como contexto).
 *  - tool: resultado de una herramienta ejecutada (se persiste para
 *    auditoría e historial de la UI; no se reenvía en turnos posteriores).
 * draft_id: se completa en FASE 4 (borrador preparado por el agente).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')
                ->constrained('agent_conversations')
                ->cascadeOnDelete();
            $table->string('role', 20);
            $table->longText('content')->nullable();
            $table->string('tool_name')->nullable();
            $table->json('tool_result')->nullable();
            $table->unsignedBigInteger('draft_id')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'id']);
            $table->index('draft_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_messages');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FASE 3 — Auditoría de acciones del agente (herramientas ejecutadas,
 * intentos denegados y, en FASE 5, confirmaciones de borradores).
 * No contiene prompts ni respuestas del LLM: solo acción, argumentos
 * acotados y resultado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_action_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')
                ->nullable()
                ->constrained('agent_conversations')
                ->nullOnDelete();
            $table->string('action', 100);
            $table->json('args')->nullable();
            $table->string('status', 20); // ok | error | denied
            $table->unsignedBigInteger('draft_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
            $table->index('draft_id');
            $table->index('invoice_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_action_logs');
    }
};

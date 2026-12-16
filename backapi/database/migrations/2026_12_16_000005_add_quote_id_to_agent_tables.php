<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FASE 9 — Presupuestos creados por el agente IA desde pedidos informales.
 *
 * Se agrega `quote_id` (nullable) a los mensajes del agente (para mostrar
 * la tarjeta del presupuesto en el chat y el historial) y a la auditoría
 * (para enlazar la acción `crear_presupuesto` con el presupuesto creado).
 * Columna simple nullable + índice (sin FK a nivel DDL) para compatibilidad
 * total SQLite/MariaDB en migraciones incrementales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_messages', function (Blueprint $table) {
            $table->unsignedBigInteger('quote_id')->nullable()->index();
        });

        Schema::table('agent_action_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('quote_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('agent_messages', function (Blueprint $table) {
            $table->dropColumn('quote_id');
        });

        Schema::table('agent_action_logs', function (Blueprint $table) {
            $table->dropColumn('quote_id');
        });
    }
};

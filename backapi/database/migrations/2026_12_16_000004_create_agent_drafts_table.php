<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FASE 4 — Borradores de venta preparados por el agente IA.
 *
 * Tablas DEDICADAS (decisión D4 aprobada): no se reutiliza `quotes`
 * (que son registros comerciales visibles en los listados) ni se
 * duplican datos de `invoices`: el borrador es un snapshot temporal
 * que sólo se materializa como factura al confirmar el usuario.
 *
 * Flujo de estado:
 *   pending → confirming → confirmed   (confirmación exitosa)
 *   pending → expired                  (TTL vencido)
 *   confirming → pending               (rollback por error)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')
                ->nullable()
                ->constrained('agent_conversations')
                ->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            // Snapshot del cliente (misma filosofía que invoices/quotes).
            $table->string('client_name');
            $table->string('client_type')->default('regular');
            $table->string('payment_method')->default('efectivo');
            $table->decimal('tax_rate', 8, 2)->default(0);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->string('status', 20)->default('pending');
            $table->timestamp('expires_at')->nullable();
            // Doble confirmación imposible: índice único garantiza
            // una sola factura por borrador.
            $table->foreignId('confirmed_invoice_id')
                ->nullable()
                ->unique()
                ->constrained('invoices')
                ->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index('expires_at');
        });

        Schema::create('agent_draft_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('draft_id')
                ->constrained('agent_drafts')
                ->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            // Snapshot del producto (igual que invoice_items).
            $table->string('product_name');
            $table->string('product_code')->nullable();
            $table->integer('quantity')->default(1);
            $table->decimal('base_unit_price', 15, 2);
            $table->decimal('price_adjust_percent', 8, 2)->default(0);
            $table->decimal('unit_price', 15, 2);
            $table->decimal('total_price', 15, 2);
            $table->timestamps();

            $table->index('draft_id');
            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_draft_items');
        Schema::dropIfExists('agent_drafts');
    }
};

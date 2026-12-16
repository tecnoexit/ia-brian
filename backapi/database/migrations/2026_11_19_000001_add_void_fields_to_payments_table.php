<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anulación de pagos a cuenta con motivo obligatorio.
 *   void_status: 'vigente' | 'anulada'
 * Un pago 'anulado' deja de computar en el saldo de la cuenta corriente
 * y en los ajustes de comisión, pero conserva su historial.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('void_status')->default('vigente')->after('notes');
            $table->text('void_reason')->nullable()->after('void_status');
            $table->foreignId('voided_by')->nullable()->after('void_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable()->after('voided_by');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['voided_by']);
            $table->dropColumn([
                'void_status',
                'void_reason',
                'voided_by',
                'voided_at',
            ]);
        });
    }
};

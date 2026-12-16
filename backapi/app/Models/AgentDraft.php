<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Borrador de venta del agente IA (FASE 4).
 *
 * NUNCA es una factura: sólo se materializa en `invoices` cuando el
 * usuario ejecuta la confirmación explícita (FASE 5) y el backend
 * revalida precios/cliente/stock.
 *
 * Estados: pending | confirming | confirmed | expired | cancelled
 */
class AgentDraft extends Model
{
    /** Borrador preparado, esperando revisión/confirmación del usuario. */
    public const STATUS_PENDING = 'pending';

    /** En medio de la transacción de confirmación (anti doble-click). */
    public const STATUS_CONFIRMING = 'confirming';

    /** Confirmado: enlaza confirmed_invoice_id con la factura creada. */
    public const STATUS_CONFIRMED = 'confirmed';

    /** Vencido por TTL. */
    public const STATUS_EXPIRED = 'expired';

    /** Cancelado por el usuario. */
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'user_id',
        'conversation_id',
        'client_id',
        'client_name',
        'client_type',
        'payment_method',
        'tax_rate',
        'subtotal',
        'tax_amount',
        'total',
        'status',
        'expires_at',
        'confirmed_invoice_id',
        'confirmed_at',
    ];

    protected $casts = [
        'tax_rate'     => 'float',
        'subtotal'     => 'float',
        'tax_amount'   => 'float',
        'total'        => 'float',
        'expires_at'   => 'datetime',
        'confirmed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AgentConversation::class, 'conversation_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(AgentDraftItem::class, 'draft_id')->orderBy('id');
    }

    public function confirmedInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'confirmed_invoice_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isExpired(): bool
    {
        return $this->status === self::STATUS_EXPIRED
            || ($this->expires_at !== null && $this->expires_at->isPast() && $this->status !== self::STATUS_CONFIRMED);
    }

    /**
     * Expiración perezosa: si venció, lo marca y devuelve true.
     * Así un borrador viejo reporta `expired` sin comando programado.
     */
    public function expireIfDue(): bool
    {
        if ($this->status === self::STATUS_PENDING
            && $this->expires_at !== null
            && $this->expires_at->isPast()) {
            $this->update(['status' => self::STATUS_EXPIRED]);

            return true;
        }

        return $this->status === self::STATUS_EXPIRED;
    }

    /** Marca los campos de confirmación (usado por FASE 5). */
    public function markConfirmed(int $invoiceId): void
    {
        $this->update([
            'status'                => self::STATUS_CONFIRMED,
            'confirmed_invoice_id'  => $invoiceId,
            'confirmed_at'          => now(),
        ]);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ítem de un borrador del agente. Snapshot idéntico en estructura a
 * invoice_items (base + ajuste + unit_price + total_price).
 */
class AgentDraftItem extends Model
{
    protected $fillable = [
        'draft_id',
        'product_id',
        'product_name',
        'product_code',
        'quantity',
        'base_unit_price',
        'price_adjust_percent',
        'unit_price',
        'total_price',
    ];

    protected $casts = [
        'quantity'             => 'integer',
        'base_unit_price'      => 'float',
        'price_adjust_percent' => 'float',
        'unit_price'           => 'float',
        'total_price'          => 'float',
    ];

    public function draft(): BelongsTo
    {
        return $this->belongsTo(AgentDraft::class, 'draft_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

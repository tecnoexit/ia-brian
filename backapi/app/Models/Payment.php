<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'seller_id',
        'amount',
        'commission_adjustment',
        'method',
        'reference',
        'notes',
        'paid_at',
        'created_by',
        'void_status',
        'void_reason',
        'voided_by',
        'voided_at',
    ];

    protected $casts = [
        'amount'  => 'decimal:2',
        'commission_adjustment' => 'decimal:2',
        'paid_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function voidedBy()
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /**
     * Pagos que computan en el saldo (no anulados).
     */
    public function scopeVigentes($query)
    {
        return $query->where('void_status', '!=', 'anulada');
    }
}

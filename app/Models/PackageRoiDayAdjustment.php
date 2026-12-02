<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PackageRoiDayAdjustment extends Model
{
    protected $fillable = [
        'package_purchase_id',
        'member_id',
        'business_date',
        'base_amount',
        'adjustment_amount',
        'effective_total',
        'reference',
        'idempotency_key',
        'basis',
        'status',
        'credited_wallet',
        'actor',
        'reason',
    ];

    protected $casts = [
        'business_date' => 'date',
        'base_amount' => 'decimal:4',
        'adjustment_amount' => 'decimal:4',
        'effective_total' => 'decimal:4',
    ];

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(PackagePurchase::class, 'package_purchase_id');
    }
}

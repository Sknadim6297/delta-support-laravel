<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PackageRoiEntitlementCorrection extends Model
{
    protected $fillable = [
        'package_purchase_id',
        'member_id',
        'package_code',
        'roi_daily',
        'roi_days',
        'total_return_cap',
        'final_day_amount',
        'rounding_policy',
        'display_daily',
        'display_monthly',
        'basis',
        'idempotency_key',
        'actor',
        'reason',
        'effective_from',
        'preserve_uncapped',
    ];

    protected $casts = [
        'roi_daily' => 'decimal:4',
        'roi_days' => 'integer',
        'total_return_cap' => 'decimal:4',
        'final_day_amount' => 'decimal:4',
        'display_daily' => 'decimal:4',
        'display_monthly' => 'decimal:4',
        'effective_from' => 'date',
        'preserve_uncapped' => 'boolean',
    ];

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(PackagePurchase::class, 'package_purchase_id');
    }
}

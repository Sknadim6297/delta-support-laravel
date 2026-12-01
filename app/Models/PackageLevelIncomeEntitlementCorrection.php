<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PackageLevelIncomeEntitlementCorrection extends Model
{
    protected $fillable = [
        'package_purchase_id',
        'member_id',
        'package_code',
        'commission_pool',
        'commission_days',
        'original_term_commission_base',
        'original_term_commission_days',
        'original_plan_version_id',
        'idempotency_key',
        'actor',
        'reason',
    ];

    protected $casts = [
        'commission_pool' => 'decimal:4',
        'commission_days' => 'integer',
        'original_term_commission_days' => 'integer',
        'original_plan_version_id' => 'integer',
    ];

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(PackagePurchase::class, 'package_purchase_id');
    }
}

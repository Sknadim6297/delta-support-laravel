<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PackagePurchasePackageIdCorrection extends Model
{
    protected $fillable = [
        'package_purchase_id',
        'member_id',
        'package_code',
        'from_package_id',
        'from_package_code',
        'to_package_id',
        'to_package_code',
        'purchase_type_preserved',
        'idempotency_key',
        'actor',
        'reason',
        'dependency_snapshot',
    ];

    protected $casts = [
        'dependency_snapshot' => 'array',
    ];

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(PackagePurchase::class, 'package_purchase_id');
    }
}

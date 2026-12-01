<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WalletConsolidation extends Model
{
    protected $fillable = [
        'member_id',
        'working_before',
        'roi_before',
        'unified_after',
        'activation_amount',
        'actor',
    ];

    protected $casts = [
        'working_before' => 'decimal:4',
        'roi_before' => 'decimal:4',
        'unified_after' => 'decimal:4',
        'activation_amount' => 'decimal:4',
    ];
}

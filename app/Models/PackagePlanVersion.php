<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PackagePlanVersion extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_SUPERSEDED = 'superseded';

    protected $fillable = [
        'package_id',
        'version_number',
        'status',
        'has_daily_roi',
        'roi_daily',
        'roi_days',
        'total_return_cap',
        'rounding_policy',
        'final_day_amount',
        'display_daily',
        'display_monthly',
        'wait_days',
        'roi_start_rule',
        'roi_end_rule',
        'commission_pool',
        'commission_days',
        'level_commission_eligible',
        'tour_eligible_after_days',
        'tour_nights',
        'tour_days',
        'tour_adults',
        'tour_children',
        'food_coupon_amount',
        'food_coupon_currency',
        'validity_unlimited',
        'validity_duration',
        'validity_unit',
        'tour_description',
        'label',
        'change_note',
        'accrual_authority',
        'published_at',
        'created_by',
        'published_by',
    ];

    protected $casts = [
        'has_daily_roi' => 'boolean',
        'roi_daily' => 'decimal:4',
        'roi_days' => 'integer',
        'total_return_cap' => 'decimal:4',
        'final_day_amount' => 'decimal:4',
        'display_daily' => 'decimal:4',
        'display_monthly' => 'decimal:4',
        'wait_days' => 'integer',
        'commission_pool' => 'decimal:4',
        'commission_days' => 'integer',
        'level_commission_eligible' => 'boolean',
        'tour_eligible_after_days' => 'integer',
        'tour_nights' => 'integer',
        'tour_days' => 'integer',
        'tour_adults' => 'integer',
        'tour_children' => 'integer',
        'food_coupon_amount' => 'decimal:4',
        'validity_unlimited' => 'boolean',
        'validity_duration' => 'integer',
        'accrual_authority' => 'boolean',
        'published_at' => 'datetime',
        'version_number' => 'integer',
    ];

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function audits(): HasMany
    {
        return $this->hasMany(PackagePlanAudit::class);
    }

    public function totalRoi(): ?string
    {
        if (! $this->has_daily_roi || $this->roi_daily === null || $this->roi_days === null || $this->roi_days < 1) {
            return null;
        }

        if ($this->total_return_cap !== null && $this->total_return_cap !== '') {
            return bcadd((string) $this->total_return_cap, '0', 4);
        }

        return bcmul(bcadd((string) $this->roi_daily, '0', 4), (string) $this->roi_days, 4);
    }

    /**
     * @return array{
     *   roi_daily: string,
     *   roi_days: int,
     *   commission_pool: ?string,
     *   commission_days: ?int,
     *   total_return_cap: ?string,
     *   rounding_policy: ?string,
     *   final_day_amount: ?string,
     *   display_daily: ?string,
     *   display_monthly: ?string
     * }|null
     */
    public function asIncomeDefinition(): ?array
    {
        $hasRoi = $this->has_daily_roi
            && $this->roi_daily !== null
            && $this->roi_days !== null
            && (int) $this->roi_days >= 1;
        $hasCommission = $this->level_commission_eligible
            && $this->commission_pool !== null
            && $this->commission_days !== null
            && (int) $this->commission_days > 0;

        if (! $hasRoi && ! $hasCommission) {
            return null;
        }

        return [
            'roi_daily' => $hasRoi ? bcadd((string) $this->roi_daily, '0', 4) : null,
            'roi_days' => $hasRoi ? (int) $this->roi_days : null,
            'commission_pool' => $hasCommission ? bcadd((string) $this->commission_pool, '0', 4) : (
                $this->commission_pool === null ? null : bcadd((string) $this->commission_pool, '0', 4)
            ),
            'commission_days' => $hasCommission ? (int) $this->commission_days : (
                $this->commission_days === null ? null : (int) $this->commission_days
            ),
            'total_return_cap' => $hasRoi && $this->total_return_cap !== null
                ? bcadd((string) $this->total_return_cap, '0', 4)
                : null,
            'rounding_policy' => $hasRoi ? $this->rounding_policy : null,
            'final_day_amount' => $hasRoi && $this->final_day_amount !== null
                ? bcadd((string) $this->final_day_amount, '0', 4)
                : null,
            'display_daily' => $hasRoi && $this->display_daily !== null
                ? bcadd((string) $this->display_daily, '0', 4)
                : null,
            'display_monthly' => $hasRoi && $this->display_monthly !== null
                ? bcadd((string) $this->display_monthly, '0', 4)
                : null,
            'commission_only' => ! $hasRoi && $hasCommission,
        ];
    }
}

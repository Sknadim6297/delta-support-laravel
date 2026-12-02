<?php

namespace App\Models;

use App\Models\User;
use App\Support\PackagePurchaseIdentity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PackagePurchase extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const METHOD_CASH = 'cash';

    public const METHOD_BANK = 'bank_transfer';

    public const METHOD_USDT = 'usdt';

    public const METHOD_WORKING_WALLET = 'working_wallet';

    public const FUNDING_EXTERNAL = 'external';

    public const FUNDING_WORKING_WALLET = 'working_wallet';

    public const PAYMENT_METHODS = [
        self::METHOD_CASH => 'Cash',
        self::METHOD_BANK => 'Bank Transfer',
        self::METHOD_USDT => 'USDT',
        self::METHOD_WORKING_WALLET => 'Working Wallet',
    ];

    public function paymentMethodLabel(): ?string
    {
        if (! filled($this->payment_method)) {
            return null;
        }

        return self::PAYMENT_METHODS[$this->payment_method] ?? (string) $this->payment_method;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::PENDING => 'Pending Verification',
            self::APPROVED => 'Active',
            self::REJECTED => 'Rejected',
            default => ucfirst((string) $this->status),
        };
    }

    public function paymentStatusLabel(): string
    {
        return match ($this->status) {
            self::APPROVED => 'Approved',
            self::REJECTED => 'Rejected',
            default => 'Pending',
        };
    }

    public function activationLabel(): string
    {
        return $this->status === self::APPROVED ? 'Active' : 'Not active';
    }

    public function statusTone(): string
    {
        return match ($this->status) {
            self::APPROVED => 'success',
            self::REJECTED => 'danger',
            default => 'warning',
        };
    }

    /**
     * Compact label for admin member lists: code, amount, and package name.
     */
    public function directoryLabel(): string
    {
        $code = trim((string) $this->package_code);
        $name = trim((string) $this->package_name);
        $amount = bcadd((string) ($this->price_usd ?? '0'), '0', 4);
        $amount = rtrim(rtrim($amount, '0'), '.');
        if ($amount === '') {
            $amount = '0';
        }
        $denom = trim((string) ($this->denomination ?: 'USDT'));
        $price = $amount.' '.$denom;

        if ($code !== '' && $name !== '') {
            return $code.' · '.$price.' — '.$name;
        }
        if ($code !== '') {
            return $code.' · '.$price;
        }
        if ($name !== '') {
            return $price.' — '.$name;
        }

        return $price;
    }

    protected $fillable = [
        'reference',
        'idempotency_key',
        'member_id',
        'package_id',
        'package_plan_version_id',
        'validity_unlimited',
        'validity_duration',
        'validity_unit',
        'package_code',
        'package_name',
        'package_type',
        'price_usd',
        'denomination',
        'tour_title',
        'tour_details',
        'duration',
        'benefits',
        'description',
        'full_description',
        'destinations',
        'inclusions',
        'exclusions',
        'currency_label',
        'network',
        'payment_reference',
        'payment_method',
        'funding_source',
        'funding_wallet',
        'status',
        'rejection_reason',
        'submitted_at',
        'reviewed_at',
        'reviewed_by',
    ];

    protected $casts = [
        'price_usd' => 'decimal:4',
        'validity_unlimited' => 'boolean',
        'validity_duration' => 'integer',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (PackagePurchase $purchase): void {
            if ($purchase->package_id === null || ! filled($purchase->package_code)) {
                return;
            }
            // Refuse future package_id/package_code drift. Audited remediations update via query builder.
            PackagePurchaseIdentity::assertPurchase($purchase);
        });
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PackagePlanVersion::class, 'package_plan_version_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id', 'member_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    public function incomeTerm(): HasOne
    {
        return $this->hasOne(PackageIncomeTerm::class);
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(PaymentDecision::class);
    }

    public function walletReservation(): HasOne
    {
        return $this->hasOne(PackagePurchaseReservation::class);
    }
}

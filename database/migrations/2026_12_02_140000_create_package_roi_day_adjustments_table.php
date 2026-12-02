<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audited one-time ROI day difference adjustments.
 * Does not replace package_roi_accruals rows (unique per purchase/date).
 * Short index names for MySQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('package_roi_day_adjustments')) {
            return;
        }

        Schema::create('package_roi_day_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('package_purchase_id');
            $table->string('member_id');
            $table->date('business_date');
            $table->decimal('base_amount', 20, 4);
            $table->decimal('adjustment_amount', 20, 4);
            $table->decimal('effective_total', 20, 4);
            $table->string('reference');
            $table->string('idempotency_key');
            $table->string('basis', 120);
            $table->string('status', 32);
            $table->string('credited_wallet', 20)->nullable();
            $table->string('actor', 120);
            $table->string('reason', 255);
            $table->timestamps();

            $table->unique('reference', 'proi_day_adj_reference_uidx');
            $table->unique('idempotency_key', 'proi_day_adj_idem_uidx');
            $table->unique(['package_purchase_id', 'business_date', 'basis'], 'proi_day_adj_purchase_date_basis_uidx');
            $table->foreign('package_purchase_id', 'proi_day_adj_purchase_fk')
                ->references('id')->on('package_purchases')->restrictOnDelete();
            $table->foreign('member_id', 'proi_day_adj_member_fk')
                ->references('member_id')->on('members')->restrictOnDelete();
            $table->index(['member_id', 'business_date'], 'proi_day_adj_member_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_roi_day_adjustments');
    }
};

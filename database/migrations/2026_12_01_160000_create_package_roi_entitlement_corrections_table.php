<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audited ROI entitlement overlays for the 20 historical missing-ROI purchases.
 * Does not rewrite immutable package_income_terms. Short index names for MySQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('package_roi_entitlement_corrections')) {
            return;
        }

        Schema::create('package_roi_entitlement_corrections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('package_purchase_id');
            $table->string('member_id');
            $table->string('package_code', 64);
            $table->decimal('roi_daily', 20, 4);
            $table->unsignedInteger('roi_days');
            $table->decimal('total_return_cap', 20, 4);
            $table->decimal('final_day_amount', 20, 4);
            $table->string('rounding_policy', 64);
            $table->decimal('display_daily', 20, 4)->nullable();
            $table->decimal('display_monthly', 20, 4)->nullable();
            $table->string('basis', 120);
            $table->string('idempotency_key');
            $table->string('actor', 120);
            $table->string('reason', 255);
            $table->timestamps();

            $table->unique('package_purchase_id', 'proi_ent_corr_purchase_uidx');
            $table->unique('idempotency_key', 'proi_ent_corr_idem_uidx');
            $table->foreign('package_purchase_id', 'proi_ent_corr_purchase_fk')
                ->references('id')->on('package_purchases')->restrictOnDelete();
            $table->foreign('member_id', 'proi_ent_corr_member_fk')
                ->references('member_id')->on('members')->restrictOnDelete();
            $table->index(['package_code', 'created_at'], 'proi_ent_corr_code_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_roi_entitlement_corrections');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prospective ROI overlays for purchase-scoped rate changes.
 * effective_from defers the overlay; preserve_uncapped keeps legacy null-cap behavior
 * without rewriting NOT NULL cap columns used by earlier missing-ROI overlays.
 * Does not rewrite historical accruals, terms, or wallets.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('package_roi_entitlement_corrections')) {
            return;
        }

        Schema::table('package_roi_entitlement_corrections', function (Blueprint $table): void {
            if (! Schema::hasColumn('package_roi_entitlement_corrections', 'effective_from')) {
                $table->date('effective_from')->nullable()->after('reason');
                $table->index('effective_from', 'proi_ent_corr_effective_idx');
            }
            if (! Schema::hasColumn('package_roi_entitlement_corrections', 'preserve_uncapped')) {
                $table->boolean('preserve_uncapped')->default(false)->after('effective_from');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('package_roi_entitlement_corrections')) {
            return;
        }

        Schema::table('package_roi_entitlement_corrections', function (Blueprint $table): void {
            if (Schema::hasColumn('package_roi_entitlement_corrections', 'preserve_uncapped')) {
                $table->dropColumn('preserve_uncapped');
            }
            if (Schema::hasColumn('package_roi_entitlement_corrections', 'effective_from')) {
                $table->dropIndex('proi_ent_corr_effective_idx');
                $table->dropColumn('effective_from');
            }
        });
    }
};

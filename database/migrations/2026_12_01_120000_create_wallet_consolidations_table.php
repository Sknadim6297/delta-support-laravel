<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit row for moving a member's ROI column into the canonical spendable column.
 * Additive. Does not rewrite historical ledger rows or credit income.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('wallet_consolidations')) {
            Schema::create('wallet_consolidations', function (Blueprint $table): void {
                $table->id();
                $table->string('member_id')->unique();
                $table->decimal('working_before', 18, 4);
                $table->decimal('roi_before', 18, 4);
                $table->decimal('unified_after', 18, 4);
                $table->decimal('activation_amount', 18, 4)->default(0);
                $table->string('actor', 80);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('package_roi_accruals') && ! Schema::hasColumn('package_roi_accruals', 'credited_wallet')) {
            Schema::table('package_roi_accruals', function (Blueprint $table): void {
                $table->string('credited_wallet', 20)->nullable()->after('status');
            });
        }

        if (Schema::hasTable('roi_transactions') && ! Schema::hasColumn('roi_transactions', 'credited_wallet')) {
            Schema::table('roi_transactions', function (Blueprint $table): void {
                $table->string('credited_wallet', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_consolidations');

        if (Schema::hasTable('package_roi_accruals') && Schema::hasColumn('package_roi_accruals', 'credited_wallet')) {
            Schema::table('package_roi_accruals', function (Blueprint $table): void {
                $table->dropColumn('credited_wallet');
            });
        }
        if (Schema::hasTable('roi_transactions') && Schema::hasColumn('roi_transactions', 'credited_wallet')) {
            Schema::table('roi_transactions', function (Blueprint $table): void {
                $table->dropColumn('credited_wallet');
            });
        }
    }
};

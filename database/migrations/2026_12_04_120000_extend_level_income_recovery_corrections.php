<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('package_level_income_entitlement_corrections')) {
            Schema::table('package_level_income_entitlement_corrections', function (Blueprint $table): void {
                if (! Schema::hasColumn('package_level_income_entitlement_corrections', 'effective_first_accrual_date')) {
                    $table->date('effective_first_accrual_date')->nullable();
                }
                if (! Schema::hasColumn('package_level_income_entitlement_corrections', 'recovery_class')) {
                    $table->string('recovery_class', 40)->default('originally_authorized');
                }
            });
        }

        if (Schema::hasTable('package_level_accruals')) {
            Schema::table('package_level_accruals', function (Blueprint $table): void {
                $table->dropUnique('package_level_purchase_member_date_unique');
                $table->index(
                    ['package_purchase_id', 'member_id', 'business_date'],
                    'package_level_purchase_member_date_idx'
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('package_level_income_entitlement_corrections')
            && Schema::hasColumn('package_level_income_entitlement_corrections', 'recovery_class')
            && DB::table('package_level_income_entitlement_corrections')
                ->where('recovery_class', 'retroactive_policy')
                ->exists()) {
            throw new RuntimeException(
                'Cannot roll back global Level Income recovery schema while retroactive entitlement corrections exist.'
            );
        }

        if (Schema::hasTable('package_level_accruals')) {
            $hasDifferenceRows = DB::table('package_level_accruals')
                ->select(['package_purchase_id', 'member_id', 'business_date'])
                ->groupBy(['package_purchase_id', 'member_id', 'business_date'])
                ->havingRaw('COUNT(*) > 1')
                ->exists();
            if ($hasDifferenceRows) {
                throw new RuntimeException(
                    'Cannot roll back global Level Income recovery schema while base-plus-difference accrual rows exist.'
                );
            }
            if (DB::table('package_level_accruals')->where('reference', 'like', 'PLVL-REM-%')->exists()) {
                throw new RuntimeException(
                    'Cannot roll back global Level Income recovery schema while recovery accruals exist.'
                );
            }

            Schema::table('package_level_accruals', function (Blueprint $table): void {
                $table->dropIndex('package_level_purchase_member_date_idx');
                $table->unique(
                    ['package_purchase_id', 'member_id', 'business_date'],
                    'package_level_purchase_member_date_unique'
                );
            });
        }

        if (Schema::hasTable('package_level_income_entitlement_corrections')) {
            Schema::table('package_level_income_entitlement_corrections', function (Blueprint $table): void {
                if (Schema::hasColumn('package_level_income_entitlement_corrections', 'recovery_class')) {
                    $table->dropColumn('recovery_class');
                }
                if (Schema::hasColumn('package_level_income_entitlement_corrections', 'effective_first_accrual_date')) {
                    $table->dropColumn('effective_first_accrual_date');
                }
            });
        }
    }
};

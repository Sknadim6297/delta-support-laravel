<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive exact-return snapshot fields for future package plan versions and
 * purchase income terms. Does not rewrite historical rows. Does not authorize
 * accrual or flip income_source.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('package_plan_versions')) {
            Schema::table('package_plan_versions', function (Blueprint $table): void {
                if (! Schema::hasColumn('package_plan_versions', 'total_return_cap')) {
                    $table->decimal('total_return_cap', 18, 4)->nullable()->after('roi_days');
                }
                if (! Schema::hasColumn('package_plan_versions', 'rounding_policy')) {
                    $table->string('rounding_policy', 40)->nullable()->after('total_return_cap');
                }
                if (! Schema::hasColumn('package_plan_versions', 'final_day_amount')) {
                    $table->decimal('final_day_amount', 18, 4)->nullable()->after('rounding_policy');
                }
                if (! Schema::hasColumn('package_plan_versions', 'display_daily')) {
                    $table->decimal('display_daily', 18, 4)->nullable()->after('final_day_amount');
                }
                if (! Schema::hasColumn('package_plan_versions', 'display_monthly')) {
                    $table->decimal('display_monthly', 18, 4)->nullable()->after('display_daily');
                }
            });
        }

        if (Schema::hasTable('package_income_terms')) {
            Schema::table('package_income_terms', function (Blueprint $table): void {
                if (! Schema::hasColumn('package_income_terms', 'total_return_cap')) {
                    $table->decimal('total_return_cap', 18, 4)->nullable()->after('duration_months');
                }
                if (! Schema::hasColumn('package_income_terms', 'rounding_policy')) {
                    $table->string('rounding_policy', 40)->nullable()->after('total_return_cap');
                }
                if (! Schema::hasColumn('package_income_terms', 'final_day_amount')) {
                    $table->decimal('final_day_amount', 18, 4)->nullable()->after('rounding_policy');
                }
                if (! Schema::hasColumn('package_income_terms', 'display_daily')) {
                    $table->decimal('display_daily', 18, 4)->nullable()->after('final_day_amount');
                }
                if (! Schema::hasColumn('package_income_terms', 'display_monthly')) {
                    $table->decimal('display_monthly', 18, 4)->nullable()->after('display_daily');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('package_plan_versions')) {
            Schema::table('package_plan_versions', function (Blueprint $table): void {
                foreach (['display_monthly', 'display_daily', 'final_day_amount', 'rounding_policy', 'total_return_cap'] as $column) {
                    if (Schema::hasColumn('package_plan_versions', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('package_income_terms')) {
            Schema::table('package_income_terms', function (Blueprint $table): void {
                foreach (['display_monthly', 'display_daily', 'final_day_amount', 'rounding_policy', 'total_return_cap'] as $column) {
                    if (Schema::hasColumn('package_income_terms', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};

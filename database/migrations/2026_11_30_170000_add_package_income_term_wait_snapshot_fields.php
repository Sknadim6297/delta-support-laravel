<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive wait/first-accrual snapshots on package_income_terms for NEW approvals.
 * Does not rewrite historical rows. Does not change Level Income waits or authorize accrual.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('package_income_terms')) {
            return;
        }

        Schema::table('package_income_terms', function (Blueprint $table): void {
            if (! Schema::hasColumn('package_income_terms', 'wait_days')) {
                $table->unsignedInteger('wait_days')->nullable()->after('first_accrual_rule');
            }
            if (! Schema::hasColumn('package_income_terms', 'first_accrual_date')) {
                $table->date('first_accrual_date')->nullable()->after('wait_days');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('package_income_terms')) {
            return;
        }

        Schema::table('package_income_terms', function (Blueprint $table): void {
            foreach (['first_accrual_date', 'wait_days'] as $column) {
                if (Schema::hasColumn('package_income_terms', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};

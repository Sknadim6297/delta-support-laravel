<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive Level Income duration snapshot on package_income_terms for NEW approvals.
 * Does not rewrite historical rows. Does not credit wallets or authorize posting.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('package_income_terms')) {
            return;
        }

        Schema::table('package_income_terms', function (Blueprint $table): void {
            if (! Schema::hasColumn('package_income_terms', 'commission_days')) {
                $table->unsignedInteger('commission_days')->nullable()->after('commission_base');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('package_income_terms')) {
            return;
        }

        Schema::table('package_income_terms', function (Blueprint $table): void {
            if (Schema::hasColumn('package_income_terms', 'commission_days')) {
                $table->dropColumn('commission_days');
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audited package_id ↔ package_code mismatch corrections.
 * Does not rewrite ROI/LI terms, accruals, or wallet balances.
 * Short index names for MySQL/MariaDB 64-char limits.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('package_purchase_package_id_corrections')) {
            return;
        }

        Schema::create('package_purchase_package_id_corrections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('package_purchase_id');
            $table->string('member_id');
            $table->string('package_code', 64);
            $table->unsignedBigInteger('from_package_id');
            $table->string('from_package_code', 64);
            $table->unsignedBigInteger('to_package_id');
            $table->string('to_package_code', 64);
            $table->string('purchase_type_preserved', 64)->nullable();
            $table->string('idempotency_key');
            $table->string('actor', 120);
            $table->string('reason', 255);
            $table->json('dependency_snapshot')->nullable();
            $table->timestamps();

            $table->unique('package_purchase_id', 'pp_pkgid_corr_purchase_uidx');
            $table->unique('idempotency_key', 'pp_pkgid_corr_idem_uidx');
            $table->foreign('package_purchase_id', 'pp_pkgid_corr_purchase_fk')
                ->references('id')->on('package_purchases')->restrictOnDelete();
            $table->index(['package_code', 'created_at'], 'pp_pkgid_corr_code_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_purchase_package_id_corrections');
    }
};

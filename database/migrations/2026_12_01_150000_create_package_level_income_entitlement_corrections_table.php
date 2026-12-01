<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audited Level Income entitlement overlays for post-activation Gold/Premium purchases.
 * Does not rewrite immutable package_income_terms rows.
 * Index names are shortened for MySQL/MariaDB 64-char identifier limits.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('package_level_income_entitlement_corrections')) {
            return;
        }

        Schema::create('package_level_income_entitlement_corrections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('package_purchase_id');
            $table->string('member_id');
            $table->string('package_code', 64);
            $table->decimal('commission_pool', 20, 4);
            $table->unsignedInteger('commission_days');
            $table->string('original_term_commission_base', 64)->nullable();
            $table->unsignedInteger('original_term_commission_days')->nullable();
            $table->unsignedBigInteger('original_plan_version_id')->nullable();
            $table->string('idempotency_key');
            $table->string('actor', 120);
            $table->string('reason', 255);
            $table->timestamps();

            $table->unique('package_purchase_id', 'pli_ent_corr_purchase_uidx');
            $table->unique('idempotency_key', 'pli_ent_corr_idem_uidx');
            $table->foreign('package_purchase_id', 'pli_ent_corr_purchase_fk')
                ->references('id')->on('package_purchases')->restrictOnDelete();
            $table->foreign('member_id', 'pli_ent_corr_member_fk')
                ->references('member_id')->on('members')->restrictOnDelete();
            $table->index(['package_code', 'created_at'], 'pli_ent_corr_code_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_level_income_entitlement_corrections');
    }
};

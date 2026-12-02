<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catalog-only: add Delta Share $10 (DST-RY-007) as a separate Tour Only package.
 *
 * - Does not modify DST-RY-006 or any other existing package row.
 * - Does not write package_income, enable Auto ROI, Associate posting, or wallet credits.
 * - Chart return / associate commission figures stay documentary in config only.
 */
return new class extends Migration
{
    private const CODE = 'DST-RY-007';

    public function up(): void
    {
        if (! Schema::hasTable('packages')) {
            return;
        }

        if (DB::table('packages')->where('code', self::CODE)->exists()) {
            $this->ensureTourOnlyFlags();

            return;
        }

        $now = now();
        $row = [
            'code' => self::CODE,
            'name' => 'Delta Share $10 Package',
            'description' => 'Delta Share $10. Display price ₹1,050. Chart total return 30 USDT (₹3,000) over 3 years. No daily or monthly ROI.',
            'price_usd' => '10.0000',
            'duration' => '3 years',
            'benefits' => 'Display ₹1,050 · Chart return 30 USDT (₹3,000) · Chart days under 1,111 · No daily/monthly ROI · Associate commission posting disabled',
            'roi_eligible' => false,
            'is_active' => true,
            'sort_order' => 7,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if (Schema::hasColumn('packages', 'package_type')) {
            $row['package_type'] = 'tour';
        }
        if (Schema::hasColumn('packages', 'denomination')) {
            $row['denomination'] = 'USDT';
        }
        if (Schema::hasColumn('packages', 'level_commission_eligible')) {
            $row['level_commission_eligible'] = false;
        }
        if (Schema::hasColumn('packages', 'auto_roi_enabled')) {
            $row['auto_roi_enabled'] = false;
        }
        if (Schema::hasColumn('packages', 'purchase_available')) {
            $row['purchase_available'] = true;
        }
        if (Schema::hasColumn('packages', 'income_source')) {
            $row['income_source'] = 'legacy_config';
        }
        if (Schema::hasColumn('packages', 'validity_unlimited')) {
            $row['validity_unlimited'] = false;
        }
        if (Schema::hasColumn('packages', 'validity_duration')) {
            $row['validity_duration'] = 3;
        }
        if (Schema::hasColumn('packages', 'validity_unit')) {
            $row['validity_unit'] = 'years';
        }
        if (Schema::hasColumn('packages', 'full_description')) {
            $row['full_description'] = 'Tour Only Delta Share package at 10 USDT. Member chart display figures are not a live ROI entitlement. Associate Commission is not posted for this package until rates and totals are approved.';
        }

        $packageId = DB::table('packages')->insertGetId($row);

        if (! Schema::hasTable('package_plan_versions')) {
            return;
        }

        $version = [
            'package_id' => $packageId,
            'version_number' => 1,
            'status' => 'published',
            'has_daily_roi' => false,
            'roi_daily' => null,
            'roi_days' => null,
            'wait_days' => null,
            'roi_start_rule' => null,
            'roi_end_rule' => null,
            'commission_pool' => null,
            'commission_days' => null,
            'level_commission_eligible' => false,
            'tour_eligible_after_days' => null,
            'tour_nights' => null,
            'tour_days' => null,
            'tour_adults' => null,
            'tour_children' => null,
            'food_coupon_amount' => null,
            'food_coupon_currency' => null,
            'tour_description' => null,
            'label' => 'delta_share_10_catalog_v1',
            'change_note' => 'Delta Share $10 Tour Only. No daily ROI. Associate Commission posting disabled.',
            'accrual_authority' => false,
            'published_at' => $now,
            'created_by' => null,
            'published_by' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if (Schema::hasColumn('package_plan_versions', 'validity_unlimited')) {
            $version['validity_unlimited'] = false;
        }
        if (Schema::hasColumn('package_plan_versions', 'validity_duration')) {
            $version['validity_duration'] = 3;
        }
        if (Schema::hasColumn('package_plan_versions', 'validity_unit')) {
            $version['validity_unit'] = 'years';
        }
        if (Schema::hasColumn('package_plan_versions', 'total_return_cap')) {
            $version['total_return_cap'] = null;
            $version['rounding_policy'] = null;
            $version['final_day_amount'] = null;
            $version['display_daily'] = null;
            $version['display_monthly'] = null;
        }

        $versionId = DB::table('package_plan_versions')->insertGetId($version);

        if (Schema::hasColumn('packages', 'active_plan_version_id')) {
            DB::table('packages')->where('id', $packageId)->update([
                'active_plan_version_id' => $versionId,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('packages')) {
            return;
        }

        $packageId = DB::table('packages')->where('code', self::CODE)->value('id');
        if ($packageId === null) {
            return;
        }

        if (Schema::hasTable('package_purchases')
            && DB::table('package_purchases')->where('package_id', $packageId)->exists()) {
            return;
        }

        if (Schema::hasColumn('packages', 'active_plan_version_id')) {
            DB::table('packages')->where('id', $packageId)->update([
                'active_plan_version_id' => null,
                'updated_at' => now(),
            ]);
        }

        if (Schema::hasTable('package_plan_audits')) {
            DB::table('package_plan_audits')->where('package_id', $packageId)->delete();
        }
        if (Schema::hasTable('package_plan_versions')) {
            DB::table('package_plan_versions')->where('package_id', $packageId)->delete();
        }

        DB::table('packages')->where('id', $packageId)->delete();
    }

    private function ensureTourOnlyFlags(): void
    {
        $now = now();
        $update = ['updated_at' => $now];
        if (Schema::hasColumn('packages', 'roi_eligible')) {
            $update['roi_eligible'] = false;
        }
        if (Schema::hasColumn('packages', 'level_commission_eligible')) {
            $update['level_commission_eligible'] = false;
        }
        if (Schema::hasColumn('packages', 'auto_roi_enabled')) {
            $update['auto_roi_enabled'] = false;
        }
        if (Schema::hasColumn('packages', 'is_active')) {
            $update['is_active'] = true;
        }
        if (Schema::hasColumn('packages', 'package_type')) {
            $update['package_type'] = 'tour';
        }

        DB::table('packages')->where('code', self::CODE)->update($update);
    }
};

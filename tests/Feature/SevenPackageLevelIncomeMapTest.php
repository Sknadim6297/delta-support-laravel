<?php

namespace Tests\Feature;

use App\Services\SevenPackageLevelIncomeActivation;
use App\Support\PackageExactReturn;
use App\Support\SevenPackageLevelIncome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SevenPackageLevelIncomeMapTest extends TestCase
{
    use RefreshDatabase;

    public function test_seven_package_pools_and_share10_rounding_matrix(): void
    {
        $packages = SevenPackageLevelIncome::packages();
        $this->assertSame('0.1200', $packages['DST-TOUR-001']['commission_pool']);
        $this->assertSame('0.2400', $packages['DST-ROI-002']['commission_pool']);
        $this->assertSame('1.2000', $packages['DST-TOUR-003']['commission_pool']);
        $this->assertSame('2.4000', $packages['DST-TOUR-004']['commission_pool']);
        $this->assertSame('12.0000', $packages['DST-TOUR-005']['commission_pool']);
        $this->assertSame('0.1200', $packages['DST-RY-006']['commission_pool']);
        $this->assertFalse($packages['DST-RY-006']['has_daily_roi']);
        $this->assertFalse($packages['DST-RY-007']['activation_blocked']);

        $legacyPremium = (string) config('deltasupport.package_income.packages.DST-TOUR-003.commission_pool');
        $this->assertSame('2.4000', $legacyPremium);
        $this->assertSame('1.2000', PackageExactReturn::approvedLevelCommission('DST-TOUR-003')['commission_pool']);

        $matrix = SevenPackageLevelIncome::share10RoundingReconciliation();
        $this->assertSame('0.0250', $matrix['pool']);
        $this->assertSame('0.0243', $matrix['truncated_daily_sum']);
        $this->assertSame('0.0250', $matrix['daily_sum']);
        $this->assertSame('10.0000', $matrix['full_duration_sum']);
        $this->assertSame('0.0000', $matrix['duration_shortfall']);
        $this->assertSame(400, $matrix['days_matching_pool']);
        $this->assertSame('2.5000', $matrix['duration_by_level'][1]);
        $this->assertFalse($matrix['exceeds_chart_total']);
        $this->assertFalse($matrix['activation_blocked']);
        $this->assertCount(20, $matrix['levels']);
        $this->assertContains('DST-RY-007', SevenPackageLevelIncome::activatableCodes());
    }

    public function test_activation_preview_refuses_dual_engine_and_keeps_gate_false(): void
    {
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.seven_package_level_income_authorized'));
        $this->assertFalse((bool) config('deltasupport.associate_commission.posting_enabled'));

        $preview = app(SevenPackageLevelIncomeActivation::class)->preview();
        $this->assertFalse($preview['authorized']);
        $this->assertFalse($preview['associate_posting_enabled']);
        $this->assertFalse($preview['mutates']);
        $this->assertSame('NOT AUTHORIZED', $preview['maturity']['status']);
        $this->assertContains('DST-RY-007', $preview['activatable_codes']);
        $blocked = array_filter($preview['packages'], fn (array $p): bool => $p['activation_blocked']);
        $this->assertSame([], array_values($blocked));
    }
}

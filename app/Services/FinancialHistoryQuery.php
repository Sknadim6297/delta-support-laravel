<?php

namespace App\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Collection;

class FinancialHistoryQuery
{
    public function roi(?string $memberId, string $search = '', int $perPage = 10): LengthAwarePaginator
    {
        $legacy = DB::table('roi_transactions')->select([
            'id', 'reference', 'member_id', 'member_name', 'income_amount', 'roi_date', 'status', 'created_at',
        ])->selectRaw("'Not linked to a package' as package_label")->selectRaw("'' as origin_label");
        $package = DB::table('package_roi_accruals')
            ->select([
                'id',
                'reference',
                'member_id',
                'member_name',
            ])
            ->selectRaw($this->packageRoiEffectiveAmountExpression().' as income_amount')
            ->addSelect([
                'business_date as roi_date',
                'status',
                'created_at',
                'package_name as package_label',
            ])
            ->selectRaw($this->originLabel('package_roi_accruals'));
        $this->excludeDemonstration($legacy);
        $this->excludeDemonstration($package);
        $this->restrict($legacy, $memberId, $search);
        $this->restrict($package, $memberId, $search);

        return DB::query()->fromSub($legacy->unionAll($package), 'history')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Effective posted ROI total: legacy rows + package accruals + posted day adjustments.
     * Adjustments are not counted twice when folded into package accrual display rows.
     */
    public function roiTotal(?string $memberId): string
    {
        $legacy = DB::table('roi_transactions')->selectRaw('COALESCE(SUM(income_amount),0) as total');
        $package = DB::table('package_roi_accruals')->selectRaw('COALESCE(SUM(amount),0) as total');
        $this->excludeDemonstration($legacy);
        $this->excludeDemonstration($package);
        if ($memberId !== null) {
            $legacy->where('member_id', $memberId);
            $package->where('member_id', $memberId);
        }

        $total = bcadd(
            bcadd((string) ($legacy->value('total') ?? '0'), (string) ($package->value('total') ?? '0'), 4),
            $this->roiAdjustmentTotal($memberId),
            4
        );

        return bcadd($total, '0', 4);
    }

    public function levelIncome(
        ?string $memberId,
        string $search = '',
        int $perPage = 10,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?int $level = null,
    ): LengthAwarePaginator
    {
        return $this->levelIncomeQuery($memberId, $search, $fromDate, $toDate, $level)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function levelIncomeTotal(
        ?string $memberId,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?int $level = null,
    ): string {
        return bcadd((string) $this->levelIncomeQuery($memberId, '', $fromDate, $toDate, $level)->sum('income_amount'), '0', 4);
    }

    public function levelIncomeTodayTotal(?string $memberId, string $businessDate): string
    {
        return $this->levelIncomeTotal($memberId, $businessDate, $businessDate);
    }

    /**
     * The level selector must include levels present in both history stores.
     *
     * @return Collection<int, int>
     */
    public function levelIncomeLevels(?string $memberId): Collection
    {
        return $this->levelIncomeQuery($memberId)
            ->whereNotNull('level')
            ->distinct()
            ->orderBy('level')
            ->pluck('level');
    }

    /**
     * Combined legacy and package Level Income rows, suitable for filtered exports.
     */
    public function levelIncomeQuery(
        ?string $memberId,
        string $search = '',
        ?string $fromDate = null,
        ?string $toDate = null,
        ?int $level = null,
    ): Builder {
        $legacy = DB::table('level_commission_transactions')->select([
            'reference', 'member_id', 'member_name', 'from_member_id', 'level', 'income_amount',
            'business_date', 'created_at', 'on_amount',
        ])->selectRaw('(id * 2) as id')
            ->selectRaw("'Not linked to a package' as package_label")
            ->selectRaw("'legacy' as income_source")
            ->selectRaw("'' as origin_label")
            ->selectRaw('COALESCE(business_date, DATE(created_at)) as report_date');
        $package = DB::table('package_level_accruals')->select([
            'reference', 'member_id', 'member_name', 'from_member_id', 'level',
            'amount as income_amount', 'business_date', 'created_at', 'pool_amount as on_amount',
        ])->selectRaw('(id * 2 + 1) as id')
            ->selectRaw('package_name as package_label')
            ->selectRaw("'package' as income_source")
            ->selectRaw($this->originLabel('package_level_accruals'))
            ->selectRaw('business_date as report_date')
            ->where('status', 'accrued');
        $this->excludeDemonstration($legacy);
        $this->excludeDemonstration($package);
        $this->restrict($legacy, $memberId, $search);
        $this->restrict($package, $memberId, $search, ['from_member_id', 'from_member_name']);

        $query = DB::query()->fromSub($legacy->unionAll($package), 'history');
        if ($fromDate !== null) {
            $query->whereDate('report_date', '>=', $fromDate);
        }
        if ($toDate !== null) {
            $query->whereDate('report_date', '<=', $toDate);
        }
        if ($level !== null) {
            $query->where('level', $level);
        }

        return $query;
    }

    /**
     * @param  list<string>  $extra
     */
    private function restrict(Builder $query, ?string $memberId, string $search, array $extra = []): void
    {
        if ($memberId !== null) {
            $query->where('member_id', $memberId);
        }
        $search = trim($search);
        if ($search === '') {
            return;
        }
        $like = '%'.addcslashes($search, '\\%_').'%';
        $query->where(function (Builder $inner) use ($like, $extra): void {
            $inner->where('reference', 'like', $like)
                ->orWhere('member_id', 'like', $like)
                ->orWhere('member_name', 'like', $like);
            foreach ($extra as $column) {
                $inner->orWhere($column, 'like', $like);
            }
        });
    }

    private function excludeDemonstration(Builder $query): void
    {
        $from = $query->from;
        $query->whereNotExists(function ($members) use ($from): void {
            $members->selectRaw('1')
                ->from('members')
                ->whereColumn('members.member_id', $from.'.member_id')
                ->where('members.email', 'like', '%'.LocalTestMarker::EMAIL_DOMAIN);
        });
    }

    private function originLabel(string $table): string
    {
        $domain = addcslashes(LocalTestMarker::EMAIL_DOMAIN, '\\%_');

        return "CASE WHEN EXISTS (SELECT 1 FROM members WHERE members.member_id = {$table}.member_id AND members.email LIKE '%{$domain}') THEN 'Local test' ELSE '' END as origin_label";
    }

    private function packageRoiEffectiveAmountExpression(): string
    {
        if (! Schema::hasTable('package_roi_day_adjustments')) {
            return 'package_roi_accruals.amount';
        }

        return 'package_roi_accruals.amount + COALESCE((
            SELECT SUM(package_roi_day_adjustments.adjustment_amount)
            FROM package_roi_day_adjustments
            WHERE package_roi_day_adjustments.package_purchase_id = package_roi_accruals.package_purchase_id
              AND package_roi_day_adjustments.business_date = package_roi_accruals.business_date
              AND package_roi_day_adjustments.status = \'accrued\'
        ), 0)';
    }

    private function roiAdjustmentTotal(?string $memberId): string
    {
        if (! Schema::hasTable('package_roi_day_adjustments')) {
            return '0.0000';
        }

        $query = DB::table('package_roi_day_adjustments')
            ->where('status', 'accrued')
            ->selectRaw('COALESCE(SUM(adjustment_amount),0) as total');
        $this->excludeDemonstration($query);
        if ($memberId !== null) {
            $query->where('member_id', $memberId);
        }

        return bcadd((string) ($query->value('total') ?? '0'), '0', 4);
    }
}

<?php

namespace App\Services;

use App\Models\Package;
use App\Models\PackagePurchase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Package sales quantity and amount for dashboards/reports.
 *
 * Counts purchase rows (not distinct members). When a catalog price is unique,
 * approved sales at that stored price are attributed to that package so historical
 * package_id/package_code drift (e.g. $1000 VIP rows still coded DST-TOUR-003)
 * does not under-count sales. Shared catalog prices fall back to identity match.
 */
class PackageSalesAggregation
{
    /**
     * @return array{approved_quantity: int, approved_amount: string, total_quantity: int, pending_quantity: int, rejected_quantity: int}
     */
    public function statsFor(Package $package): array
    {
        $approved = $this->approvedQuery($package);
        $quantity = (clone $approved)->count();
        $amount = (string) ((clone $approved)->sum('price_usd') ?: '0');

        return [
            'approved_quantity' => $quantity,
            'approved_amount' => bcadd($amount, '0', 4),
            'total_quantity' => $this->salesQuery($package)->count(),
            'pending_quantity' => $this->salesQuery($package)->where('status', PackagePurchase::PENDING)->count(),
            'rejected_quantity' => $this->salesQuery($package)->where('status', PackagePurchase::REJECTED)->count(),
        ];
    }

    /**
     * @param  Collection<int, Package>|iterable<Package>  $packages
     * @return array<int, array{approved_quantity: int, approved_amount: string, total_quantity: int}>
     */
    public function statsForMany(iterable $packages): array
    {
        $out = [];
        foreach ($packages as $package) {
            $out[(int) $package->id] = $this->statsFor($package);
        }

        return $out;
    }

    public function approvedQuery(Package $package): Builder
    {
        return $this->salesQuery($package)->where('status', PackagePurchase::APPROVED);
    }

    public function salesQuery(Package $package): Builder
    {
        $query = PackagePurchase::query();
        $this->constrainToPackage($query, $package);

        return $query;
    }

    /**
     * Constrain a package_purchases query to the sales scope for one catalog package.
     */
    public function constrainToPackage(Builder $query, Package $package): Builder
    {
        $price = bcadd((string) $package->price_usd, '0', 4);

        if ($this->catalogPriceIsUnique($package)) {
            return $query->where('price_usd', $price);
        }

        return $query->where(function (Builder $inner) use ($package): void {
            $inner->where('package_id', $package->id)
                ->orWhere('package_code', $package->code);
        });
    }

    /**
     * Resolve a filter value (code or id) to a package and constrain sales.
     * Falls back to raw code/id identity match when the package is unknown.
     */
    public function constrainFilter(Builder $query, string $packageFilter): Builder
    {
        $packageFilter = trim($packageFilter);
        if ($packageFilter === '') {
            return $query;
        }

        $package = Package::query()
            ->where('code', $packageFilter)
            ->orWhere('id', $packageFilter)
            ->first();

        if ($package) {
            return $this->constrainToPackage($query, $package);
        }

        return $query->where(function (Builder $inner) use ($packageFilter): void {
            $inner->where('package_code', $packageFilter)->orWhere('package_id', $packageFilter);
        });
    }

    public function catalogPriceIsUnique(Package $package): bool
    {
        return ! Package::query()
            ->where('id', '!=', $package->id)
            ->where('price_usd', $package->price_usd)
            ->exists();
    }
}

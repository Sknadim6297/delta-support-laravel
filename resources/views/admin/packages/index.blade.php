@extends('admin.layouts.app')
@section('title', 'All Packages')
@section('page-title', 'All Packages')
@section('content')
<div class="ds-catalog">
    <x-ui.page-header title="Package Management" lead="Edit package price, Daily ROI and Auto ROI. Saving or toggling never credits wallets.">
        <x-slot:actions>
            <x-ui.button :href="route('admin.packages.create')">Add Package</x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>
    <form method="GET">
        <input name="q" value="{{ request('q') }}" placeholder="Search name or code" aria-label="Search name or code">
        <select name="status" aria-label="Package status">
            <option value="">All statuses</option>
            <option value="active" @selected(request('status') === 'active')>Active</option>
            <option value="inactive" @selected(request('status') === 'inactive')>Inactive</option>
        </select>
        <button>Search</button>
    </form>

    <div class="ds-table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Package Name</th>
                    <th>Package Price (USDT)</th>
                    <th>Purchases</th>
                    <th>Validity</th>
                    <th>Daily ROI (USDT)</th>
                    <th>ROI Days</th>
                    <th>Monthly Return (USDT)</th>
                    <th>Total Return (USDT)</th>
                    <th>Auto ROI</th>
                    <th>Package Active/Inactive</th>
                    <th>Edit</th>
                </tr>
            </thead>
            <tbody>
            @forelse($packages as $package)
                @php
                    $managed = $adminRoiById[$package->id] ?? ['daily' => null, 'days' => null];
                    $daily = $managed['daily'] ?? null;
                    $days = $managed['days'] ?? null;
                    $plan = $package->activePlanVersion;
                    $displayDaily = $plan && $plan->display_daily !== null && $plan->display_daily !== ''
                        ? \App\Support\PackageOfferChart::chartMoney((string) $plan->display_daily)
                        : null;
                    $displayMonthly = $plan && $plan->display_monthly !== null && $plan->display_monthly !== ''
                        ? \App\Support\PackageOfferChart::chartMoney((string) $plan->display_monthly)
                        : null;
                    $cap = $plan && $plan->total_return_cap !== null && $plan->total_return_cap !== ''
                        ? \App\Support\PackageOfferChart::chartMoney((string) $plan->total_return_cap)
                        : null;
                    $monthly = $displayMonthly
                        ?: ($daily ? \App\Support\PackageReturnDisplay::monthlyReturn((string) $daily) : null);
                    $total = $cap
                        ?: (($daily && $days) ? \App\Support\PackageReturnDisplay::totalReturn((string) $daily, (int) $days) : null);
                    $auto = $autoRoiById[$package->id] ?? null;
                    $tourOnly = $package->package_type === \App\Models\Package::TYPE_TOUR;
                @endphp
                <tr>
                    <td>
                        <a href="{{ route('admin.packages.edit', $package) }}">{{ $package->name }}</a>
                        <div><small>{{ $package->code }}</small></div>
                    </td>
                    <td>{{ \App\Support\MoneyDisplay::format($package->price_usd, 'USDT') }}</td>
                    <td>
                        {{ (int) ($package->approved_purchases_count ?? 0) }}
                        @if (! empty($package->approved_sales_amount))
                            <div><small>{{ \App\Support\MoneyDisplay::usdt($package->approved_sales_amount) }}</small></div>
                        @endif
                        @if ((int) ($package->total_purchases_count ?? 0) > (int) ($package->approved_purchases_count ?? 0))
                            <div><small>{{ (int) $package->total_purchases_count }} total</small></div>
                        @endif
                    </td>
                    <td>{{ \App\Support\PackageValidityDisplay::label($package->activePlanVersion ?? $package) }}</td>
                    <td>
                        {{ $tourOnly ? '—' : ($daily ? $daily.' USDT' : 'Not set') }}
                        @if (! $tourOnly && $displayDaily)
                            <div><small>Display {{ $displayDaily }} USDT</small></div>
                        @endif
                    </td>
                    <td>{{ $tourOnly ? '—' : ($days ?? '—') }}</td>
                    <td>{{ $tourOnly ? '—' : ($monthly ? $monthly.' USDT' : '—') }}</td>
                    <td>{{ $tourOnly ? '—' : ($total ? $total.' USDT' : '—') }}</td>
                    <td>
                        @if ($auto)
                            @php
                                $autoTone = match ($auto['code'] ?? '') {
                                    'on_scheduled', 'on_blocked_global' => 'success',
                                    'off', 'disabled' => 'muted',
                                    default => 'warning',
                                };
                            @endphp
                            <x-ui.badge :tone="$autoTone">{{ $auto['label'] }}</x-ui.badge>
                        @else
                            —
                        @endif
                    </td>
                    <td>
                        <x-ui.badge :tone="$package->is_active ? 'success' : 'muted'">{{ $package->is_active ? 'Active' : 'Inactive' }}</x-ui.badge>
                    </td>
                    <td><a href="{{ route('admin.packages.edit', $package) }}">Edit</a></td>
                </tr>
            @empty
                <tr><td colspan="11">No packages yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div>{{ $packages->links('pagination::bootstrap-5') }}</div>
</div>
@endsection

@extends('member.layouts.app')

@section('title', 'Explore Packages')
@section('page-title', 'Explore Packages')

@section('content')
<div class="ds-catalog">
    <x-ui.page-header
        kicker="Packages"
        title="Explore Packages"
        lead="Each price uses the denomination saved on that package. A purchase stays pending until payment is verified."
    />

    @if(!$settings->isReady())
        <x-ui.alert type="warning">Payment Currently Unavailable. You can still review every active package. Purchase stays closed until an administrator enables payment.</x-ui.alert>
    @endif

    @if($packages->isEmpty())
        <x-ui.card>
            <x-ui.empty title="No active packages are available." message="Packages appear here after an administrator publishes them." />
        </x-ui.card>
    @else
        <div class="ds-package-grid">
            @foreach($packages as $package)
                <article class="ds-package-card">
                    @if($package->image_path)
                        <img src="{{ route('member.packages.image', $package) }}" alt="{{ $package->name }}">
                    @else
                        <div class="ds-package-media">Package image</div>
                    @endif
                    <div class="ds-package-body">
                        <div class="ds-package-badges">
                            <x-ui.badge>{{ $package->typeLabel() }}</x-ui.badge>
                            <x-ui.badge tone="success">Available</x-ui.badge>
                        </div>
                        <h2>{{ $package->name }}</h2>
                        <p class="ds-package-code">{{ $package->code }}</p>
                        <p class="ds-package-price">{{ \App\Support\MoneyDisplay::format($package->price_usd, $package->denomination) }}</p>
                        @php $rule = $incomeByCode[$package->code] ?? null; @endphp
                        @if($rule)
                            @php
                                $displayDaily = \App\Support\PackageReturnDisplay::displayDaily($rule['display_daily'] ?? null, $rule['roi_daily'] ?? null);
                                $displayMonthly = \App\Support\PackageReturnDisplay::displayMonthly($rule['display_monthly'] ?? null, $rule['display_daily'] ?? null, $rule['roi_daily'] ?? null);
                                $totalReturn = \App\Support\PackageReturnDisplay::totalReturn($rule['roi_daily'] ?? null, $rule['roi_days'] ?? null, $rule['total_return_cap'] ?? null);
                            @endphp
                            @php
                                $monthsDisplay = \App\Support\PackageReturnDisplay::totalMonthsDisplay($rule['roi_days'] ?? null);
                            @endphp
                            <dl class="ds-package-meta">
                                <div>
                                    <dt>Daily (illustration)</dt>
                                    <dd>{{ $displayDaily }} USDT</dd>
                                </div>
                                <div>
                                    <dt>Monthly (illustration)</dt>
                                    <dd>{{ $displayMonthly }} USDT</dd>
                                </div>
                                <div>
                                    <dt>Duration</dt>
                                    <dd>{{ $rule['roi_days'] }} days{{ $monthsDisplay ? ' ('.$monthsDisplay.' mo)' : '' }}</dd>
                                </div>
                                <div>
                                    <dt>Total return</dt>
                                    <dd>{{ $totalReturn }} USDT</dd>
                                </div>
                            </dl>
                            <p class="ds-package-benefits">Monthly figures are 30-day illustrations. Accrual follows the approved plan snapshot after purchase. Missed days are not restored.</p>
                        @endif
                        <dl class="ds-package-meta">
                            <div>
                                <dt>Destinations</dt>
                                <dd>{{ $package->destinations ?: 'Not set' }}</dd>
                            </div>
                            <div>
                                <dt>Duration</dt>
                                <dd>{{ $package->duration ?: 'Not set' }}</dd>
                            </div>
                        </dl>
                        @if($package->benefits)
                            <p class="ds-package-benefits">{{ $package->benefits }}</p>
                        @endif
                        <div class="ds-package-actions">
                            <x-ui.button href="{{ route('member.packages.show', $package) }}" variant="secondary">View Details</x-ui.button>
                            <x-ui.button href="{{ route('member.packages.show', $package) }}#purchase">Buy Package</x-ui.button>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>
@endsection

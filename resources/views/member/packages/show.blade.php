@extends('member.layouts.app')

@section('title', $package->name)
@section('page-title', $package->name)

@section('content')
<div class="ds-catalog">
    <x-ui.page-header kicker="{{ $package->typeLabel() }}" :title="$package->name" :lead="$package->code">
        <x-slot:actions>
            <x-ui.button href="{{ route('member.packages.explore') }}" variant="secondary">All packages</x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="ds-package-layout">
        <div class="ds-package-main">
            <article class="ds-package-card ds-package-hero">
                @if($package->image_path)
                    <img class="ds-package-banner" src="{{ route('member.packages.image', $package) }}" alt="{{ $package->name }}">
                @else
                    <div class="ds-package-media ds-package-banner">Package image</div>
                @endif
                <div class="ds-package-body">
                    <p class="ds-package-price">{{ \App\Support\MoneyDisplay::format($package->price_usd, $package->denomination) }}</p>
                    <p>Duration {{ $package->duration ?: 'Not set' }}</p>
                    @if($package->description)<p>{{ $package->description }}</p>@endif
                    @if($package->full_description)<p>{{ $package->full_description }}</p>@endif
                </div>
            </article>

            <x-ui.card title="Tour">
                <dl class="ds-package-meta">
                    <div>
                        <dt>Tour</dt>
                        <dd>{{ $package->tour_title ?: 'Tour title not set' }}</dd>
                    </div>
                    <div>
                        <dt>Destinations</dt>
                        <dd>{{ $package->destinations ?: 'Not set' }}</dd>
                    </div>
                    <div>
                        <dt>Duration</dt>
                        <dd>{{ $package->duration ?: 'Not set' }}</dd>
                    </div>
                </dl>
                @if($package->tour_details)
                    <p>{{ $package->tour_details }}</p>
                @endif
            </x-ui.card>

            @if($package->benefits || $package->inclusions || $package->exclusions)
                <x-ui.card title="Included">
                    @if($package->benefits)
                        <h3>Benefits</h3>
                        <p>{{ $package->benefits }}</p>
                    @endif
                    @if($package->inclusions)
                        <h3>Inclusions</h3>
                        <p>{{ $package->inclusions }}</p>
                    @endif
                    @if($package->exclusions)
                        <h3>Exclusions</h3>
                        <p>{{ $package->exclusions }}</p>
                    @endif
                </x-ui.card>
            @endif

            @if($incomeRule)
                @php
                    $displayDaily = \App\Support\PackageReturnDisplay::displayDaily($incomeRule['display_daily'] ?? null, $incomeRule['roi_daily'] ?? null);
                    $displayMonthly = \App\Support\PackageReturnDisplay::displayMonthly($incomeRule['display_monthly'] ?? null, $incomeRule['display_daily'] ?? null, $incomeRule['roi_daily'] ?? null);
                    $totalReturn = \App\Support\PackageReturnDisplay::totalReturn($incomeRule['roi_daily'] ?? null, $incomeRule['roi_days'] ?? null, $incomeRule['total_return_cap'] ?? null);
                @endphp
                <x-ui.alert type="info">
                    Display daily {{ $displayDaily }} USDT / monthly illustration {{ $displayMonthly }} USDT.
                    Accrual daily {{ $incomeRule['roi_daily'] }} USDT for {{ $incomeRule['roi_days'] }} days
                    @if(!empty($incomeRule['total_return_cap']))
                        (total return cap {{ $totalReturn }} USDT)
                    @else
                        (engine product {{ $totalReturn }} USDT)
                    @endif.
                    @if(!empty($incomeRule['commission_days']))
                        Level commission pool {{ $incomeRule['commission_pool'] }} USDT for {{ $incomeRule['commission_days'] }} days.
                    @endif
                    First accrual is approval date + wait days. Skipped or stopped days are not restored by final-day adjustments.
                </x-ui.alert>
            @elseif($package->reservesFutureIncome())
                <x-ui.alert type="warning">No daily ROI or level-commission amount is stored for this package. It does not credit income.</x-ui.alert>
            @endif
        </div>

        <x-ui.card class="ds-pay-card" id="purchase" title="Purchase" subtitle="{{ $package->name }}">
            <dl class="ds-package-meta">
                <div>
                    <dt>Package price</dt>
                    <dd>{{ \App\Support\MoneyDisplay::format($package->price_usd, $package->denomination) }}</dd>
                </div>
            </dl>
            @if(strcasecmp((string) $package->denomination, 'USDT') === 0)
                <dl class="ds-package-meta">
                    <div><dt>Working Wallet available</dt><dd>{{ \App\Support\MoneyDisplay::usdt($workingAvailable) }}</dd></div>
                    <div><dt>ROI Wallet available</dt><dd>{{ \App\Support\MoneyDisplay::usdt($roiAvailable) }}</dd></div>
                    <div><dt>Reserved (Working)</dt><dd>{{ \App\Support\MoneyDisplay::usdt($workingReserved) }}</dd></div>
                    <div><dt>Reserved (ROI)</dt><dd>{{ \App\Support\MoneyDisplay::usdt($roiReserved) }}</dd></div>
                    <div><dt>Available to spend</dt><dd>{{ \App\Support\MoneyDisplay::usdt($spendAvailable) }}</dd></div>
                </dl>
                <form class="ds-pay-form" method="POST" action="{{ route('member.packages.purchase', $package) }}">
                    @csrf
                    <input type="hidden" name="funding_source" value="working_wallet">
                    <input type="hidden" name="funding_wallet" value="combined">
                    <input type="hidden" name="wallet_idempotency_key" value="{{ $walletIdempotencyKey }}">
                    <p><strong>Funding wallets:</strong> Working + ROI (Working first)</p>
                    <p>Amount to reserve: {{ \App\Support\MoneyDisplay::usdt($package->price_usd) }}</p>
                    @if(bccomp($spendAvailable, (string) $package->price_usd, 4) === -1)
                        <x-ui.alert type="warning">Insufficient available Working + ROI balance. No reservation will be created.</x-ui.alert>
                        <button type="submit" disabled>Reserve and Submit for Approval</button>
                    @else
                        <button type="submit">Reserve and Submit for Approval</button>
                    @endif
                    <p class="ds-package-note">Funds are reserved from Working first, then ROI, until an administrator approves or rejects this purchase. Activation Wallet is not used.</p>
                </form>
            @else
                <x-ui.alert type="warning">This package is not USDT-denominated. It cannot be purchased with wallet funds.</x-ui.alert>
            @endif
            @if($settings->isReady())
                <dl class="ds-package-meta">
                    <div>
                        <dt>Accepted token</dt>
                        <dd>{{ $settings->currency_label }}</dd>
                    </div>
                    <div>
                        <dt>Network</dt>
                        <dd>{{ $settings->network }}</dd>
                    </div>
                </dl>
                <p>Send {{ $package->denomination === 'USDT' ? 'USDT' : ($settings->currency_label ?: 'the accepted token') }} only on the exact network shown here. This application does not verify the blockchain.</p>
                <p>{{ $settings->instructions }}</p>
                @if($settings->receiving_address)
                    <p class="ds-pay-address">{{ $settings->receiving_address }}</p>
                @endif
                @if($settings->qr_image_path)
                    <img class="ds-pay-qr" src="{{ route('member.payments.qr') }}" alt="Payment QR">
                @endif
                <form class="ds-pay-form" method="POST" action="{{ route('member.packages.purchase', $package) }}">
                    @csrf
                    <input type="hidden" name="funding_source" value="external">
                    <input type="hidden" name="external_idempotency_key" value="{{ old('external_idempotency_key', $externalIdempotencyKey) }}">
                    <label>Transaction Reference
                        <input name="payment_reference" value="{{ old('payment_reference') }}" required maxlength="255" autocomplete="off" placeholder="Enter the transaction reference">
                    </label>
                    @if($errors->any())
                        <div class="validation-message">{{ $errors->first() }}</div>
                    @endif
                    <button type="submit">Submit for Verification</button>
                </form>
                <p class="ds-package-note">Submitting a transaction reference does not confirm payment. Your package becomes active only after administrator verification.</p>
            @else
                <x-ui.alert type="warning">Payment Currently Unavailable. This package stays visible, and no payment request is created until payment is enabled.</x-ui.alert>
            @endif
        </x-ui.card>
    </div>
</div>
@endsection

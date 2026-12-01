@extends('member.layouts.app')

@section('title', 'My Packages')
@section('page-title', 'My Packages')

@section('content')
<div class="ds-catalog">
    <x-ui.page-header
        kicker="Packages"
        title="My Packages"
        lead="A package is active only after the payment is approved."
    >
        <x-slot:actions>
            <x-ui.button href="{{ route('member.packages.explore') }}" variant="secondary">Browse Packages</x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @if($purchases->isEmpty())
        <x-ui.card>
            <x-ui.empty title="No packages purchased yet." message="Browse the catalog and submit a payment reference. The package stays inactive until an administrator verifies it.">
                <x-ui.button href="{{ route('member.packages.explore') }}">Browse Packages</x-ui.button>
            </x-ui.empty>
        </x-ui.card>
    @else
        <div class="ds-purchase-list ds-purchase-history">
            @foreach($purchases as $purchase)
                <article class="ds-purchase-card">
                    @if($purchase->package?->image_path)
                        <img src="{{ route('member.packages.image', $purchase->package) }}" alt="{{ $purchase->package_name }}">
                    @else
                        <div class="ds-package-media" aria-hidden="true">No image</div>
                    @endif
                    <div class="ds-purchase-body">
                        <div class="ds-purchase-heading">
                            <div>
                                <div class="ds-package-badges">
                                    <x-ui.badge :tone="$purchase->statusTone()">{{ $purchase->paymentStatusLabel() }}</x-ui.badge>
                                    <x-ui.badge :tone="$purchase->status === \App\Models\PackagePurchase::APPROVED ? 'success' : 'muted'">{{ $purchase->activationLabel() }}</x-ui.badge>
                                </div>
                                <h2>{{ $purchase->package_name }}</h2>
                            </div>
                            <p class="ds-purchase-price">{{ \App\Support\MoneyDisplay::format($purchase->price_usd, $purchase->denomination) }}</p>
                        </div>
                        <dl class="ds-purchase-meta">
                            <div>
                                <dt>Payment method</dt>
                                <dd>{{ $purchase->paymentMethodLabel() ?: 'Not recorded' }}</dd>
                            </div>
                            <div>
                                <dt>Token</dt>
                                <dd>{{ $purchase->currency_label ?: 'Not recorded' }}</dd>
                            </div>
                            <div>
                                <dt>Network</dt>
                                <dd>{{ $purchase->network ?: 'Not recorded' }}</dd>
                            </div>
                            <div>
                                <dt>Purchase reference</dt>
                                <dd>{{ $purchase->reference }}</dd>
                            </div>
                            @if($purchase->funding_source === \App\Models\PackagePurchase::FUNDING_WORKING_WALLET && $purchase->walletReservation)
                                <div>
                                    <dt>Funding source</dt>
                                    <dd>Working Wallet · {{ ucfirst($purchase->walletReservation->status) }}</dd>
                                </div>
                                <div>
                                    <dt>Reserved amount</dt>
                                    <dd>{{ \App\Support\MoneyDisplay::usdt($purchase->walletReservation->reserved_amount) }}</dd>
                                </div>
                            @endif
                            <div>
                                <dt>Request date</dt>
                                <dd>{{ optional($purchase->submitted_at)->timezone('Asia/Kolkata')->format('d M Y H:i') ?: 'Not recorded' }}</dd>
                            </div>
                            <div>
                                <dt>Approval date</dt>
                                <dd>{{ $purchase->status === \App\Models\PackagePurchase::APPROVED && $purchase->reviewed_at ? $purchase->reviewed_at->timezone('Asia/Kolkata')->format('d M Y H:i') : 'Not recorded' }}</dd>
                            </div>
                            @include('partials.package-roi-chart', ['chart' => \App\Support\PackageOfferChart::forPurchase($purchase)])
                            @php $entitlement = $entitlements[$purchase->id] ?? null; @endphp
                            @if($entitlement && ($entitlement['entitled'] ?? false))
                                <div>
                                    <dt>Snapshotted ROI</dt>
                                    <dd>
                                        Accrual {{ $entitlement['roi_daily'] }} USDT × {{ $entitlement['roi_days'] }} days
                                        @if(!empty($entitlement['income_term']['display_daily']))
                                            (display {{ $entitlement['income_term']['display_daily'] }} USDT/day)
                                        @endif
                                        · source {{ $entitlement['entitlement_source'] }}
                                    </dd>
                                </div>
                            @elseif($purchase->status === \App\Models\PackagePurchase::APPROVED)
                                <div>
                                    <dt>Snapshotted ROI</dt>
                                    <dd>No ROI entitlement on this purchase{{ !empty($entitlement['null_reason']) ? ' ('.$entitlement['null_reason'].')' : '' }}</dd>
                                </div>
                            @endif
                            @if($purchase->expires_at)
                                <div>
                                    <dt>Expiry date</dt>
                                    <dd>{{ $purchase->expires_at->timezone('Asia/Kolkata')->format('d M Y H:i') }}</dd>
                                </div>
                            @endif
                        </dl>
                        @if($purchase->rejection_reason)
                            <p class="ds-purchase-reason">{{ $purchase->rejection_reason }}</p>
                        @endif
                        <div class="ds-package-actions">
                            <x-ui.button href="{{ route('member.payments.show', $purchase) }}" variant="secondary" size="sm">View Details</x-ui.button>
                            @if($purchase->invoice)
                                <x-ui.button href="{{ route('member.invoices.show', $purchase->invoice) }}" size="sm">View Invoice</x-ui.button>
                            @endif
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
        {{ $purchases->links('pagination::bootstrap-5') }}
    @endif
</div>
@endsection

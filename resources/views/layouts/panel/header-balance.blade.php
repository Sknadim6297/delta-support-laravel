@if (! empty($headerBalance) && isset($headerBalance['amount']))
    <div
        class="pv-balance"
        title="{{ $headerBalance['hint'] ?? 'Withdrawable available balance' }}"
        aria-label="{{ ($headerBalance['label'] ?? 'Wallet Balance').': '.\App\Support\MoneyDisplay::dollar($headerBalance['amount']) }}"
    >
        <i class="ri-wallet-3-line" aria-hidden="true"></i>
        @if (($pvAudience ?? null) === 'member')
            <span class="pv-balance-label">Wallet Balance</span>
        @endif
        <strong>{{ \App\Support\MoneyDisplay::dollar($headerBalance['amount']) }}</strong>
    </div>
@endif

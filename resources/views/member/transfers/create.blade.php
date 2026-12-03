@extends('member.layouts.app')
@section('title', 'Transfer Funds')
@section('page-title', 'Transfer Funds')

@section('content')
<x-members.shell kicker="Earnings" lead="Send USDT from your wallet to another member (active or inactive). This stays inside Delta Support and does not broadcast a blockchain transaction. Package purchases are not made from this page.">
    @if ($errors->any())
        <x-ui.alert type="error">{{ $errors->first() }}</x-ui.alert>
    @endif

    @unless ($enabled)
        <x-ui.alert type="warning">Member transfers are disabled. No funds can be moved until an administrator turns the switch on.</x-ui.alert>
    @endunless

    @unless ($canSend)
        <x-ui.alert type="warning">This account cannot send a transfer.</x-ui.alert>
    @endunless

    <x-members.panel title="Available balance" subtitle="Open withdrawals and package reservations are already excluded.">
        <div class="ds-mm-stats">
            <article class="ds-mm-stat">
                <span>Available wallet balance</span>
                <strong>{{ \App\Support\MoneyDisplay::usdt($available) }}</strong>
                <small>Minimum {{ \App\Support\MoneyDisplay::usdt($settings->minimum_amount) }} · Maximum {{ \App\Support\MoneyDisplay::usdt($settings->maximum_amount) }} · Daily {{ \App\Support\MoneyDisplay::usdt($settings->daily_limit) }} · Admin fee {{ $settings->effectiveFeeLabel() }}</small>
            </article>
        </div>
    </x-members.panel>

    @if ($enabled && $canSend)
        <form method="POST" action="{{ route('member.transfers.review') }}" class="ds-mm-form">
            @csrf
            <x-members.panel title="Transfer details" subtitle="The receiver name is checked on the server. The next screen confirms the amount before anything moves.">
                <div class="ds-mm-fields">
                    <input type="hidden" name="source_wallet" value="wallet">
                    <label>
                        <span>Receiver member ID</span>
                        <input name="receiver_member_id" value="{{ old('receiver_member_id') }}" maxlength="32" autocomplete="off" required data-receiver-id>
                    </label>
                    <p id="receiver-check" role="status">Enter a member ID to verify the receiver name.</p>
                    <label>
                        <span>Transfer amount (USDT)</span>
                        <input name="amount" value="{{ old('amount') }}" inputmode="decimal" autocomplete="off" required>
                    </label>
                    <p class="ds-customer-note" data-transfer-breakdown>
                        Admin fee: {{ $settings->effectiveFeeLabel() }}. The receiver is credited the transfer amount. The fee is debited from your wallet and is not credited to the receiver.
                    </p>
                    <dl class="ds-roi-chart" data-fee-preview>
                        <div><dt>Transfer amount</dt><dd data-fee-amount>—</dd></div>
                        <div><dt>Admin charge</dt><dd data-fee-charge>—</dd></div>
                        <div><dt>Total debit</dt><dd data-fee-total>—</dd></div>
                        <div><dt>Recipient credit</dt><dd data-fee-credit>—</dd></div>
                    </dl>
                </div>
                <div class="ds-form-actions">
                    <button type="submit">Review transfer</button>
                    <a class="ds-btn ds-btn-secondary" href="{{ route('member.transfers.history') }}">Transfer History</a>
                </div>
            </x-members.panel>
        </form>
        <script>
            (function () {
                var amountInput = document.querySelector('input[name="amount"]');
                var feeType = @json($settings->fee_type ?: 'flat');
                var feeValue = @json((string) ($settings->fee_type === 'percent' ? $settings->fee_value : $settings->fee_amount));
                function money(value) {
                    var n = Math.round(Number(value) * 10000) / 10000;
                    if (!isFinite(n)) return '—';
                    return 'USDT ' + n.toFixed(4);
                }
                function renderFee() {
                    var raw = amountInput ? amountInput.value.trim() : '';
                    var amount = /^\d+(\.\d{1,4})?$/.test(raw) ? Number(raw) : NaN;
                    var charge = 0;
                    var nodes = {
                        amount: document.querySelector('[data-fee-amount]'),
                        charge: document.querySelector('[data-fee-charge]'),
                        total: document.querySelector('[data-fee-total]'),
                        credit: document.querySelector('[data-fee-credit]')
                    };
                    if (!isFinite(amount) || amount <= 0) {
                        Object.keys(nodes).forEach(function (key) { if (nodes[key]) nodes[key].textContent = '—'; });
                        return;
                    }
                    if (feeType === 'percent') {
                        charge = Math.round(amount * Number(feeValue) * 100) / 10000;
                    } else {
                        charge = Number(feeValue) || 0;
                    }
                    if (nodes.amount) nodes.amount.textContent = money(amount);
                    if (nodes.charge) nodes.charge.textContent = money(charge);
                    if (nodes.total) nodes.total.textContent = money(amount + charge);
                    if (nodes.credit) nodes.credit.textContent = money(amount);
                }
                if (amountInput) amountInput.addEventListener('input', renderFee);
                renderFee();
                var input = document.querySelector('[data-receiver-id]');
                var status = document.getElementById('receiver-check');
                if (!input || !status) return;
                var timer = null;
                input.addEventListener('input', function () {
                    window.clearTimeout(timer);
                    var value = input.value.trim();
                    if (value === '') {
                        status.textContent = 'Enter a member ID to verify the receiver name.';
                        return;
                    }
                    timer = window.setTimeout(function () {
                        fetch(@json(route('member.transfers.receiver')) + '?member_id=' + encodeURIComponent(value), {
                            headers: { 'Accept': 'application/json' }
                        }).then(function (response) {
                            return response.json().then(function (body) {
                                return { ok: response.ok, body: body };
                            });
                        }).then(function (result) {
                            status.textContent = result.ok && result.body.member_name
                                ? result.body.member_name + ' · ' + result.body.member_id
                                    + (result.body.status_label ? ' · ' + result.body.status_label : '')
                                : (result.body.message || 'No eligible member matches that ID.');
                        }).catch(function () {
                            status.textContent = 'The receiver name could not be checked. You can still review the transfer.';
                        });
                    }, 300);
                });
            }());
        </script>
    @endif
</x-members.shell>
@endsection

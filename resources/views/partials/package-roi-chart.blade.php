@if (! empty($chart))
    <section class="ds-roi-chart-block" aria-label="{{ $chart['heading'] }}">
        <h3 class="ds-roi-chart-heading">{{ $chart['heading'] }}</h3>
        @if (($chart['kind'] ?? '') === 'missing_entitlement')
            <p class="ds-roi-chart-note">{{ $chart['note'] }}</p>
        @else
            <dl class="ds-roi-chart">
                <div>
                    <dt>{{ $chart['daily_label'] }}</dt>
                    <dd>USDT {{ $chart['daily_amount'] }}</dd>
                </div>
                <div>
                    <dt>{{ $chart['monthly_label'] }}</dt>
                    <dd>USDT {{ $chart['monthly_amount'] }}</dd>
                </div>
                <div>
                    <dt>Duration</dt>
                    <dd>{{ $chart['days'] }} days</dd>
                </div>
                <div>
                    <dt>Total return</dt>
                    <dd>USDT {{ $chart['total_amount'] }}</dd>
                </div>
            </dl>
            @if (! empty($chart['marketing']))
                <p class="ds-roi-chart-note">Posted daily accrual is USDT {{ $chart['accrual_daily'] }}@if (! empty($chart['uses_exact_return'])) (final day adjusted to the total return)@endif.</p>
            @endif
            @if (($chart['wait_days'] ?? null) !== null)
                @if (($chart['wait_source'] ?? '') === 'legacy_default')
                    <p class="ds-roi-chart-note">ROI wait was not snapshotted on this purchase. The legacy default is {{ $chart['wait_days'] }} days after approval.</p>
                @else
                    <p class="ds-roi-chart-note">ROI starts {{ $chart['wait_days'] }} days after approval.</p>
                @endif
            @endif
            @if (($chart['commission_pool'] ?? null) !== null && ($chart['commission_days'] ?? null) !== null)
                <p class="ds-roi-chart-note">Level Income pool USDT {{ $chart['commission_pool'] }} for {{ $chart['commission_days'] }} days.@if (! empty($chart['commission_note'])) {{ $chart['commission_note'] }}@endif</p>
            @endif
            @if (! empty($chart['note']))
                <p class="ds-roi-chart-note">{{ $chart['note'] }}</p>
            @endif
        @endif
    </section>
@endif

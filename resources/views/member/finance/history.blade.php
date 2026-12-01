@extends('member.layouts.app')
@section('title', $kind === 'roi' ? 'My ROI History' : 'My Level Income History')
@section('page-title', $kind === 'roi' ? 'My ROI History' : 'My Level Income History')
@section('content')
<div class="ds-finance">
    @if ($kind === 'roi')
        <x-ui.alert type="info">Each row is the amount already posted for that date. It follows the purchase snapshot. Opening this page does not apply the current package offer and does not credit a wallet.</x-ui.alert>
    @endif
    <form class="ds-searchbar" method="GET">
        <input name="q" value="{{ request('q') }}" placeholder="Search reference" aria-label="Search your records">
        <button type="submit">Search</button>
        @if (request()->filled('q'))
            <a class="ds-btn ds-btn-secondary" href="{{ $kind === 'roi' ? route('member.income.roi') : route('member.income.level') }}">Reset</a>
        @endif
    </form>
    @include('partials.finance-history', ['kind' => $kind, 'rows' => $rows, 'audience' => 'member'])
</div>
@endsection

<section class="reports-metric mint" data-expense-live="available-balance-{{ $currency }}">
    <span class="reports-metric-icon"><i class="bi bi-wallet2" aria-hidden="true"></i></span>
    <div>
        <h3>{{ __('Money Available') }}</h3>
        <strong>{{ $currency === 'USD' ? '$' : '' }}{{ \App\Support\Money::display($availableBalance) }}</strong>
        <small>{{ $currency }} &middot; {{ __('All academic years') }}</small>
    </div>
</section>

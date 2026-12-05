<dialog id="teacher-salary-breakdown" class="salary-calculator d-print-none" aria-labelledby="teacher-salary-breakdown-title">
    <header class="salary-calculator-header">
        <i class="bi bi-calculator salary-calculator-icon" aria-hidden="true"></i>
        <div>
            <h2 id="teacher-salary-breakdown-title">{{ __('Salary Calculator') }}</h2>
            <p><span data-breakdown="teacher"></span> · <span data-breakdown="month"></span></p>
        </div>
    </header>
    <form method="dialog" class="salary-calculator-form">
        <dl class="salary-calculator-breakdown">
            <div><dt>{{ __('Hours per week') }}</dt><dd data-breakdown="weeklyHours"></dd></div>
            <div><dt>{{ __('Total hours') }}</dt><dd data-breakdown="monthHours"></dd></div>
        </dl>
        <div class="salary-calculator-total">
            <label for="teacher-salary-breakdown-pay">{{ __('Salary by time') }}</label>
            <output id="teacher-salary-breakdown-pay" data-breakdown="pay"></output>
            <p class="salary-calculator-formula" data-breakdown="formula"></p>
        </div>
        <div class="salary-calculator-actions">
            <button type="submit" class="btn btn-primary">{{ __('Close') }}</button>
        </div>
    </form>
</dialog>

@push('scripts')
<script src="{{ asset('js/teacher-salary-breakdown.js') }}?v={{ filemtime(public_path('js/teacher-salary-breakdown.js')) }}" defer></script>
@endpush

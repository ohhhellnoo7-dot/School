@extends('school.layout')
@section('title', __('Payment countdown'))
@section('finance-title', __('School Fees'))

@section('content')
@include('school.finance._nav', ['compactStudentPayment' => true])

<section class="panel payment-countdown">
    <div class="payment-countdown-header">
    <h2><i class="bi bi-calendar-check" aria-hidden="true"></i> {{ __('Payment countdown') }}</h2>
    @unless(request()->ajax())
    <form id="countdown-filters" method="get" action="{{ route('finance.payment-countdown') }}" class="row g-3 align-items-end">
        <div class="col-12 col-lg">
            <label class="form-label" for="countdown-search">{{ __('Student name or ID') }}</label>
            <div class="student-payment-search-form">
                <div>
                    <i class="bi bi-search" aria-hidden="true"></i>
                    <input class="form-control" id="countdown-search" name="search" type="search" maxlength="100" value="{{ $filters['search'] ?? '' }}" placeholder="{{ __('Search by name or ID') }}">
                </div>
            </div>
        </div>
        @foreach(['program' => [__('Program'), $programOptions], 'session' => [__('Session'), $sessionOptions]] as $field => [$label, $options])
            <div class="col-sm-6 col-md-auto">
                <label class="form-label" for="countdown-{{ $field }}">{{ $label }}</label>
                <select class="form-select" id="countdown-{{ $field }}" name="{{ $field }}">
                    <option value="">{{ $field === 'program' ? __('All programs') : __('All sessions') }}</option>
                    @foreach($options as $option)
                        <option value="{{ $option }}" @selected(($filters[$field] ?? null) === $option)>{{ __($option) }}</option>
                    @endforeach
                </select>
            </div>
        @endforeach
        <div class="col-md-auto d-flex align-items-center gap-2">
            <noscript><button class="btn btn-primary" type="submit">{{ __('Search') }}</button></noscript>
            <a id="countdown-clear" class="btn btn-outline-primary" href="{{ route('finance.payment-countdown') }}">{{ __('Clear') }}</a>
        </div>
    </form>
    @endunless
    <div id="countdown-status" class="visually-hidden small text-secondary" role="status"></div>
    </div>
    <div id="countdown-results" class="table-responsive">
        @fragment('payment-countdown-results')
        <table class="table align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col">{{ __('Student') }}</th>
                    <th scope="col">{{ __('Program') }}</th>
                    <th scope="col">{{ __('Session') }}</th>
                    <th scope="col">{{ __('Next payment date') }}</th>
                    <th scope="col">{{ __('Days remaining') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($programs as $row)
                    @php
                        $student = $row['student'];
                        $window = $row['coverage'];
                        $days = $window['daysLeft'] ?? null;
                    @endphp
                    <tr>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <a href="{{ route('students.show', $student) }}" aria-label="{{ __('View profile for :name', ['name' => $student->name]) }}">
                                    @include('school.partials.avatar', ['person' => $student, 'size' => 40])
                                </a>
                                <div>
                                    <a href="{{ route('finance.student-payment', ['student' => $student->id]) }}">{{ $student->name }}</a>
                                    <small class="d-block text-secondary">{{ $student->student_number }}</small>
                                </div>
                            </div>
                        </td>
                        <td>{{ $row['program'] }}</td>
                        <td>{{ $row['sessions']->map(fn ($session) => __($session))->join(', ') ?: '—' }}</td>
                        <td>{{ $window ? $window['end']->translatedFormat('d M Y') : '—' }}</td>
                        <td>
                            @if($days === null)
                                {{ __('No recorded coverage') }}
                            @else
                                <span class="badge {{ $days <= 5 ? 'text-bg-danger' : ($days <= 10 ? 'text-bg-warning' : 'text-bg-success') }}">
                                    {{ trans_choice(':count day|:count days', $days) }}
                                </span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5">{{ __('No student enrollments match your search.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
        @endfragment
    </div>
</section>
@endsection

@push('scripts')
<script>
(() => {
    const form = document.getElementById('countdown-filters');
    const results = document.getElementById('countdown-results');
    const status = document.getElementById('countdown-status');
    const search = document.getElementById('countdown-search');
    let timer;
    let pending;

    async function loadResults() {
        const request = new AbortController();
        pending = request;
        const url = new URL(form.action);
        for (const [field, value] of new FormData(form)) {
            if (value.trim()) url.searchParams.set(field, value.trim());
        }

        results.setAttribute('aria-busy', 'true');
        status.classList.add('visually-hidden');
        status.textContent = @json(__('Updating results…'));
        try {
            const response = await fetch(url, {
                headers: {'X-Requested-With': 'XMLHttpRequest'},
                signal: request.signal,
                cache: 'no-store',
            });
            if (!response.ok || response.redirected) throw new Error();
            const html = await response.text();
            if (request.signal.aborted) return;
            results.innerHTML = html;
            history.replaceState(history.state, '', url);
            status.textContent = @json(__('Results updated.'));
        } catch {
            if (!request.signal.aborted) {
                status.classList.remove('visually-hidden');
                status.textContent = @json(__('Could not update results. Try again.'));
            }
        } finally {
            if (pending === request) results.removeAttribute('aria-busy');
        }
    }

    function scheduleResults(delay = 0) {
        clearTimeout(timer);
        pending?.abort();
        timer = setTimeout(loadResults, delay);
    }

    search.addEventListener('input', event => {
        if (!event.isComposing) scheduleResults(250);
    });
    search.addEventListener('compositionend', () => scheduleResults(250));
    form.querySelectorAll('select').forEach(select => {
        select.addEventListener('change', () => scheduleResults());
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        scheduleResults();
    });
    document.getElementById('countdown-clear').addEventListener('click', event => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        search.value = '';
        form.querySelectorAll('select').forEach(select => { select.value = ''; });
        scheduleResults();
    });
})();
</script>
@endpush

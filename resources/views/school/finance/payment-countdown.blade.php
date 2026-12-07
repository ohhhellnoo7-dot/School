@extends('school.layout')
@section('title', __('Payment countdown'))
@section('finance-title', __('School Fees'))

@section('content')
@include('school.finance._nav', ['compactStudentPayment' => true])

<section class="panel payment-countdown">
    @php
        $statuses = ['pending' => __('Pending'), 'due' => __('Due today'), 'overdue' => __('Overdue'), 'unrecorded' => __('No coverage')];
        $nextDueLabel = $nextDue ? __('Next Due: :date', ['date' => $nextDue->translatedFormat('d M Y')]) : '';
    @endphp
    <div class="payment-countdown-header">
    <div class="payment-countdown-heading">
        <span class="countdown-heading-icon"><i class="bi bi-calendar-check" aria-hidden="true"></i></span>
        <div>
            <h2>{{ __('Payment Countdown') }}</h2>
            <p>{{ __('Track upcoming student payments and due dates.') }}</p>
        </div>
        <div class="countdown-heading-actions">
            <div class="countdown-select">
                <label class="visually-hidden" for="countdown-sort">{{ __('Sort by days remaining') }}</label>
                <i class="bi bi-arrow-down-up" aria-hidden="true"></i>
                <select class="form-select" id="countdown-sort" name="sort" form="countdown-filters">
                    <option value="">{{ __('Fewest days first') }}</option>
                    <option value="desc" @selected(($filters['sort'] ?? null) === 'desc')>{{ __('Most days first') }}</option>
                </select>
            </div>
            <span id="countdown-next-due" class="countdown-next-due" @if(!$nextDueLabel) hidden @endif>
                <i class="bi bi-calendar-check" aria-hidden="true"></i>
                <span>{{ $nextDueLabel }}</span>
            </span>
        </div>
    </div>
    @unless(request()->ajax())
    <form id="countdown-filters" method="get" action="{{ route('finance.payment-countdown') }}">
        <div class="countdown-search">
            <label class="visually-hidden" for="countdown-search">{{ __('Student name or ID') }}</label>
            <div class="student-payment-search-form">
                <div>
                    <i class="bi bi-search" aria-hidden="true"></i>
                    <input class="form-control" id="countdown-search" name="search" type="search" maxlength="100" value="{{ $filters['search'] ?? '' }}" placeholder="{{ __('Search by name or ID') }}">
                </div>
            </div>
        </div>
        @foreach([
            'program' => [__('Program'), __('All Programs'), 'layers', $programOptions->mapWithKeys(fn ($value) => [$value => __($value)])],
            'grade' => [__('Grade'), __('All Grades'), 'mortarboard', $gradeOptions->mapWithKeys(fn ($value) => [$value => __('Grade :grade', ['grade' => $value])])],
            'session' => [__('Session'), __('All Sessions'), 'calendar-event', $sessionOptions->mapWithKeys(fn ($value) => [$value => __($value)])],
            'status' => [__('Status'), __('All Statuses'), 'cash-stack', $statuses],
        ] as $field => [$label, $all, $icon, $options])
            <div class="countdown-select">
                <label class="visually-hidden" for="countdown-{{ $field }}">{{ $label }}</label>
                <i class="bi bi-{{ $icon }}" aria-hidden="true"></i>
                <select class="form-select" id="countdown-{{ $field }}" name="{{ $field }}">
                    <option value="">{{ $all }}</option>
                    @foreach($options as $value => $option)
                        <option value="{{ $value }}" @selected((string) ($filters[$field] ?? '') === (string) $value)>{{ $option }}</option>
                    @endforeach
                </select>
            </div>
        @endforeach
        <noscript><button class="btn btn-primary" type="submit">{{ __('Search') }}</button></noscript>
        <a id="countdown-clear" class="btn btn-outline-primary" href="{{ route('finance.payment-countdown') }}" aria-label="{{ __('Clear filters') }}" title="{{ __('Clear filters') }}"><i class="bi bi-x-lg" aria-hidden="true"></i></a>
    </form>
    @endunless
    <div id="countdown-results-status" class="visually-hidden small text-secondary" role="status"></div>
    </div>
    <div id="countdown-results" class="table-responsive">
        @fragment('payment-countdown-results')
        <table class="table align-middle mb-0" data-next-due="{{ $nextDueLabel }}">
            <thead>
                <tr>
                    <th scope="col">#</th>
                    <th scope="col">{{ __('Student') }}</th>
                    <th scope="col">{{ __('Program') }}</th>
                    <th scope="col">{{ __('Grade') }}</th>
                    <th scope="col">{{ __('Session') }}</th>
                    <th scope="col">{{ __('Next payment date') }}</th>
                    <th scope="col">{{ __('Days remaining') }}</th>
                    <th scope="col">{{ __('Status') }}</th>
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
                        <td><span class="countdown-row-number">{{ $loop->iteration }}</span></td>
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
                        <td><span class="countdown-pill countdown-program" data-program="{{ strtolower($row['program']) }}"><i class="bi bi-book" aria-hidden="true"></i>{{ __($row['program']) }}</span></td>
                        <td>{{ $row['grades']->map(fn ($grade) => __('Grade :grade', ['grade' => $grade]))->join(', ') ?: '—' }}</td>
                        <td>
                            @forelse($row['sessions'] as $session)
                                <span class="countdown-session" data-session="{{ strtolower($session) }}"><i class="bi bi-{{ $session === 'Afternoon' ? 'sun-fill' : 'moon-stars-fill' }}" aria-hidden="true"></i>{{ __($session) }}</span>
                            @empty
                                —
                            @endforelse
                        </td>
                        <td class="countdown-date">
                            @if($window)
                                <i class="bi bi-calendar-check" aria-hidden="true"></i> {{ $window['end']->translatedFormat('d M Y') }}
                            @else
                                —
                            @endif
                        </td>
                        <td>
                            @if($days === null)
                                {{ __('No recorded coverage') }}
                            @else
                                <span class="badge countdown-pill {{ $days <= 5 ? 'text-bg-danger' : ($days <= 10 ? 'text-bg-warning' : 'text-bg-success') }}">
                                    <i class="bi bi-clock" aria-hidden="true"></i>
                                    {{ trans_choice(':count day|:count days', $days) }}
                                </span>
                            @endif
                        </td>
                        <td><span class="countdown-pill countdown-status-pill" data-status="{{ $row['status'] }}"><i class="bi bi-{{ $row['status'] === 'pending' ? 'hourglass-split' : 'info-circle' }}" aria-hidden="true"></i>{{ $statuses[$row['status']] }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center">{{ __('No student enrollments match your search.') }}</td></tr>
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
    const status = document.getElementById('countdown-results-status');
    const search = document.getElementById('countdown-search');
    const nextDue = document.getElementById('countdown-next-due');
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
            const nextDueLabel = results.querySelector('table').dataset.nextDue;
            nextDue.querySelector('span').textContent = nextDueLabel;
            nextDue.hidden = !nextDueLabel;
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
    const selects = Array.from(form.elements).filter(control => control.matches('select'));
    selects.forEach(select => {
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
        selects.forEach(select => { select.value = ''; });
        scheduleResults();
    });
})();
</script>
@endpush

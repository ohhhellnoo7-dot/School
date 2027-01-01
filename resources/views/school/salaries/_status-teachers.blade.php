@php
    $nameFilter = mb_strtolower(trim((string) request('search')));
    $matchingTeachers = $statusTeachers->filter(fn ($teacher) => $nameFilter === ''
        || str_contains(mb_strtolower($teacher->name), $nameFilter)
        || str_contains(mb_strtolower($teacher->profile_number ?? ''), $nameFilter));
@endphp
<dialog class="payroll-status-dialog payroll-surface" id="payroll-status-{{ $status }}" aria-labelledby="payroll-status-{{ $status }}-title" @if($status === 'unrecorded' && request()->boolean('unrecorded')) data-open-payroll-status @endif>
    <header class="d-flex align-items-center justify-content-between gap-3 mb-3">
        <h2 class="fs-5 mb-0" id="payroll-status-{{ $status }}-title">{{ $status === 'unrecorded' ? __('Salary :month', ['month' => $month->format('F Y')]) : $label.' ? '.$month->format('F Y') }}</h2>
        <form method="dialog">
            <button class="btn-close" aria-label="{{ __('Close') }}" autofocus></button>
        </form>
    </header>
    @if($status === 'unrecorded')
        <form method="get" data-payroll-status-month action="{{ route('employee-salaries.index') }}" class="d-flex flex-wrap gap-2 align-items-end mb-3">
            <input type="hidden" name="unrecorded" value="1">
            <label>{{ __('Salary month') }}
                <input type="month" name="month" class="form-control" value="{{ $month->format('Y-m') }}" max="{{ today()->format('Y-m') }}" required>
            </label>
            <button type="submit" class="btn btn-outline-primary">{{ __('Show') }}</button>
            <a class="btn btn-outline-secondary" data-load-payroll-status href="{{ route('employee-salaries.index', ['month' => $month->copy()->subMonthNoOverflow()->format('Y-m'), 'unrecorded' => 1]) }}">{{ $month->copy()->subMonthNoOverflow()->format('F Y') }}</a>
        </form>
    @endif
    @if($matchingTeachers->isEmpty())
        <p class="mb-0">{{ __('No teachers in this group match the current search.') }}</p>
    @else
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th scope="col">{{ __('Teacher') }}</th><th scope="col">{{ __('Program') }}</th><th scope="col">{{ __('Sessions') }}</th>@if($status === 'unrecorded')<th scope="col">{{ __(':month net salary', ['month' => $earningMonth->format('F Y')]) }}</th><th scope="col">{{ __('Action') }}</th>@endif</tr></thead>
                <tbody>
                    @foreach($matchingTeachers as $teacher)
                        @php
                            $profile = $statusProfiles->get($teacher->id);
                            $sessions = match ($profile?->day_sessions) {
                                2 => [__('Morning'), __('Afternoon')],
                                1 => [__('Daytime')],
                                default => [],
                            };
                            if ($profile?->evening_sessions) $sessions[] = __('Evening');
                        @endphp
                        <tr>
                            <td><a href="{{ route('teacher-management.show', $teacher) }}">{{ $teacher->name }}</a></td>
                            <td>{{ collect($teacher->teachingPrograms())->map(fn ($program) => __($program))->join(', ') ?: __('Not set') }}</td>
                            <td>
                                @forelse($teacher->teacher_session_programs ?? [] as $slot => $assignment)
                                    <div>{{ __(match ($slot) { 'evening_1' => 'Evening 1', 'evening_2' => 'Evening 2', default => $slot }) }} · {{ __($assignment['program']) }}</div>
                                @empty
                                    {{ implode(', ', $sessions) ?: __('Not set') }}
                                @endforelse
                            </td>
                            @if($status === 'unrecorded')
                                @php($amount = $unrecordedAmounts->get($teacher->id))
                                <td class="text-nowrap">{{ $amount === null ? __('Not set') : '$'.\App\Support\Money::decimal($amount) }}</td>
                                <td>
                                    @if($payableTeachers->has($teacher->id))
                                        <details data-previous-salary
                                            data-url="{{ route('employee-salaries.show', ['teacher' => $teacher, 'month' => $month->format('Y-m')]) }}">
                                            <summary class="btn btn-sm btn-primary">{{ __('Pay') }}</summary>
                                        </details>
                                    @endif
                                </td>
                            @endif
                        </tr>
                        @if($status === 'unrecorded' && $payableTeachers->has($teacher->id))
                            <tr class="payroll-inline-payment-row" hidden>
                                <td colspan="5"><div data-previous-salary-content aria-live="polite"></div></td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</dialog>

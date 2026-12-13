<div data-student-payment-results role="region" aria-label="{{ __('Matching students') }}">
    @if($hasSearch)
        @forelse($students->take(30) as $result)
            <a href="{{ route('finance.student-payment', ['student' => $result->id]) }}#student-payment-quote"
                class="student-payment-result rounded-3 d-flex align-items-center gap-2 text-reset text-decoration-none">
                @include('school.partials.avatar', ['person' => $result, 'size' => 38])
                <div>
                    <strong>{{ $result->name }}</strong> <span class="small text-secondary">{{ $result->student_number }}</span>
                    <ul class="list-unstyled small mb-0">
                        @forelse($result->studyClasses as $class)
                            <li>{{ $class->program }} · {{ $class->name }} {{ $class->section }} · {{ __('Level') }} {{ \App\Services\StudentTuitionPayment::level($class) ?? '—' }} · {{ $class->session }}</li>
                        @empty
                            <li>{{ __('No program enrollment') }}</li>
                        @endforelse
                    </ul>
                </div>
            </a>
        @empty
            <p class="text-secondary mb-0">{{ __('No matching active students.') }}</p>
        @endforelse
        @if($students->count() > 30)
            <p class="text-secondary mb-0">{{ __('Showing 30 matches. Type more of the name to narrow the list.') }}</p>
        @endif
    @endif
</div>

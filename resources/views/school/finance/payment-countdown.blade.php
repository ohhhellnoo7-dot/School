@extends('school.layout')
@section('title', __('Payment countdown'))
@section('finance-title', __('School Fees'))

@section('content')
@include('school.finance._nav', ['compactStudentPayment' => true])

<section class="panel">
    <h2>{{ __('Payment countdown') }}</h2>
    <form method="get" action="{{ route('finance.payment-countdown') }}" class="row g-3 align-items-end mb-3">
        <div class="col-md">
            <label class="form-label" for="countdown-search">{{ __('Student name or ID') }}</label>
            <input class="form-control" id="countdown-search" name="search" type="search" maxlength="100" value="{{ $filters['search'] ?? '' }}">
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
        <div class="col-md-auto d-flex gap-2">
            <button class="btn btn-primary" type="submit">{{ __('Search') }}</button>
            <a class="btn btn-outline-primary" href="{{ route('finance.payment-countdown') }}">{{ __('Clear') }}</a>
        </div>
    </form>
    <div class="table-responsive">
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
    </div>
</section>
@endsection

@extends('school.layout')
@section('title', __('Payment countdown'))
@section('finance-title', __('School Fees'))

@section('content')
@include('school.finance._nav', ['compactStudentPayment' => true])

<section class="panel">
    <h2>{{ __('Payment countdown') }}</h2>
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col">{{ __('Student') }}</th>
                    <th scope="col">{{ __('Program') }}</th>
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
                    <tr><td colspan="4">{{ __('No active student enrollments found.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection

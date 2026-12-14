@extends('school.layout')
@section('title', __('Grade 12 graduation history'))
@push('styles')
<link rel="stylesheet" href="{{ asset('css/promotions.css') }}?v={{ filemtime(public_path('css/promotions.css')) }}">
@endpush
@section('content')
<section id="promotion" class="pr-history">
    <header class="pr-hero flex-wrap">
        <span class="pr-cap"><i class="bi bi-mortarboard-fill"></i></span>
        <div>
            <h1>{{ __('Grade 12 graduation history') }}</h1>
            <p>{{ __('Choose a graduation year to see who completed Grade 12.') }}</p>
        </div>
        <a class="ms-auto btn btn-outline-primary rounded-pill" href="{{ route('promotions.index', $program ? ['program' => $program] : []) }}">
            <i class="bi bi-arrow-left me-2"></i>{{ __('Student Promotion') }}
        </a>
    </header>
    @if($programs->isNotEmpty())
        <nav class="pr-programs" aria-label="{{ __('Program') }}">
            <a href="{{ route('promotions.graduates', ['year' => $year]) }}" @if(!$program) aria-current="page" @endif>{{ __('All programs') }}</a>
            @foreach($programs as $option)
                <a href="{{ route('promotions.graduates', ['program' => $option, 'year' => $year]) }}" @if($program === $option) aria-current="page" @endif>
                    @include('school.partials.program-landmark')
                </a>
            @endforeach
        </nav>
    @endif
    <nav class="pr-programs" aria-label="{{ __('Graduation year') }}">
        @foreach($years as $option => $total)
            <a href="{{ route('promotions.graduates', ['year' => $option, 'program' => $program]) }}" @if($year === $option) aria-current="page" @endif>
                <i class="bi bi-calendar3"></i>{{ $option }} ({{ $total }})
            </a>
        @endforeach
    </nav>
    <div class="pr-panel">
        <h2 class="h5 fw-bold m-3">{{ __('Grade 12') }} &middot; {{ __('Class of :year', ['year' => $year]) }} ({{ $graduates->total() }})</h2>
        @if($graduates->isEmpty())
            <p class="p-3">{{ __('No graduations recorded for this year. Grade 12 students appear here automatically when they graduate through Student Promotion.') }}</p>
        @else
            <div class="pr-scroll" role="region" tabindex="0" aria-label="{{ __('Graduation records') }}">
                <table>
                    <thead><tr>
                        <th>#</th><th>{{ __('Student') }}</th><th>{{ __('Program') }}</th>
                        <th>{{ __('Class') }}</th><th>{{ __('Session') }}</th>
                        <th>{{ __('Academic year') }}</th><th>{{ __('Graduated') }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach($graduates as $record)
                        <tr>
                            <td>{{ $graduates->firstItem() + $loop->index }}</td>
                            <td><div class="pr-student"><span>{{ $record->snapshot['name'] ?? $record->name }}<small>{{ $record->snapshot['number'] ?? $record->student_number }}</small></span></div></td>
                            <td>{{ $record->program }}</td>
                            <td><span class="pr-pill current">{{ $record->snapshot['class'] ?? __('Grade 12') }}</span></td>
                            <td>{{ $record->snapshot['sessions'] ?? '–' }}</td>
                            <td>{{ $record->academic_year }}</td>
                            <td><span class="pr-pill advance">{{ $record->date }}</span></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            {{ $graduates->links() }}
        @endif
    </div>
</section>
@endsection

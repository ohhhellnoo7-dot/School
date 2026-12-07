@extends('school.layout')
@section('title', __('My Homeroom'))

@push('styles')
<link rel="stylesheet" href="{{ asset('css/homeroom.css') }}?v={{ filemtime(public_path('css/homeroom.css')) }}">
@endpush

@section('content')
<div class="homeroom-page">
    <header class="homeroom-hero">
        <a class="btn btn-sm btn-light" href="{{ route('class-groups.index') }}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>{{ __('Back to Classes') }}</a>
        <h1><span class="homeroom-heading-icon"><i class="bi bi-house-door-fill" aria-hidden="true"></i></span>{{ __('My Homeroom') }}</h1>
        @include('school.classrooms._teacher-room-switch', ['familyRoomView' => false])
    </header>

    @forelse($homerooms as $homeroom)
        @php($isSelected = $selectedSession?->class_group_id === $homeroom->id)
        <section class="homeroom-summary" aria-labelledby="homeroom-class-{{ $homeroom->id }}">
            <div class="homeroom-class">
                <span class="homeroom-class-icon"><i class="bi bi-mortarboard" aria-hidden="true"></i></span>
                <div>
                    <h2 id="homeroom-class-{{ $homeroom->id }}">{{ $homeroom->name }}</h2>
                    <span>{{ __('Grade :grade', ['grade' => $homeroom->grade]) }}{{ $homeroom->section ? ' '.$homeroom->section : '' }}</span>
                </div>
            </div>
            <div class="homeroom-sessions">
                @forelse($homeroom->sessions as $session)
                    @php($sessionIcon = match ($session->session) { 'Morning' => 'sun', 'Afternoon' => 'cloud-sun', 'Evening' => 'moon-stars', default => 'clock' })
                    <a href="{{ route('classrooms.homeroom', ['session' => $session->id]) }}#homeroom-roster"
                        @class(['homeroom-session', 'is-selected' => $selectedSession?->is($session)])
                        @if($selectedSession?->is($session)) aria-current="true" @endif>
                        <i class="bi bi-{{ $sessionIcon }}" aria-hidden="true"></i>
                        <span><strong>{{ __($session->session) }}</strong><small>{{ substr($session->starts_at, 0, 5) }} &ndash; {{ substr($session->ends_at, 0, 5) }}</small></span>
                    </a>
                @empty
                    <span>{{ __('No sessions assigned yet.') }}</span>
                @endforelse
            </div>
            <div class="homeroom-classroom">
                <img src="{{ asset('images/classroom-card.webp') }}" alt="" width="1672" height="941">
                @if($isSelected && $roomNumbers->isNotEmpty())
                    <span><i class="bi bi-geo-alt" aria-hidden="true"></i>{{ trans_choice('Classroom :rooms|Classrooms :rooms', $roomNumbers->count(), ['rooms' => $roomNumbers->join(', ')]) }}</span>
                @endif
            </div>
        </section>

        @if($isSelected)
            <section id="homeroom-roster" class="homeroom-roster" aria-labelledby="homeroom-roster-title">
                <div class="homeroom-roster-heading">
                    <h3 id="homeroom-roster-title"><i class="bi bi-people" aria-hidden="true"></i>{{ __(':session student roster', ['session' => __($selectedSession->session)]) }}</h3>
                    <span class="homeroom-count"><i class="bi bi-people-fill" aria-hidden="true"></i>{{ trans_choice(':count student|:count students', $students->count()) }}</span>
                </div>
                @if($students->isEmpty())
                    <p class="p-3 mb-0">{{ __('No active students are enrolled in this session.') }}</p>
                @else
                    <div class="table-responsive">
                        <table class="homeroom-table">
                            <thead><tr><th scope="col">#</th><th scope="col">{{ __('Name') }}</th><th scope="col">{{ __('Gender') }}</th><th scope="col">{{ __('Profile ID') }}</th><th scope="col"><span class="visually-hidden">{{ __('Actions') }}</span></th></tr></thead>
                            <tbody>
                                @foreach($students as $student)
                                    @php($canViewProfile = $viewableProfiles->has($student->id))
                                    <tr>
                                        <td>{{ $loop->iteration }}</td>
                                        <th scope="row">
                                            <div class="homeroom-student">
                                                @include('school.partials.avatar', [
                                                    'person' => $student,
                                                    'photoUrl' => $canViewProfile ? $student->profile_photo_url : \App\Support\DefaultAvatar::url('student', $student->gender),
                                                    'size' => 36,
                                                ])
                                                @if($canViewProfile)
                                                    <a href="{{ route('students.show', $student) }}">{{ $student->name }}</a>
                                                @else
                                                    <span>{{ $student->name }}</span>
                                                @endif
                                            </div>
                                        </th>
                                        <td>
                                            <span class="homeroom-gender" data-gender="{{ $student->gender }}">
                                                @if(in_array($student->gender, ['male', 'female'], true))
                                                    <i class="bi bi-gender-{{ $student->gender }}" aria-hidden="true"></i>
                                                @endif
                                                {{ $student->gender ? __(ucfirst($student->gender)) : __('Not provided') }}
                                            </span>
                                        </td>
                                        <td>{{ $student->student_number }}</td>
                                        <td>
                                            @if($canViewProfile)
                                                <a class="homeroom-profile-action" href="{{ route('students.show', $student) }}" aria-label="{{ __('View profile for :name', ['name' => $student->name]) }}"><i class="bi bi-three-dots" aria-hidden="true"></i></a>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @endif
    @empty
        <p class="homeroom-summary mb-0">{{ __('You don�t have an assigned homeroom yet.') }}</p>
    @endforelse
</div>
@endsection

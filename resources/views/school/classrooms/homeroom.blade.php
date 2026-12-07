@extends('school.layout')
@section('title', __('My homeroom'))

@section('content')
<div class="page-heading">
    <div>
        <a class="btn btn-sm btn-outline-secondary mb-2" href="{{ route('class-groups.index') }}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>{{ __('Back to Classes') }}</a>
        <h1>{{ __('My homeroom') }}</h1>
        @include('school.classrooms._teacher-room-switch', ['familyRoomView' => false])
    </div>
</div>

<div class="d-grid gap-3">
    @forelse($homerooms as $homeroom)
        <article class="panel">
            <div class="panel-header">
                <h2>{{ $homeroom->name }}</h2>
                <span class="badge text-bg-light">{{ __($homeroom->program) }}</span>
            </div>
            <div class="panel-body">
                <p @class(['mb-0' => $homeroom->sessions->isEmpty()])>
                    {{ __('Grade :grade', ['grade' => $homeroom->grade]) }}{{ $homeroom->section ? ' '.$homeroom->section : '' }}
                </p>
                @if($homeroom->sessions->isNotEmpty())
                    <ul class="list-unstyled d-flex flex-wrap gap-2 mb-0">
                        @foreach($homeroom->sessions as $session)
                            <li>
                                <a href="{{ route('classrooms.homeroom', ['session' => $session->id]) }}#homeroom-roster"
                                    @class(['btn btn-sm', 'btn-primary' => $selectedSession?->is($session), 'btn-outline-primary' => !$selectedSession?->is($session)])
                                    @if($selectedSession?->is($session)) aria-current="true" @endif>
                                    {{ __($session->session) }} &middot; {{ substr($session->starts_at, 0, 5) }}–{{ substr($session->ends_at, 0, 5) }}
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
            @if($selectedSession?->class_group_id === $homeroom->id)
                <section id="homeroom-roster" aria-labelledby="homeroom-roster-title" style="scroll-margin-top: 105px">
                    <div class="panel-header">
                        <h3 id="homeroom-roster-title" class="h6 mb-0">{{ __(':session student roster', ['session' => __($selectedSession->session)]) }}</h3>
                        <span class="badge text-bg-light">{{ trans_choice(':count student|:count students', $students->count()) }}</span>
                    </div>
                    @if($students->isEmpty())
                        <p class="panel-body mb-0">{{ __('No active students are enrolled in this session.') }}</p>
                    @else
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead><tr><th scope="col">{{ __('Name') }}</th><th scope="col">{{ __('Gender') }}</th><th scope="col">{{ __('Profile ID') }}</th></tr></thead>
                                <tbody>
                                    @foreach($students as $student)
                                        <tr>
                                            <td>
                                                <div class="d-flex align-items-center gap-2">
                                                    @include('school.partials.avatar', [
                                                        'person' => $student,
                                                        'photoUrl' => $viewableProfiles->has($student->id)
                                                            ? $student->profile_photo_url
                                                            : \App\Support\DefaultAvatar::url('student', $student->gender),
                                                        'size' => 40,
                                                    ])
                                                    @if($viewableProfiles->has($student->id))
                                                        <a href="{{ route('students.show', $student) }}">{{ $student->name }}</a>
                                                    @else
                                                        <span>{{ $student->name }}</span>
                                                    @endif
                                                </div>
                                            </td>
                                            <td>{{ $student->gender ? __(ucfirst($student->gender)) : __('Not provided') }}</td>
                                            <td>{{ $student->student_number }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </section>
            @endif
        </article>
    @empty
        <p class="panel p-4 mb-0">{{ __('You don’t have an assigned homeroom yet.') }}</p>
    @endforelse
</div>
@endsection

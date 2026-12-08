@if(auth()->user()->role === 'parent')
    @include('school.timetables._parent-lesson')
@else
@php($mutedSubject = !empty($subjectSearch) && $entry->subject?->name !== $subjectSearch)
@php($showLessonDetails = $showLessonDetails ?? false)
@php($isClassTimetableReference = isset($classTimetableLessonIds[$entry->id]))
<article data-lesson-id="{{ $entry->id }}" class="shared-lesson {{ $mutedSubject ? 'lesson-other-subject' : '' }} {{ \App\Services\TeacherManagementService::duration($entry->starts_at,$entry->ends_at) === 120 ? 'two-hour-entry' : '' }}">
@if($mutedSubject)<span class="lesson-other-subject-label">{{ __('Busy · Other subject') }}</span>@endif
<strong class="shared-lesson-title"><i class="bi bi-{{ $entry->isRelaxation() ? 'cup-hot' : 'book' }}" aria-hidden="true"></i><span>@if($showLessonDetails && !$entry->isRelaxation()){{ __('Subject') }}: @endif{{ $entry->isRelaxation() ? __('Relaxation Period') : ($entry->subject?->name ?? __('Missing subject')) }}</span></strong>
@if($continuation ?? false)<span class="lesson-continuation">{{ __('Continued lesson') }}</span>@endif
@if(!($continuation ?? false) && isset($previousSubjects[$entry->id]))
    <span class="lesson-continuation">{{ __('Previously :subject', ['subject' => $previousSubjects[$entry->id]]) }}</span>
@endif
<p><i class="bi bi-clock" aria-hidden="true"></i><span>@if($showLessonDetails)<b>{{ __('Time') }}:</b> @endif{{ __($entry->day) }} {{ substr($entry->starts_at,0,5) }}–{{ substr($entry->ends_at,0,5) }}</span></p>
<p><i class="bi bi-journal" aria-hidden="true"></i><span>
@if($showLessonDetails && $entry->schoolClass)
    <b>{{ __('Class') }}:</b> {{ trim($entry->schoolClass->name.' '.$entry->schoolClass->section) }}
@else
    {{ $entry->schoolClass?->label }}
@endif
</span></p>
@if($showLessonDetails)
    @if($entry->schoolClass?->program)<p><i class="bi bi-layers" aria-hidden="true"></i><span><b>{{ __('Program') }}:</b> {{ __($entry->schoolClass->program) }}</span></p>@endif
    @if($entry->schoolClass?->session)<p><i class="bi bi-clock-history" aria-hidden="true"></i><span><b>{{ __('Session') }}:</b> {{ __($entry->schoolClass->session) }}</span></p>@endif
@endif
@if($isClassTimetableReference)
    <p><i class="bi bi-calendar-week" aria-hidden="true"></i><span>{{ __('Class timetable') }}</span></p>
@else
    <p><i class="bi bi-person" aria-hidden="true"></i><span>@if($showLessonDetails && !$entry->isRelaxation())<b>{{ __('Teacher') }}:</b> @endif{{ $entry->isRelaxation() ? __('Room reserved for cohort · No teacher-led lesson') : ($entry->teacher?->name ?? __('Missing teacher')) }}</span></p>
@endif
@if(auth()->user()->role === 'student' || $isClassTimetableReference)
    @if($room = $entry->classroom?->room_number ?? $entry->room)
        <p class="shared-lesson-room"><i class="bi bi-geo-alt-fill" aria-hidden="true"></i><span>{{ __('Room :number', ['number' => $room]) }}</span></p>
    @endif
@else
@php($assignmentIssue = $roomIssues[$entry->id] ?? app(\App\Services\SchoolRoomAssignmentRepair::class)->describe($entry))
@if($entry->classroom)<p class="shared-lesson-room"><i class="bi bi-geo-alt-fill" aria-hidden="true"></i><span>{{ __('Room') }} {{ $entry->classroom->room_number }}</span></p>@else<p class="text-danger">Room assignment needs review.</p><p>Recorded room: {{ $entry->room }}</p>@endif
@if($assignmentIssue['needs_repair'] || $assignmentIssue['issues'])<p class="text-danger">{{ $assignmentIssue['reason'] }}</p>@if(auth()->user()->role === 'administrator')<a href="{{ route('timetables.rooms.review',['lesson'=>$entry->id]) }}">Fix Room</a>@endif @endif
@if($entry->room_change_reason)<p>Room change: {{ $entry->room_change_reason }}</p>@endif
@if($entry->classroom && !in_array(\App\Services\RoomLessonService::roomKey($entry->room), [\App\Services\RoomLessonService::roomKey($entry->classroom->room_number),\App\Services\RoomLessonService::roomKey($entry->classroom->name)], true))<p class="text-danger">Room label mismatch: recorded {{ $entry->room }}. Administrator correction required.</p>@endif
@if(auth()->user()->role === 'administrator')<a href="{{ route('timetables.lessons.edit',$entry) }}">Edit lesson</a>@endif
@endif
</article>
@endif

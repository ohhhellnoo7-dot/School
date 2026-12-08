<nav class="d-flex gap-2 flex-wrap" aria-label="{{ __('Classroom view') }}">
    <a href="{{ route('classrooms.index') }}#classroom-view" class="btn {{ $familyRoomView || request()->routeIs('classrooms.homeroom') ? 'btn-outline-primary' : 'btn-primary' }}" @unless($familyRoomView || request()->routeIs('classrooms.homeroom')) aria-current="page" @endunless><i class="bi bi-people me-1" aria-hidden="true"></i>{{ __('Student classrooms') }}</a>
    <a href="{{ route('classrooms.index', ['my_children' => 1]) }}#classroom-view" class="btn {{ $familyRoomView ? 'btn-primary' : 'btn-outline-primary' }}" @if($familyRoomView) aria-current="page" @endif><i class="bi bi-person-heart me-1" aria-hidden="true"></i>{{ __('My children’s classrooms') }}</a>
    @php($homeroomOptions = $homerooms ?? \App\Models\ClassGroup::currentHomeroomsFor(auth()->user())->with('sessions')->orderBy('grade')->orderBy('section')->orderBy('name')->get())
    @php($englishClasses = $englishClasses ?? app(\App\Services\TeachingAttendance::class)->englishClassroomOptions(auth()->user())->orderBy('session')->orderBy('name')->orderBy('section')->get())
    <div class="dropdown">
        <button type="button" class="btn {{ request()->routeIs('classrooms.homeroom') ? 'btn-primary' : 'btn-outline-primary' }} dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-house-door me-1" aria-hidden="true"></i>{{ __('My homeroom') }}
        </button>
        <ul class="dropdown-menu overflow-auto" style="max-height: min(26rem, 65vh)">
            @forelse($homeroomOptions as $homeroomOption)
                <li><span class="dropdown-header text-wrap">{{ $homeroomOption->name }}{{ $homeroomOption->section && !str_ends_with($homeroomOption->name, ' '.$homeroomOption->section) ? ' '.$homeroomOption->section : '' }} &middot; {{ __($homeroomOption->program) }}</span></li>
                @forelse($homeroomOption->sessions as $sessionOption)
                    <li>
                        <a data-homeroom-switch @class(['dropdown-item', 'active' => ($selectedSession ?? null)?->is($sessionOption)])
                            href="{{ route('classrooms.homeroom', ['session' => $sessionOption->id]) }}#homeroom-roster"
                            @if(($selectedSession ?? null)?->is($sessionOption)) aria-current="true" @endif>
                            {{ __($sessionOption->session) }} &middot; {{ substr($sessionOption->starts_at, 0, 5) }}–{{ substr($sessionOption->ends_at, 0, 5) }}
                        </a>
                    </li>
                @empty
                    <li><span class="dropdown-item-text text-secondary">{{ __('No sessions assigned yet.') }}</span></li>
                @endforelse
            @empty
                <li><span class="dropdown-item-text text-secondary">{{ __('You don’t have an assigned homeroom yet.') }}</span></li>
            @endforelse
            @if($englishClasses->isNotEmpty())
                @if($homeroomOptions->isNotEmpty())<li><hr class="dropdown-divider"></li>@endif
                <li><span class="dropdown-header">{{ __('English classes') }}</span></li>
                @foreach($englishClasses as $teachingClass)
                    <li>
                        <a data-homeroom-switch @class(['dropdown-item text-wrap', 'active' => ($selectedTeachingClass ?? null)?->is($teachingClass)])
                            href="{{ route('classrooms.homeroom', ['teaching_class' => $teachingClass->id]) }}#homeroom-roster"
                            @if(($selectedTeachingClass ?? null)?->is($teachingClass)) aria-current="true" @endif>
                            {{ collect([$teachingClass->grade_section, __($teachingClass->program ?? ''), __($teachingClass->session ?? '')])->filter()->join(' · ') }}
                        </a>
                    </li>
                @endforeach
            @endif
        </ul>
    </div>
</nav>

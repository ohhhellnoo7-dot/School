<form class="class-record-filters">
    <input type="hidden" name="academic_year" value="{{ $filters['academic_year'] }}">
    @foreach([
        'program' => [__('Program'), __('All programs'), $classes->pluck('program')->filter()->unique()->sort()],
        'grade' => [__('Grade'), __('All grades'), $classes->pluck('classGroup.grade')->filter()->unique()->sort(SORT_NATURAL)],
        'session' => [__('Session'), __('All sessions'), $classes->pluck('session')->filter()->unique()->sort()],
    ] as $name => [$label, $placeholder, $choices])
        <label>{{ $label }}
            <select name="{{ $name }}" class="form-select">
                <option value="">{{ $placeholder }}</option>
                @foreach($choices as $choice)
                    <option value="{{ $choice }}" @selected(($filters[$name] ?? '') === (string) $choice)>{{ __((string) $choice) }}</option>
                @endforeach
            </select>
        </label>
    @endforeach
    <label>{{ __('Classroom') }}
        <select name="classroom" class="form-select">
            <option value="">{{ __('All classrooms') }}</option>
            @foreach($rooms as $room)
                <option value="{{ $room->id }}" @selected((int) ($filters['classroom'] ?? 0) === $room->id)>{{ $room->room_number }}</option>
            @endforeach
        </select>
    </label>
    <label>{{ __('Class and cohort') }}
        <select name="class" class="form-select" @disabled($matching->isEmpty())>
            @forelse($matching as $class)
                <option value="{{ $class->id }}" @selected($selectedClass->is($class))>{{ $class->label }}</option>
            @empty
                <option value="">{{ __('No matching classes') }}</option>
            @endforelse
        </select>
    </label>
</form>
@if($selectedClass)
    <div class="class-record-week">
        <div class="class-record-days" role="group" aria-label="{{ __('Day') }}">
            @foreach($days as $day)
                <button type="button" class="btn btn-outline-secondary" data-record-day="{{ $day }}" aria-controls="class-record-{{ $day }}" aria-pressed="false">
                    <strong>{{ __($day) }}</strong>
                    <small>{{ __(':count lessons', ['count' => $records->get($day, collect())->count()]) }}</small>
                </button>
            @endforeach
        </div>
        <div>
            @foreach($days as $day)
                <section id="class-record-{{ $day }}" data-record-panel="{{ $day }}" hidden>
                    <h3>{{ __($day) }} <span>· {{ $selectedClass->label }}</span></h3>
                    @forelse($records->get($day, []) as $record)
                        <article class="class-record-lesson">
                            <time>{{ substr($record->starts_at, 0, 5) }}–{{ substr($record->ends_at, 0, 5) }}</time>
                            <div>
                                <strong>{{ $record->isRelaxation() ? __('Relaxation Period') : ($record->subject?->name ?? __('Missing subject')) }}</strong>
                                <div class="text-secondary">{{ collect([$record->teacher?->name, $record->classroom?->room_number ?: $record->room])->filter()->join(' · ') }}</div>
                            </div>
                            <a class="btn btn-sm btn-outline-secondary" href="{{ route('timetables.lessons.edit', $record) }}">{{ __('Edit lesson') }}</a>
                        </article>
                    @empty
                        <p class="text-secondary">{{ __('No lessons scheduled') }}</p>
                    @endforelse
                </section>
            @endforeach
        </div>
    </div>
@else
    <p class="text-secondary mb-0">{{ __('No classes match these filters.') }}</p>
@endif

@php
    $programs = $classes->pluck('program')->filter()->unique()->values();
    $classmates = $classes->flatMap->students->unique('id');
    $programFilter = request()->string('roster_program')->trim()->toString();
    $classFilter = request()->integer('roster_class');
    $search = request()->string('search')->trim()->toString();
    $page = ['section' => 'classmates', 'class_session' => $classSession];
    $visibleClasses = $classes->filter(fn ($class) => (! $programFilter || $class->program === $programFilter) && (! $classFilter || $class->id === $classFilter));
@endphp
<div class="student-classes classmates-page">
    <header class="classmates-hero">
        <div class="classmates-heading">
            <i class="bi bi-people-fill" aria-hidden="true"></i>
            <div>
                <h1>{{ __('Classmates') }}</h1>
                <p>{{ __('Meet and view your classmates in each class and program.') }}</p>
            </div>
        </div>
        <dl class="classmates-stats">
            @foreach([['people', $classmates->count(), __('Total Classmates')], ['mortarboard', $classes->count(), __('My Classes')], ['book', $programs->count(), __('Programs')]] as [$icon, $count, $label])
                <div>
                    <i class="bi bi-{{ $icon }}" aria-hidden="true"></i>
                    <dt>{{ $label }}</dt><dd>{{ $count }}</dd>
                </div>
            @endforeach
        </dl>
    </header>

    <form class="classmates-filters" method="get" action="{{ route('dashboard') }}">
        <input type="hidden" name="section" value="classmates">
        @if($classSession)<input type="hidden" name="class_session" value="{{ $classSession }}">@endif
        @if($programFilter)<input type="hidden" name="roster_program" value="{{ $programFilter }}">@endif
        <div class="classmates-search">
            <button type="submit" aria-label="{{ __('Search and apply filters') }}"><i class="bi bi-search" aria-hidden="true"></i></button>
            <input type="search" name="search" value="{{ $search }}" maxlength="100" aria-label="{{ __('Search classmates') }}" placeholder="{{ __('Search classmates...') }}">
        </div>
        <nav class="classmates-programs" aria-label="{{ __('Filter by program') }}">
            @foreach($programs->prepend('') as $program)
                <a href="{{ route('dashboard', $page + ['roster_program' => $program ?: null, 'search' => $search ?: null]) }}" @if($programFilter === $program) aria-current="true" @endif>
                    <i class="bi bi-{{ $program ? 'book' : 'grid' }}" aria-hidden="true"></i> {{ $program ?: __('All Programs') }}
                </a>
            @endforeach
        </nav>
        <select name="roster_class" class="form-select" aria-label="{{ __('Filter by class') }}" onchange="this.form.requestSubmit()">
            <option value="">{{ __('All Classes') }}</option>
            @foreach($classes->when($programFilter, fn ($items) => $items->where('program', $programFilter)) as $class)
                <option value="{{ $class->id }}" @selected($classFilter === $class->id)>{{ $class->label }}</option>
            @endforeach
        </select>
    </form>

    @forelse($visibleClasses as $class)
        @php
            $roster = $class->students->filter(fn ($classmate) => $search === '' || \Illuminate\Support\Str::contains($classmate->name, $search, true));
        @endphp
        <section class="sc-classmates-roster" data-program="{{ strtolower($class->program ?? '') }}" aria-labelledby="classmates-{{ $class->id }}">
            <header>
                <i class="bi bi-book-half" aria-hidden="true"></i>
                <div>
                    <h2 id="classmates-{{ $class->id }}">{{ collect([$class->name, $class->section])->filter()->join(' · ') }}</h2>
                    <p>{{ collect([$class->program ? __(':program Program', ['program' => $class->program]) : null, $class->session ? __(':session Session', ['session' => __($class->session)]) : null])->filter()->join(' · ') }}</p>
                </div>
                <span><i class="bi bi-people" aria-hidden="true"></i> {{ trans_choice('{0} 0 Classmates|{1} :count Classmate|[2,*] :count Classmates', $roster->count()) }}</span>
            </header>
            @if($roster->isEmpty())
                <p class="classmates-empty">{{ $search === '' ? __('No classmates in this class yet.') : __('No classmates match your search.') }}</p>
            @else
                <ul>
                    @foreach($roster as $classmate)
                        <li>
                            <img class="student-avatar" width="84" height="84" loading="lazy" alt=""
                                src="{{ $classmate->user?->profile_photo_path || $classmate->photo ? route('classmates.photo', $classmate) : \App\Support\DefaultAvatar::url('student', $classmate->gender) }}">
                            <strong>{{ $classmate->name }}</strong>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @empty
        <p class="sd-card">{{ __('No enrolled classes to show.') }}</p>
    @endforelse

    <a class="sc-pill classmates-back" href="{{ route('dashboard', ['section' => 'classes', 'class_session' => $classSession]) }}">
        <i class="bi bi-arrow-left" aria-hidden="true"></i> {{ __('Back to My Classes') }}
    </a>
</div>

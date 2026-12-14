@php
    $levels = array_keys($gradeFilters['grade']);
    $sections = array_keys($gradeFilters['section']);
    $cards = [
        ['Students', 'people-fill', $gradeFilters['students'], ''],
        ['Programs', 'stack', count($gradeFilters['program']), ''],
        ['Grades', 'book-half', count($levels), count($levels) > 1 ? __('Grade').' '.min($levels).' – '.max($levels) : ''],
        ['Sections', 'grid', $gradeFilters['rooms']->filter(fn ($room) => filled($room->section))->count(), count($sections) > 1 ? head($sections).' – '.last($sections) : ''],
        ['Sessions', 'bookmark', count($gradeFilters['session']), $gradeFilters['session']->join(' / ')],
    ];
@endphp
<section id="grade-overview" aria-labelledby="grade-title">
    <header>
        <i class="bi bi-mortarboard-fill" aria-hidden="true"></i>
        <div>
            <b>{{ __('School workspace') }}</b>
            <h1 id="grade-title">{{ __('Results & Grades') }}</h1>
            <p>{{ __('Track academic performance and student progress.') }}</p>
        </div>
    </header>
    <div class="grade-stats">
        @foreach($cards as [$label, $icon, $count, $detail])
            <article>
                <i class="bi bi-{{ $icon }}" aria-hidden="true"></i>
                <div>
                    <h3>{{ __($label) }}</h3>
                    <strong>{{ number_format($count) }}</strong>
                    @if($detail)<small>({{ $detail }})</small>@endif
                </div>
            </article>
        @endforeach
    </div>
</section>

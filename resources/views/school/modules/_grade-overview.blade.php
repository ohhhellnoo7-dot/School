@php
    $levels = array_keys($gradeFilters['grade']);
    $sections = array_keys($gradeFilters['section']);
    $cards = [
        ['Total Students', 'people-fill', $gradeFilters['students'], ''],
        ['Total Programs', 'stack', count($gradeFilters['program']), ''],
        ['Grades', 'book-fill', count($levels), count($levels) > 1 ? __('Grade').' '.min($levels).' – '.max($levels) : ''],
        ['Sections', 'grid', $gradeFilters['rooms']->filter(fn ($room) => filled($room->section))->count(), count($sections) > 1 ? head($sections).' – '.last($sections) : ''],
        ['Sessions', 'bookmark-fill', count($gradeFilters['session']), $gradeFilters['session']->join(' / ')],
    ];
@endphp
<section id="grade-overview" aria-labelledby="grade-title">
    <header>
        <div class="grade-trophy" aria-hidden="true">
            <svg viewBox="0 0 100 84">
                <defs><g id="grade-branch">
                    <path d="M58 80A42 42 0 0 1 19 9" stroke="currentColor" fill="none" stroke-width="3"/>
                    @foreach(range(0,7) as $leaf)
                        <path transform="rotate({{ -$leaf*17 }} 49 39)" d="M19 10Q11 9 15 0Q20 4 19 10M19 10Q20 1 30 2Q27 9 19 10" fill="currentColor"/>
                    @endforeach
                </g></defs>
                <use href="#grade-branch"/><use href="#grade-branch" transform="translate(100 0) scale(-1 1)"/>
            </svg>
            <i class="bi bi-trophy-fill"></i>
        </div>
        <div>
            <h1 id="grade-title">{{ __('Results & Grades') }}</h1>
            <p>{{ __('View, manage, and analyze students’ academic results.') }}</p>
        </div>
        <img src="{{ asset('images/grade-books.png') }}" alt="">
    </header>
    <div class="grade-stats">
        @foreach($cards as [$label, $icon, $count, $detail])
            <article>
                <i class="bi bi-{{ $icon }}" aria-hidden="true"></i>
                <div>
                    <strong>{{ number_format($count) }}</strong>
                    <h3>{{ __($label) }}</h3>
                    @if($detail)<small>({{ $detail }})</small>@endif
                </div>
            </article>
        @endforeach
    </div>
</section>

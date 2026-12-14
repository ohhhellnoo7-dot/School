@extends('school.layout')
@section('title', __('Student Promotion'))
@push('styles')
<link rel="stylesheet" href="{{ asset('css/promotions.css') }}?v={{ filemtime(public_path('css/promotions.css')) }}">
@endpush
@push('scripts')
<script defer src="{{ asset('js/promotions.js') }}?v={{ filemtime(public_path('js/promotions.js')) }}"></script>
@endpush
@section('content')
@php
    $counts = $rows->countBy('action');
    $eligible = ($counts['Promote'] ?? 0) + ($counts['Graduate'] ?? 0);
    $icons = ['Chinese'=>'translate','English'=>'badge-ad','Japan'=>'translate','Khmer'=>'globe-asia-australia'];
    $states = [
        'Promote'=>['advance','people','flower2','check-lg'],
        'Graduate'=>['finish','mortarboard','award','mortarboard'],
        'Hold'=>['stay','pause-circle','exclamation-triangle-fill','pause-circle'],
        'Check next class'=>['check','chevron-double-right','calendar3','exclamation-circle'],
        'Review enrollment'=>['check','person-exclamation','journal-text','exclamation-circle'],
    ];
    $displayYear = str_replace('-', ' – ', $year);
@endphp
<section id="promotion">
    <header class="pr-hero">
        <span class="pr-cap"><i class="bi bi-mortarboard-fill"></i></span>
        <div>
            <h1>{{ __('Student Promotion') }}</h1>
            <p>{{ $admin ? __('Review each class before promoting students to the next class.') : __('Tick Hold for students who should stay in this grade, then save your decisions.') }}</p>
        </div>
        <details class="pr-year">
            <summary><i class="bi bi-calendar3"></i>{{ __('Academic Year') }}: {{ $displayYear }}<i class="bi bi-chevron-down"></i></summary>
            <p>{{ __('Promotion is available for the current academic year only. Each student can advance once per program this year.') }}</p>
        </details>
    </header>
    <nav class="pr-programs" aria-label="{{ __('Program') }}">
        <strong>{{ __('Program') }}:</strong>
        @foreach($programs as $option)
            <a href="{{ route('promotions.index', ['program' => $option]) }}" @if($program === $option) aria-current="page" @endif>
                @if($option === 'English')<span class="pr-letter">A</span>@else<i class="bi bi-{{ $icons[$option] ?? 'book' }}"></i>@endif
                {{ $option }}
            </a>
        @endforeach
    </nav>
    @if(!$admin)
        <form method="get" class="d-flex flex-wrap gap-2 mb-3 align-items-center">
            <input type="hidden" name="program" value="{{ $program }}">
            <label for="group">{{ $byClass ? __('Class') : __('Homeroom') }}</label>
            <select name="group" id="group" class="form-select w-auto">
                @foreach($groups as $item)
                    <option value="{{ $item->id }}" @selected($item->is($group))>{{ $item->display_name }}</option>
                @endforeach
            </select>
            <button class="btn btn-outline-primary">{{ __('Show') }}</button>
        </form>
    @elseif($byClass && $classes->whereNull('teacher_id')->isNotEmpty())
        <div class="alert alert-warning">{{ __('Some classes have no assigned teacher. Check the roster before passing students.') }}</div>
    @elseif(!$byClass && !$groups->contains('homeroom_teacher_id', '!=', null) && !$groups->contains('second_homeroom_teacher_id', '!=', null))
        <div class="alert alert-warning">{{ __('No homeroom teachers are assigned to this program. Check the roster before passing students.') }}</div>
    @endif
    <div class="pr-stats">
        @foreach($states as $label => [$tone,$icon,$art])
            @continue($label === 'Review enrollment' && !isset($counts[$label]))
            <div class="pr-stat {{ $tone }}">
                <i class="bi bi-{{ $icon }}"></i>
                <div><strong>{{ $counts[$label] ?? 0 }}</strong>{{ __($label) }}</div>
                <i class="pr-art bi bi-{{ $art }}" aria-hidden="true"></i>
            </div>
        @endforeach
    </div>
    @if($admin)
        <div class="pr-processed flex-wrap">
            <i class="bi bi-layers"></i><span>{{ __('Already processed this year') }}: <strong>{{ $completed }}</strong></span>
            <a class="ms-auto btn btn-outline-primary rounded-pill" href="{{ route('promotions.graduates') }}">
                <i class="bi bi-mortarboard me-2"></i>{{ __('Grade 12 graduation history') }}
            </a>
        </div>
    @endif
    <form method="post" action="{{ route($admin ? 'promotions.pass' : 'promotions.holds') }}">
        @csrf
        <input type="hidden" name="program" value="{{ $program }}">
        <input type="hidden" name="snapshot" value="{{ $token }}">
        @if(!$admin)<input type="hidden" name="group" value="{{ $group->id }}">@endif
        <div class="pr-panel">
            <div class="pr-scroll" tabindex="0" role="region" aria-label="{{ __('Student roster') }}">
                <table>
                    <thead><tr>
                        <th>@if($admin)<input type="checkbox" id="pr-all" aria-label="{{ __('Select all eligible students') }}" @disabled(!$eligible)>@else{{ __('Hold') }}@endif</th>
                        <th>#</th><th>{{ __('Student') }}</th><th>{{ __('Current Class') }}</th><th>{{ __('Session') }}</th>
                        <th aria-hidden="true"></th><th>{{ __('Destination Class') }}</th><th>{{ __('Result') }}</th>
                    </tr></thead>
                    <tbody>
                    @forelse($rows->sortBy([['grade','asc'],['class','asc'],['name','asc']]) as $id => $row)
                        @php
                            $action = $row['action'];
                            $canMove = in_array($action, ['Promote','Graduate'], true);
                            $destination = $action === 'Promote' ? $classes[head($row['targets'])]->grade_section : ($action === 'Hold' ? $row['class'] : '—');
                            $sessionIcon = match($row['sessions']) {'Evening'=>'moon','Morning'=>'sunrise','Afternoon'=>'sun',default=>'clock'};
                        @endphp
                        <tr>
                            <td>
                                @if($admin)
                                    <input type="checkbox" name="selection[]" value="{{ $id }}" @disabled(!$canMove) aria-label="{{ __('Select') }} {{ $row['name'] }}">
                                @else
                                    <input type="checkbox" name="hold[]" value="{{ $id }}" @checked($action === 'Hold') aria-label="{{ __('Hold') }} {{ $row['name'] }}">
                                @endif
                            </td>
                            <td>{{ $loop->iteration }}</td>
                            <td><div class="pr-student">
                                <img src="{{ $profiles[$id]->profile_photo_url }}" data-fallback="{{ \App\Support\DefaultAvatar::url('student', $profiles[$id]->gender) }}" alt="" loading="lazy" width="52" height="52">
                                <span>{{ $row['name'] }}<small>{{ $row['number'] }}</small></span>
                            </div></td>
                            <td><span class="pr-pill current">{{ $row['class'] }}</span></td>
                            <td><i class="pr-session bi bi-{{ $sessionIcon }}"></i>{{ $row['sessions'] }}</td>
                            <td>@if($action === 'Promote')<i class="pr-arrow bi bi-arrow-right"></i>@endif</td>
                            <td><span class="pr-pill {{ $states[$action][0] }}">{{ $destination }}</span></td>
                            <td><span class="pr-pill {{ $states[$action][0] }}"><i class="bi bi-{{ $states[$action][3] }}"></i>{{ __($action) }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="8">{{ __('No students awaiting promotion.') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div class="pr-actions">
            @if($admin && $eligible)
                <span id="pr-selection" aria-live="polite">{{ __('All eligible students') }} ({{ $eligible }})</span>
                <label><input type="checkbox" name="confirm" value="1" required> {{ __('I reviewed the :program list for :year.', compact('program','year')) }}</label>
                <button class="btn btn-primary rounded-pill px-4" name="scope" value="all" id="pr-pass">{{ __('Auto pass :program', compact('program')) }}</button>
            @elseif(!$admin && $rows->isNotEmpty())
                <button class="btn btn-primary rounded-pill px-4">{{ __('Save promotion decisions') }}</button>
            @endif
        </div>
    </form>
</section>
@endsection

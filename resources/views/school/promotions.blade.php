@extends('school.layout')
@section('title', __('Student promotion'))
@section('content')
@php
    $counts = $rows->countBy('action');
    $eligible = ($counts['Promote'] ?? 0) + ($counts['Graduate'] ?? 0);
@endphp
<section class="card border-0 rounded-4 shadow-sm p-4">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
        <h2 class="h4 fw-bold mb-0"><i class="bi bi-mortarboard me-2 text-primary"></i>{{ __('Student promotion') }}</h2>
        <span class="badge bg-primary rounded-pill px-3 py-2">{{ $year }}</span>
    </div>
    <p class="text-muted mt-2">{{ $admin ? __('Review each class before passing the selected program. Students on hold or needing review stay in their current class.') : __('Tick only students who should stay in this grade. Save your list before the administrator passes the program.') }}</p>
    <div class="d-flex flex-wrap gap-2 mb-3">
        @foreach($programs as $option)
            <a class="btn rounded-pill {{ $program === $option ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('promotions.index', ['program' => $option]) }}">{{ $option }}</a>
        @endforeach
    </div>
    @if(!$admin)
        <form method="get" class="d-flex gap-2 mb-3 align-items-center">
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
    <div class="row g-2 mb-3">
        @foreach(['Promote', 'Graduate', 'Hold', 'Check next class', 'Review enrollment'] as $label)
            @continue(!isset($counts[$label]) && in_array($label, ['Check next class', 'Review enrollment']))
            <div class="col"><div class="border rounded-4 p-3 h-100">
                <strong class="fs-4 d-block">{{ $counts[$label] ?? 0 }}</strong>{{ __($label) }}
            </div></div>
        @endforeach
    </div>
    @if($admin)
        <p>{{ __('Already processed this year') }} &middot; {{ $completed }}</p>
    @endif
    <form method="post" action="{{ route($admin ? 'promotions.pass' : 'promotions.holds') }}">
        @csrf
        <input type="hidden" name="program" value="{{ $program }}">
        <input type="hidden" name="snapshot" value="{{ $token }}">
        @if(!$admin)<input type="hidden" name="group" value="{{ $group->id }}">@endif
        <div class="table-responsive" style="max-height:52vh">
            <table class="table table-hover align-middle">
                <thead class="sticky-top table-light"><tr>
                    <th>{{ __('Student') }}</th><th>{{ __('Current class') }}</th><th>{{ __('Session') }}</th>
                    <th>{{ $admin ? __('Result') : __('Do not pass') }}</th>
                </tr></thead>
                <tbody>
                @forelse($rows->sortBy([['grade','asc'],['class','asc'],['name','asc']]) as $id => $row)
                    <tr>
                        <td><strong>{{ $row['name'] }}</strong><small class="d-block text-muted">{{ $row['number'] }}</small></td>
                        <td>{{ $row['class'] }}</td><td>{{ $row['sessions'] }}</td>
                        <td>
                            @if($admin)
                                <span class="badge rounded-pill {{ in_array($row['action'], ['Graduate','Promote']) ? 'bg-success' : 'bg-warning text-dark' }}">
                                    {{ $row['action'] === 'Promote' ? $classes[reset($row['targets'])]->grade_section : __($row['action']) }}
                                </span>
                            @else
                                <label><input class="form-check-input me-2" type="checkbox" name="hold[]" value="{{ $id }}" @checked($row['action'] === 'Hold') aria-label="{{ __('Hold') }} {{ $row['name'] }}">{{ __('Hold') }}</label>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-center py-4">{{ __('No students awaiting promotion.') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="d-flex justify-content-end align-items-center gap-3 flex-wrap mt-3">
            @if($admin && $eligible)
                <label><input type="checkbox" class="form-check-input me-2" name="confirm" value="1" required>{{ __('I reviewed the :program list for :year.', compact('program','year')) }}</label>
                <button class="btn btn-primary rounded-pill px-4">{{ __('Auto pass :program', compact('program')) }} ({{ $eligible }})</button>
            @elseif(!$admin && $rows->isNotEmpty())
                <button class="btn btn-primary rounded-pill px-4">{{ __('Save promotion decisions') }}</button>
            @endif
        </div>
    </form>
</section>
@endsection

<div class="flex-grow-1">
    <label class="form-label" for="search">Student</label>
    <i class="bi bi-search" aria-hidden="true"></i>
    <input id="search" type="search" class="form-control" name="search" placeholder="Student name or ID" value="{{ request('search') }}">
</div>
@foreach(['program'=>'Program', 'grade'=>'Grade', 'section'=>'Section', 'session'=>'Session'] as $field=>$label)
    <div class="flex-grow-1">
        <label class="form-label" for="result-{{ $field }}">{{ $label }}</label>
        <i class="bi bi-{{ ['program'=>'stack','grade'=>'mortarboard','section'=>'people-fill','session'=>'clock'][$field] }}" aria-hidden="true"></i>
        <select id="result-{{ $field }}" name="{{ $field }}" class="form-select">
            <option value="">All {{ strtolower($label) }}s</option>
            @if(in_array($field, ['grade', 'section'], true))
                @foreach($gradeFilters[$field] as $value => $scopes)
                    <option value="{{ $value }}" data-scopes="{{ json_encode($scopes) }}" @selected(request($field) === (string)$value)>{{ $field === 'grade' ? 'Grade '.$value : $value }}</option>
                @endforeach
            @else
                @foreach($gradeFilters[$field] as $value)
                    <option value="{{ $value }}" @selected(request($field) === $value)>{{ $value }}</option>
                @endforeach
            @endif
        </select>
    </div>
@endforeach
<div style="flex:1 1 130px">
    <label class="form-label" for="result-rank">Exam rank</label>
    <input id="result-rank" class="form-control" name="rank" value="{{ request('rank') }}" placeholder="e.g. 1, 2, 3" maxlength="120"
        pattern="[1-9][0-9]{0,7}(\s*,\s*[1-9][0-9]{0,7})*" title="Enter a rank or several ranks separated by commas">
</div>
<div class="flex-grow-1">
    <label class="form-label" for="result-direction"><i class="bi bi-arrow-down-up me-1"></i>Sort by score (%)</label>
    <input type="hidden" name="sort" value="score_percent">
    <i class="bi bi-hourglass-split" aria-hidden="true"></i>
    <select id="result-direction" class="form-select" name="direction">
        <option value="desc" @selected(request('direction','desc') === 'desc')>Highest first</option>
        <option value="asc" @selected(request('direction') === 'asc')>Lowest first</option>
    </select>
</div>
<div class="d-flex align-items-end gap-2">
    <button type="submit" class="btn btn-primary"><i class="bi bi-search me-1"></i>Search</button>
    <a class="btn btn-light" href="{{ route('modules.index', ['grades', 'records'=>1]) }}"><i class="bi bi-arrow-counterclockwise"></i>Reset</a>
</div>

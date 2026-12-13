<div class="sb-archive">
@if($historyMonth)
    <div class="d-flex flex-wrap gap-2 my-2">
        @foreach($historyMonths as $savedMonth)
            <a class="btn btn-sm {{ $savedMonth === $historyMonth ? 'btn-primary' : 'btn-outline-primary' }}"
               href="{{ route('modules.index', ['examinations','class'=>$room->id,'month'=>$savedMonth,'archive'=>1]) }}">
                {{ $savedMonth }}
            </a>
        @endforeach
    </div>
    <p>Saved subjects for {{ $historyMonth }}. Select a month to open its full score sheet.</p>
<div class="sb-scroll mt-2">
    <table>
        <thead><tr><th>#</th><th>Student</th><th>Subject at save</th><th>Assigned teacher at save</th><th>Score</th></tr></thead>
        <tbody>
        @foreach($history as $entry)
            <tr>
                <td>{{ $loop->iteration }}</td>
                <th scope="row">{{ $students[$entry->student_id]->name }}</th>
                <td>{{ $entry->academic_context['subject'] }}</td>
                <td>{{ $historyTeachers->only($entry->academic_context['assigned_teacher_ids'] ?? [])->join(', ') ?: 'Unassigned' }}</td>
                <td>{{ $entry->marks }}</td>
            </tr>
        @endforeach
        @foreach($historyExtras as $entry)
            <tr>
                <td>{{ $history->count() + $loop->iteration }}</td>
                <th scope="row">{{ $students[$entry->student_id]->name }}</th>
                <td>{{ $entry->label }}</td>
                <td>–</td>
                <td>{{ $entry->marks }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@else
    <p class="mt-2">No completed months yet. Saved scores appear here on the first day of the next month.</p>
@endif
</div>

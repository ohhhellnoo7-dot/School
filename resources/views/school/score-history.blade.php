<div class="sb-scroll mt-2">
    <table>
        <thead><tr><th>#</th><th>Student</th><th>Subject at save</th><th>Assigned teacher at save</th><th>Score</th></tr></thead>
        <tbody>
        @forelse($history as $entry)
            <tr>
                <td>{{ $loop->iteration }}</td>
                <th scope="row">{{ $students[$entry->student_id]->name }}</th>
                <td>{{ $entry->academic_context['subject'] }}</td>
                <td>{{ $historyTeachers->only($entry->academic_context['assigned_teacher_ids'] ?? [])->join(', ') ?: 'Unassigned' }}</td>
                <td>{{ $entry->marks }}</td>
            </tr>
        @empty
            <tr><td colspan="5">No monthly subject scores saved yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

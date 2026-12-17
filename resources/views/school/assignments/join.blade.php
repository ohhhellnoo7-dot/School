<form class="study-join" action="{{ route('assignments.join', $work->id) }}" method="post">
    @csrf
    <input type="hidden" name="assignment_id" value="{{ $work->id }}">
    <button class="btn btn-sm btn-outline-primary" name="team" value="{{ $choice }}">{{ $choice ? 'Join' : '+ Start a team' }}</button>
</form>

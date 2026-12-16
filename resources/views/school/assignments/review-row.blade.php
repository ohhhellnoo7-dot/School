<div class="review-row">
    <div><strong @class(['visually-hidden' => $paired])>{{ $file->student->name }}</strong><small>{{ $file->updated_at->format('M j, Y · g:i A') }}</small></div>
    <button type="button" data-review="{{ route('assignments.score', [$work->id, $file->id]) }}" data-revision="{{ $file->revision ?? 'legacy' }}" data-score="{{ $file->score }}">
        @php
            $icon = match(strtolower(pathinfo($file->filename ?? 'Submission.pdf', PATHINFO_EXTENSION))) {
                'jpg','jpeg','png','webp','gif' => 'image',
                'pdf' => 'pdf',
                'doc','docx' => 'word',
                'xlsx','xls','csv' => 'spreadsheet',
                'zip','rar' => 'zip',
                default => 'text',
            };
        @endphp
        <i class="bi bi-file-earmark-{{ $icon }}" aria-hidden="true"></i><span>{{ $file->filename ?? 'Submission.pdf' }}</span>
    </button>
    <div>
        <button type="button" class="btn btn-sm btn-outline-primary" data-grade><i class="bi bi-eye"></i> View &amp; score</button>
        <b @class(['is-scored' => $file->score !== null])>{{ $file->score === null ? 'Ungraded' : (float) $file->score.' / 10' }}</b>
        <a download href="{{ route('assignments.download', [$work->id, $file->id]) }}" aria-label="Download {{ $file->filename ?? 'PDF' }}"><i class="bi bi-download"></i></a>
    </div>
</div>

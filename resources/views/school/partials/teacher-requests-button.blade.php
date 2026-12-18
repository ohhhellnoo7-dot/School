<button type="button" class="btn {{ $buttonClass }}" data-bs-toggle="modal" data-bs-target="#teacher-requests-modal" aria-haspopup="dialog">
    <i class="bi bi-inbox me-2" aria-hidden="true"></i>{{ __('Requests') }}
    @if($teacherPendingCount ?? 0)
        <span class="badge rounded-pill text-bg-danger">{{ $teacherPendingCount }}</span>
    @endif
</button>

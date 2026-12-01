@push('styles')
    <link rel="stylesheet" href="{{ asset('css/teacher-request-options.css') }}?v={{ filemtime(public_path('css/teacher-request-options.css')) }}">
@endpush
<div class="modal fade" id="teacher-requests-modal" tabindex="-1" aria-labelledby="teacher-requests-title" aria-describedby="teacher-requests-description" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <span class="request-options-emblem" aria-hidden="true"><i class="bi bi-front"></i></span>
                <div>
                    <h2 class="modal-title" id="teacher-requests-title">{{ __('Requests') }}</h2>
                    <p id="teacher-requests-description">{{ __('Choose a request to continue.') }}</p>
                </div>
                <button type="button" class="request-options-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
            </div>
            <div class="modal-body">
                @foreach([
                    ['money', 'request-money-modal', 'request-money-wallet.png', __('Request money'), __('Submit a money request.')],
                    ['excuse', 'teacher-excuse-modal', 'excuse-calendar.webp', __('Ask permission (excuse)'), __('Request permission for an absence.')],
                ] as [$variant, $target, $art, $title, $description])
                    <button type="button" class="request-option request-option--{{ $variant }}" data-bs-toggle="modal" data-bs-target="#{{ $target }}" aria-haspopup="dialog">
                        <span class="request-option-art"><img src="{{ asset('images/'.$art) }}" alt="" width="52" height="52"></span>
                        <span><strong>{{ $title }}</strong><small>{{ $description }}</small></span>
                        <i class="bi bi-chevron-right request-option-arrow" aria-hidden="true"></i>
                    </button>
                @endforeach
                @if($excuseChildren->isNotEmpty())
                    <details>
                        <summary class="request-option request-option--children">
                            <span class="request-option-art"><img src="{{ asset('images/parent-attendance-backpack.png') }}" alt="" width="52" height="52"></span>
                            <span><strong>{{ __("My children's excuses") }}</strong><small>{{ __("View and manage your children's excuse requests.") }}</small></span>
                            <i class="bi bi-chevron-down request-option-arrow" aria-hidden="true"></i>
                        </summary>
                        <div class="list-group mt-2">
                            @foreach($excuseChildren as $child)
                                @php($canRequest = $child->studyClasses->pluck('session')->intersect(\App\Support\AttendanceSession::OPTIONS)->isNotEmpty())
                                <button type="button" class="list-group-item list-group-item-action d-flex align-items-center gap-2" data-open-excuse="{{ $child->id }}" aria-haspopup="dialog" aria-controls="family-excuse-dialog" @disabled(!$canRequest)>
                                    @include('school.partials.avatar', ['person' => $child, 'size' => 32, 'avatarClass' => 'rounded-circle', 'teacherIcon' => true])
                                    <span>
                                        {{ $child->name }}
                                        @unless($canRequest)<small class="d-block text-secondary">{{ __('No study session') }}</small>@endunless
                                    </span>
                                </button>
                            @endforeach
                        </div>
                    </details>
                @endif
            </div>
        </div>
    </div>
</div>

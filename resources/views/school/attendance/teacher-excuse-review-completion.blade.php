@php
    $approved = $review['status'] === 'approved';
    $forTeacher = isset($seenUrl);
    $symbol = $approved ? 'bi-check-lg' : 'bi-x-lg';
    $status = ($review['paid_excuse'] ?? false) ? __('Approved with pay') : ($approved ? __('Approved') : __('Rejected'));
    $art = asset($approved ? 'images/excuse-review-approved.webp' : 'images/excuse-review-rejected.webp');
    $rows = [
        ['bi-calendar4', __('Requested Date'), $review['date']],
        ['bi-calendar-range', __('Number of Days'), trans_choice(':count Day|:count Days', $review['days'])],
        ['bi-file-earmark-text', __('Reason'), $review['reason']],
        ['bi-clock', __('Reviewed at'), $review['reviewed_at']],
    ];
@endphp
<div class="modal fade excuse-review-modal {{ $approved ? 'is-approved' : 'is-rejected' }}" id="excuse-review-completion" data-excuse-review-completion @if($forTeacher) data-review-seen-url="{{ $seenUrl }}" @endif tabindex="-1" aria-labelledby="excuse-review-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <header class="excuse-review-header">
                <span class="excuse-review-emblem"><i class="bi {{ $symbol }}" aria-hidden="true"></i></span>
                <div>
                    <h2 id="excuse-review-title">{{ $forTeacher ? __('Excuse Request Update') : ($approved ? __('Approve Excuse Request') : __('Reject Excuse Request')) }}</h2>
                    <p>{{ $forTeacher ? __('Your excuse request has been reviewed.') : __("The teacher's excuse request has been reviewed.") }}</p>
                </div>
                <span class="excuse-review-leaves" aria-hidden="true"></span>
                <button type="button" class="excuse-review-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
            </header>
            <div class="modal-body excuse-review-body">
                <div class="excuse-review-scene" aria-hidden="true">
                    <img src="{{ $art }}" width="1200" height="300" alt="">
                    <img class="excuse-review-object" src="{{ $art }}" width="1200" height="300" alt="">
                    <img class="excuse-review-plant" src="{{ $art }}" width="1200" height="300" alt="">
                    <span class="excuse-review-glint"></span>
                    <span class="excuse-review-calendar"></span>
                    <span class="excuse-review-stamp">{{ $approved ? __('APPROVED') : __('REJECTED') }}</span>
                    @if($approved)<span class="excuse-review-sparks"></span>@endif
                </div>
                <div class="excuse-review-details">
                    <div class="excuse-review-message">
                        <span class="excuse-review-emblem"><i class="bi {{ $symbol }}" aria-hidden="true"></i></span>
                        <div>
                            <h3>{{ $approved ? __('Request Approved Successfully!') : __('Request Rejected!') }}</h3>
                            <p>{{ $forTeacher
                                ? ($approved ? __('Your excuse request has been approved.') : __('Your excuse request has been rejected.'))
                                : ($approved ? __("The teacher's excuse request has been approved.") : __("The teacher's excuse request has been rejected.")) }}</p>
                        </div>
                    </div>
                    <dl class="excuse-review-card">
                        <div>
                            <dt><i class="bi bi-person" aria-hidden="true"></i>{{ __('Teacher') }}</dt>
                            <dd class="excuse-review-person"><img src="{{ $review['photo'] }}" alt="" width="30" height="30">{{ $review['teacher'] }}</dd>
                        </div>
                        @foreach($rows as [$icon, $label, $value])
                            <div>
                                <dt><i class="bi {{ $icon }}" aria-hidden="true"></i>{{ $label }}</dt>
                                <dd>{{ $value }}</dd>
                            </div>
                        @endforeach
                        <div>
                            <dt><i class="bi bi-check-circle" aria-hidden="true"></i>{{ __('Status') }}</dt>
                            <dd><span class="excuse-review-status"><i class="bi {{ $symbol }}" aria-hidden="true"></i>{{ $status }}</span></dd>
                        </div>
                    </dl>
                </div>
            </div>
            <footer class="excuse-review-footer">
                <span class="excuse-review-leaves" aria-hidden="true"></span>
                <button type="button" class="excuse-review-done" data-review-done data-bs-dismiss="modal"><i class="bi bi-check-lg" aria-hidden="true"></i>{{ __('Done') }}</button>
            </footer>
        </div>
    </div>
</div>

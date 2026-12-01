@push('styles')
<link rel="stylesheet" href="{{ asset('css/teacher-excuse-modal.css') }}?v={{ filemtime(public_path('css/teacher-excuse-modal.css')) }}">
@endpush

<div class="modal fade" id="teacher-excuse-modal" data-excuse-state="form" tabindex="-1" aria-labelledby="teacher-excuse-title" aria-hidden="true" @if($errors->teacherExcuse->any()) data-reopen-teacher-excuse @endif>
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="post" action="{{ route('teacher-excuses.store') }}" data-excuse-form
            data-network-error="{{ __('The connection was interrupted. Retry to check whether your request was recorded.') }}"
            data-response-error="{{ __('The server did not confirm submission. Please try again.') }}"
            data-status-419="{{ __('Your session has expired. Reopen the dashboard to sign in again.') }}"
            data-pending="{{ __('Pending Approval') }}" data-approved="{{ __('Approved') }}" data-rejected="{{ __('Rejected') }}">
            @csrf
            <input type="hidden" name="submission_key" value="{{ \Illuminate\Support\Str::uuid() }}">
            <header class="excuse-header">
                <span class="excuse-emblem"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v4m8-4v4M3 10h18"/><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M8 15h3m-3 3h8"/></svg></span>
                <div>
                    <h2 class="modal-title" id="teacher-excuse-title">{{ __('Ask Permission (Excuse)') }}</h2>
                    <p>{{ __('Submit a request for an absence with a valid reason.') }}</p>
                </div>
                <img class="excuse-header-art" src="{{ asset('images/excuse-calendar.webp') }}" alt="" width="512" height="512">
                <button class="excuse-close" type="button" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m18 6-12 12M6 6l12 12"/></svg></button>
            </header>

            <div class="modal-body excuse-form-body" data-excuse-panel="form">
                <div class="excuse-fields">
                    <div>
                        <label for="teacher-excuse-start" class="form-label"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg> {{ __('Start date') }}</label>
                        <input id="teacher-excuse-start" name="starts_on" type="date" class="form-control" min="{{ today()->toDateString() }}" value="{{ old('starts_on', today()->toDateString()) }}" required>
                        @error('starts_on', 'teacherExcuse')<p class="text-danger small mt-1 mb-0">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="teacher-excuse-days" class="form-label"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18m-12 4h.01m3 0h.01m3 0h.01m-6 3h.01m3 0h.01m3 0h.01"/></svg> {{ __('Number of days') }}</label>
                        <div class="excuse-stepper">
                            <input id="teacher-excuse-days" name="days" type="number" class="form-control" min="1" max="365" value="{{ old('days', 1) }}" required>
                            <div class="excuse-stepper-buttons" hidden>
                                <button type="button" data-excuse-step="-1" aria-label="{{ __('Subtract one day') }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/></svg></button>
                                <button type="button" data-excuse-step="1" aria-label="{{ __('Add one day') }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14m-7-7v14"/></svg></button>
                            </div>
                        </div>
                        @error('days', 'teacherExcuse')<p class="text-danger small mt-1 mb-0">{{ $message }}</p>@enderror
                    </div>
                </div>
                <p class="excuse-note"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 11v5m0-8h.01"/></svg> <span>{{ __('Enter calendar days, including the start date. School holidays are skipped when attendance is marked.') }}</span></p>
                <label for="teacher-excuse-reason" class="form-label"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7m-5-7 3 3m-9 7-1 4 4-1 8-8a2 2 0 0 0-3-3z"/></svg> {{ __('Reason') }}</label>
                <textarea id="teacher-excuse-reason" name="reason" class="form-control" rows="3" maxlength="1000" placeholder="{{ __('Enter the reason for your excuse request…') }}" required>{{ is_string(old('reason')) ? old('reason') : '' }}</textarea>
                <div class="excuse-count" data-excuse-characters hidden></div>
                @error('reason', 'teacherExcuse')<p class="text-danger small mt-1 mb-0">{{ $message }}</p>@enderror
                @error('submission_key', 'teacherExcuse')<p class="text-danger small mt-1 mb-0">{{ $message }}</p>@enderror
            </div>
            <footer class="excuse-actions" data-excuse-panel="form">
                <a href="{{ route('teacher-excuses.index') }}" class="btn excuse-secondary"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 1 2.6 6.4M3 4v8h8m1-4v4l3 2"/></svg> {{ __('My Excuse Requests') }}</a>
                <button type="submit" class="btn excuse-primary"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m22 2-7 20-4-9-9-4 20-7ZM22 2 11 13"/></svg> {{ __('Submit Request') }}</button>
            </footer>

            <section class="modal-body excuse-state" data-excuse-panel="loading" hidden>
                <div class="excuse-scene excuse-scene-loading" aria-hidden="true">
                    <img data-src="{{ asset('images/excuse-loading.webp') }}" width="512" height="512" alt="">
                    <svg class="excuse-ring" viewBox="0 0 100 24" fill="none" preserveAspectRatio="none"><ellipse cx="50" cy="12" rx="48" ry="10" pathLength="100"/></svg>
                    <span class="excuse-particles"></span>
                </div>
                <h3 tabindex="-1">{{ __('Submitting Your Request...') }}</h3>
                <p>{{ __('Please wait while we process your request.') }}</p>
                <div class="excuse-progress" role="progressbar" aria-label="{{ __('Submitting excuse request') }}"></div>
                <ul class="excuse-progress-steps">
                    <li><span aria-hidden="true">✓</span>{{ __('Form checked') }}</li>
                    <li><span aria-hidden="true"></span>{{ __('Waiting for server confirmation') }}</li>
                </ul>
            </section>

            <section class="modal-body excuse-state" data-excuse-panel="success" hidden>
                <div class="excuse-scene excuse-scene-success" aria-hidden="true">
                    <img data-src="{{ asset('images/excuse-complete.webp') }}" width="512" height="512" alt="">
                    <span class="excuse-particles"></span>
                </div>
                <h3 tabindex="-1">{{ __('Request Submitted Successfully!') }}</h3>
                <p data-excuse-pending-copy>{{ __('Your excuse request has been recorded and is now pending approval.') }}</p>
                <dl class="excuse-summary">
                    <div><dt>{{ __('Start date') }}</dt><dd data-excuse-start></dd></div>
                    <div><dt>{{ __('Number of days') }}</dt><dd data-excuse-days></dd></div>
                    <div><dt>{{ __('Reason') }}</dt><dd data-excuse-reason></dd></div>
                </dl>
                <p class="excuse-status"><span class="visually-hidden">{{ __('Request status') }}</span><span data-excuse-status></span></p>
            </section>
            <footer class="excuse-actions" data-excuse-panel="success" hidden>
                <a href="{{ route('teacher-excuses.index') }}" class="btn excuse-secondary"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 1 2.6 6.4M3 4v8h8m1-4v4l3 2"/></svg> {{ __('View My Requests') }}</a>
                <button type="button" class="btn excuse-primary" data-bs-dismiss="modal"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg> {{ __('Done') }}</button>
            </footer>

            <section class="modal-body excuse-state" data-excuse-panel="error" hidden>
                <span class="excuse-warning"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 9v4m0 4h.01M10.3 4.1 2.5 18a2 2 0 0 0 1.7 3h15.6a2 2 0 0 0 1.7-3L13.7 4.1a2 2 0 0 0-3.4 0Z"/></svg></span>
                <h3 tabindex="-1">{{ __('Could not confirm your request') }}</h3>
                <p data-excuse-error></p>
            </section>
            <footer class="excuse-actions" data-excuse-panel="error" hidden>
                <button type="button" class="btn excuse-secondary" data-excuse-back>{{ __('Back to Form') }}</button>
                <button type="button" class="btn excuse-primary" data-excuse-retry>{{ __('Retry') }}</button>
            </footer>
        </form>
    </div>
</div>

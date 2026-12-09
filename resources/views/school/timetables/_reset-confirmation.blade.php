@php
    $id = $classReset ? 'timetable-class-reset' : 'timetable-reset-modal';
    $title = $classReset ? __('Reset This Class?') : __('Reset All Schedules?');
    $action = $classReset ? __('Reset This Class') : __('Reset All Schedules');
    $completion = session('timetable_reset_completed');
    $completed = ($completion['scope'] ?? null) === ($classReset ? 'class' : 'bulk');
    $restored = ($completion['operation'] ?? null) === 'restore';
@endphp
<dialog id="{{ $id }}" class="schedule-reset-dialog" aria-labelledby="{{ $id }}-title"
    data-reset-title="{{ __('Schedule reset complete') }}" data-restore-title="{{ __('Schedules restored') }}"
    data-reset-message="{{ $classReset ? __('The selected class schedule was reset.') : __('Khmer schedules were reset. You can renew or restore the saved Khmer timetable.') }}"
    data-restore-message="{{ $classReset ? __('The selected class schedule was restored.') : __('The previous schedules were restored.') }}"
    @if($completed) data-reset-completed data-operation="{{ $restored ? 'restore' : 'reset' }}"
        @if(isset($completion['class'], $completion['academic_year'])) data-class="{{ $completion['class'] }}" data-year="{{ $completion['academic_year'] }}" @endif
    @endif>
    <form method="post" action="{{ route($classReset ? 'timetables.reset-class' : 'timetables.reset') }}">
        @csrf
        @if($classReset)
            <input type="hidden" name="class">
            <input type="hidden" name="academic_year">
        @endif
        <div class="schedule-reset-art">
            <img src="{{ asset('images/timetable-reset-calendar.png') }}" alt="" width="380" height="145" draggable="false">
            <button type="button" class="schedule-reset-close" data-close-schedule-reset aria-label="{{ __('Close') }}" autofocus>
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>
        <div class="schedule-reset-body" data-reset-prompt @if($completed) hidden @endif>
            <h2 id="{{ $id }}-title"><span class="schedule-reset-symbol"><i class="bi bi-arrow-repeat" aria-hidden="true"></i></span>{{ $title }}</h2>
            @if($classReset)
                <p>{{ __('This clears the selected timetable, including any cohorts that share it. Teacher assignments and classroom reservations used only by this timetable are cleared, and scheduled teaching hours decrease. Student enrollments, recorded attendance, and salary payments are kept.') }}</p>
            @else
                <p>{{ __('This clears Khmer schedules and unassigns teachers from every Khmer class, including homeroom assignments, for all academic years. Other programs keep their schedules and payroll records. You can renew or restore the saved Khmer timetable.') }}</p>
            @endif
            <div class="schedule-reset-notice">
                <i class="bi bi-info-circle-fill" aria-hidden="true"></i>
                @if($classReset)
                    <span data-class-reset-label></span>
                @else
                    <span>{{ __('This will reset Khmer schedules across all academic years.') }}</span>
                @endif
            </div>
            <label class="schedule-reset-password-label" for="{{ $id }}-password"><i class="bi bi-lock-fill" aria-hidden="true"></i>{{ __('Reset password') }}</label>
            <div class="schedule-reset-password">
                <input class="form-control" id="{{ $id }}-password" type="password" name="password" autocomplete="current-password" maxlength="72" placeholder="{{ __('Enter reset password') }}" required>
                <button type="button" aria-label="{{ __('Show password') }}" aria-pressed="false" aria-controls="{{ $id }}-password"
                    data-toggle-reset-password data-show="{{ __('Show password') }}" data-hide="{{ __('Hide password') }}">
                    <i class="bi bi-eye-fill" aria-hidden="true"></i>
                </button>
            </div>
            <p class="small text-danger mt-2 mb-0" data-reset-error role="alert"></p>
        </div>
        <footer class="schedule-reset-footer" data-reset-prompt @if($completed) hidden @endif>
            <button type="button" class="schedule-reset-cancel" data-close-schedule-reset><i class="bi bi-x-lg" aria-hidden="true"></i>{{ __('Cancel') }}</button>
            <button type="submit" class="schedule-reset-submit"><i class="bi bi-arrow-repeat" aria-hidden="true"></i>{{ $action }}</button>
        </footer>
        <div class="schedule-reset-body" data-reset-result @unless($completed) hidden @endunless>
            <h2 id="{{ $id }}-completed-title"><span class="schedule-reset-symbol"><i class="bi bi-check-lg" aria-hidden="true"></i></span><span data-completion-title>{{ $restored ? __('Schedules restored') : __('Schedule reset complete') }}</span></h2>
            @if($restored)
                <p>{{ $classReset ? __('The selected class schedule was restored.') : __('The previous schedules were restored.') }}</p>
            @else
                <p>{{ $classReset ? __('The selected class schedule was reset.') : __('Khmer schedules were reset. You can renew or restore the saved Khmer timetable.') }}</p>
            @endif
        </div>
        <footer class="schedule-reset-footer" data-reset-result @unless($completed) hidden @endunless>
            <button type="button" class="schedule-reset-submit" data-close-schedule-reset>{{ __('Done') }}</button>
        </footer>
    </form>
</dialog>

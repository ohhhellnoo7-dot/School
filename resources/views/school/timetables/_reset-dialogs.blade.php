@include('school.timetables._reset-confirmation', ['classReset' => false])
@include('school.timetables._reset-confirmation', ['classReset' => true])
<div class="modal fade" id="timetable-password-modal" tabindex="-1" aria-labelledby="timetable-password-title" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post" action="{{ route('timetables.reset-password') }}">
            @csrf
            @method('PUT')
            <div class="modal-header">
                <h2 class="modal-title h5" id="timetable-password-title">{{ __('Change reset password') }}</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
            </div>
            <div class="modal-body d-grid gap-3">
                <label>{{ __('Current reset password') }}<input class="form-control" type="password" name="current_password" autocomplete="current-password" maxlength="72" required></label>
                <label>{{ __('New reset password') }}<input class="form-control" type="password" name="password" autocomplete="new-password" minlength="4" maxlength="72" required></label>
                <label>{{ __('Confirm new reset password') }}<input class="form-control" type="password" name="password_confirmation" autocomplete="new-password" minlength="4" maxlength="72" required></label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                <button type="submit" class="btn btn-primary">{{ __('Save password') }}</button>
            </div>
        </form>
    </div>
</div>

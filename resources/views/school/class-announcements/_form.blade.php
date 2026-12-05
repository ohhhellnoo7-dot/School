<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <h2 class="h5 mb-0">{{ $selectedClass->label }}</h2>
    <a data-announcement-step href="{{ route('class-announcements.create') }}">{{ __('Change class') }}</a>
</div>
<form method="post" action="{{ route('class-announcements.store', $selectedClass) }}">
    @csrf
    <label for="announcement-body" class="form-label">{{ __('Message for students in this class') }}</label>
    <textarea id="announcement-body" name="body" class="form-control @error('body') is-invalid @enderror" rows="6" maxlength="5000" required @error('body') aria-invalid="true" aria-describedby="announcement-error" @enderror>{{ old('body') }}</textarea>
    @error('body')<div class="invalid-feedback" id="announcement-error">{{ $message }}</div>@enderror
    <button class="btn btn-primary mt-3" type="submit">{{ __('Post announcement') }}</button>
</form>

<h2 class="h5">{{ __('Choose a class') }}</h2>
<div class="d-flex flex-wrap gap-2">
    @forelse($classes as $class)
        <a class="btn btn-outline-primary" data-announcement-step href="{{ route('class-announcements.create', $class) }}">{{ $class->label }}</a>
    @empty
        <p class="mb-0">{{ __('You have no assigned classes yet.') }}</p>
    @endforelse
</div>

@extends('school.layout')
@section('title', __('Class announcement'))

@section('content')
    <div class="page-heading">
        <h1>{{ __('Class announcement') }}</h1>
        <a class="btn btn-outline-secondary" href="{{ route('dashboard') }}">{{ __('Back to dashboard') }}</a>
    </div>

    <section class="panel">
        <div class="panel-body">
            @isset($selectedClass)
                @include('school.class-announcements._form')
            @else
                @if($classes->isEmpty())
                    <p class="mb-0">{{ __('You have no assigned classes yet.') }}</p>
                @else
                    <button type="button" class="btn btn-primary" id="open-announcement-class-picker"
                        aria-haspopup="dialog" aria-controls="announcement-class-picker">{{ __('Choose a class') }}</button>
                @endif
            @endisset
        </div>
    </section>

    @if(isset($classes) && $classes->isNotEmpty())
        <dialog id="announcement-class-picker" class="panel border p-4" aria-labelledby="announcement-class-picker-title"
            style="width:min(56rem, calc(100vw - 2rem));max-height:calc(100dvh - 2rem);overflow:auto">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                <h2 class="h5 mb-0" id="announcement-class-picker-title" tabindex="-1" autofocus>{{ __('Class announcement') }}</h2>
                <form method="dialog">
                    <button class="btn btn-outline-secondary" type="submit">{{ __('Close') }}</button>
                </form>
            </div>
            @include('school.class-announcements._classes')
        </dialog>
        @push('scripts')
            <script>
                (() => {
                    const picker = document.getElementById('announcement-class-picker');
                    const trigger = document.getElementById('open-announcement-class-picker');
                    const openPicker = () => {
                        if (!picker.open) picker.showModal();
                    };
                    trigger.addEventListener('click', openPicker);
                    picker.addEventListener('close', () => trigger.focus());
                    openPicker();
                })();
            </script>
        @endpush
    @endif
@endsection

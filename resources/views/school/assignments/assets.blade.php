@push('styles')
<link rel="stylesheet" href="{{ asset('css/assignments.css') }}?v={{ filemtime(public_path('css/assignments.css')) }}">
@endpush
@push('scripts')
<script defer src="{{ asset('js/assignments.js') }}?v={{ filemtime(public_path('js/assignments.js')) }}"></script>
@endpush

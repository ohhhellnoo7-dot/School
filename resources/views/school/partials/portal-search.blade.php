<form class="portal-search position-relative" action="{{ route(auth()->user()->role === 'student' ? 'dashboard' : 'students.index') }}" method="get" role="search" data-portal-search @if(auth()->user()->role === 'student') data-portal-search-full-navigation @endif>
    @if(($myChildren ?? false) && auth()->user()->role !== 'parent')
        <input type="hidden" name="my_children" value="1">
    @endif
    <i class="bi bi-search" aria-hidden="true"></i>
    <input type="search" name="search" aria-label="{{ __('Search pages') }}" placeholder="{{ __('Search pages...') }}"
        autocomplete="off" aria-describedby="portal-search-status">
    <span id="portal-search-status" class="visually-hidden" role="status"
        data-no-match="{{ __('No matching page.') }}"
        data-error="{{ __('The matching page could not load. Try again.') }}"></span>
</form>

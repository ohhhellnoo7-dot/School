<svg class="pr-landmark" viewBox="0 0 32 32" width="26" height="26" fill="currentColor" aria-hidden="true" focusable="false">
    @switch($option)
        @case('Khmer')
            <title>Angkor Wat</title>
            <path fill-rule="evenodd" d="M1 28h30v2H1zM2 26v-6l3-3v-3H4l2-3H5l3-6 3 6h-1l2 3h-1v3l2-2v-3h-1l2-3h-1l2-4 1-4 1 4 2 4h-1l2 3h-1v3l2 2v-3h-1l2-3h-1l3-6 3 6h-1l2 3h-1v3l3 3v6H18v-5l-2-2-2 2v5H2zm5-1h2v-5l-1-1-1 1zm16 0h2v-5l-1-1-1 1zM15 16h2v-3h-2z"/>
            @break
        @case('English')
            <title>Big Ben</title>
            <path d="M15 1h2v4l4 6H11l4-6zM9 12h14v2H9zm1 11h12v2H10zm1 3h2v3h2v-3h2v3h2v-3h2v3h2v2H9v-2h2z"/>
            <circle cx="16" cy="18.5" r="5.5" fill="none" stroke="currentColor" stroke-width="2.4"/>
            <path d="M16 15.5v3l2 1" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
            @break
        @case('Japan')
            <title>Torii gate</title>
            <path d="M1 3Q16 7 31 3l-2 4Q16 10 3 7zM5 9h22v2H5zm2 2h4L9 29H5zm14 0h4l2 18h-4zM3 15h26v3H3zm11-4h4v4h-4zM4 27h6v3H4zm18 0h6v3h-6z"/>
            @break
        @case('Chinese')
            <title>Great Wall of China</title>
            <path fill-rule="evenodd" d="M2 15h3v3h2v-3h3v3h2v-3h3v6l-1 1 1 8h-5v-5a1.5 1.5 0 0 0-3 0v5H2l1-8-1-1zm17-12h3v2h2V3h2v2h2V3h2v6l-1 1 1 7h-4v-5h-3v3h-4l1-5-1-1z"/>
            <path d="M1 13Q8 4 17 7M16 18q5-3 10 1t-9 7m0 4q15-3 13-9" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linejoin="round"/>
            @break
        @default
            <path d="M2 6q8-2 13 2v20q-5-4-13-2zm28 0q-8-2-13 2v20q5-4 13-2z"/>
    @endswitch
</svg>
{{ $option }}

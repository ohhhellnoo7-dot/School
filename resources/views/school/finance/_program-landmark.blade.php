<svg viewBox="0 0 72 54" aria-hidden="true" fill="currentColor">
    @switch($program)
        @case('')
            <path d="M12 18 36 5 60 18 36 31Z M22 26 12 32 36 46 60 32 50 26" fill="none" stroke="currentColor" stroke-width="4" stroke-linejoin="round"/>
            @break
        @case('English')
            <g stroke="#7549de" fill="none" stroke-linejoin="round">
                <path stroke-width="3" d="M36 1V9M35 8Q33 36 13 50H23Q36 31 49 50H59Q39 36 37 8ZM22 38H50M29 27H43M32 13H40"/>
                <path stroke-width="1.6" d="M33 18 40 26H31L44 37H27L41 26 34 20M25 39 27 43H21M47 39 45 43H51"/>
            </g>
            @break
        @case('Chinese')
            <path fill="#c92537" d="M25 17H47V26H25ZM19 28H53V38H19ZM15 39H57V49H15Z"/>
            <path fill="#ffbc42" d="M35 1H37V8H35ZM32 18H40V23H32ZM28 28H44V33H28ZM25 39H47V48H25Z"/>
            <path fill="#7d2330" stroke="#eb8732" stroke-linejoin="round" d="M36 5Q20 18 13 12L18 18H54L59 12Q52 18 36 5ZM26 21Q14 28 8 22L14 29H58L64 22Q58 28 46 21ZM21 32Q10 38 3 32L10 39H62L69 32Q62 38 51 32Z"/>
            <path fill="#9b3537" d="M32 41H40V49H32ZM10 49H62V52H10Z"/>
            @break
        @case('Khmer')
            <g fill="#df882b">
                @foreach([10,22,36,50,62] as $x)
                    <g transform="translate({{ $x }} 46) scale({{ $x === 36 ? 1 : (abs($x-36) === 14 ? .72 : .55) }})">
                        <path d="M-10 0V-17H-7V-23H-9L-5-28H-7L-4-33H-5L-2-38 0-45 2-38 5-33H4L7-28H5L9-23H7V-17H10V0Z"/>
                        <path d="M0-33V-9M-6-21H6M-8-15H8" stroke="#ffcd78" stroke-width="2"/>
                    </g>
                @endforeach
                <path d="M4 39H68V45H4ZM1 46H71V50H1Z"/>
            </g>
            <path fill="#ffda96" d="M24 50 36 29 48 50Z"/><path fill="#b9601c" d="M31 50V42L36 36 41 42V50Z"/>
            @break
        @case('Japan')
        @case('Japanese')
            <path fill="#e53739" d="M17 11H24L21 51H14ZM48 11H55L58 51H51ZM8 21H64V26H8ZM33 13H39V22H33ZM10 9H62V15H10Z"/>
            <path fill="#452330" d="M3 3Q36 11 69 3L66 10Q36 16 6 10Z"/>
            @break
        @default
            <path d="M36 16Q22 7 6 9V43Q21 41 36 49Q51 41 66 43V9Q50 7 36 16V49" fill="none" stroke="currentColor" stroke-width="4"/>
    @endswitch
</svg>

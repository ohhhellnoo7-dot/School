<svg viewBox="0 0 72 54" aria-hidden="true" fill="currentColor">
    @switch($program)
        @case('')
            <path d="M12 18 36 5 60 18 36 31Z M22 26 12 32 36 46 60 32 50 26" fill="none" stroke="currentColor" stroke-width="4" stroke-linejoin="round"/>
            @break
        @case('English')
            <title>Big Ben</title>
            <path fill="#c47a27" d="M25 52V17H47V52Z"/>
            <path fill="#ffc965" d="M27 51V19H44V51ZM23 16H49V19H23ZM23 34H49V37H23Z"/>
            <path fill="#3e536b" d="M36 0L38 7 42 12H30L34 7ZM29 12H43L49 17H23ZM25 9L27 16H23ZM47 9L49 16H45Z"/>
            <circle cx="36" cy="26" r="7.6" fill="#fff9df" stroke="#77532a" stroke-width="1.5"/>
            <path fill="none" stroke="#273d56" stroke-width="2" stroke-linecap="round" d="M36 21V26L40 28"/>
            <path stroke="#95531f" stroke-width="2" d="M30 38V51M34 38V51M38 38V51M42 38V51M23 52H49"/>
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

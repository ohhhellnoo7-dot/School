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
            <title>Great Wall of China</title>
            <path fill="#639c70" d="M1 42Q12 13 25 22Q36 2 50 15L71 42Z"/>
            <path fill="#a64732" d="M52 12C27 12 20 26 42 31S46 46 16 39V51C63 56 72 30 46 25S42 18 52 18Z"/>
            <path fill="none" stroke="#ffcd79" stroke-width="4" d="M52 13C27 13 21 24 43 28S54 49 17 43"/>
            <path fill="#d45a33" d="M45 2H50V6H54V2H59V6H63V2H68V11L66 13L68 23H45L47 13L45 11ZM3 22H10V27H15V22H22V27H27V22H34V33L31 36L34 52H3L6 36L3 33Z"/>
            <path fill="#ffbf56" d="M45 10H68V13H45ZM3 32H34V36H3Z"/>
            <path fill="#692632" d="M53 23V18a3.5 3.5 0 0 1 7 0V23ZM13 52V44a5.5 5.5 0 0 1 11 0V52Z"/>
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

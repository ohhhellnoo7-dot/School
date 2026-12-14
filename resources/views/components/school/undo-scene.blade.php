<div class="ud-sky" aria-hidden="true">
    @for($i = 0; $i < 3; $i++)
        <span class="ud-cloud" style="top:{{ 6 + $i * 13 }}%; animation-delay:-{{ $i * 9 + 5 }}s"></span>
    @endfor
    @for($i = 0; $i < 16; $i++)
        <span class="ud-petal" style="left:{{ $i * 6 }}%"></span>
        <span class="ud-light" style="left:{{ ($i * 43) % 100 }}%;top:{{ ($i * 19) % 95 }}%;animation-delay:-{{ $i * .7 }}s"></span>
    @endfor
    <svg class="ud-land" viewBox="0 0 620 95" preserveAspectRatio="none">
        <path class="ud-ridge" fill="var(--ridge)" d="M-40 30Q0 3 48 36L85 21L152 54L220 37L305 68L423 30L485 50L561 13L650 44V100H-40Z"/>
    </svg>
    <div class="ud-campus"></div>
    <svg class="ud-front" viewBox="0 0 620 95" preserveAspectRatio="none">
        <g class="ud-turbines" fill="currentColor">
            @foreach([112, 502] as $x)
                <g transform="translate({{ $x }} 28)">
                    <path d="M-2 44L0 0L2 44Z"/>
                    <g class="ud-blades">
                        @foreach([0,120,240] as $angle)
                            <path transform="rotate({{ $angle }})" d="M0 0Q-4 -7 0 -23L1 0Z"/>
                        @endforeach
                    </g>
                </g>
            @endforeach
        </g>
        <g transform="translate(310 24)">
            <g class="ud-flag">
                <path fill="#1556bf" d="M0 0Q5 -1 10 1T18 1V11Q14 12 9 11T0 10Z"/>
                <path fill="#e51d45" d="M0 2L18 3V9L0 8Z"/>
                <path fill="white" d="M6 7L7 4L8 5L9 3L10 5L11 4L12 7Z"/>
            </g>
        </g>
        <g class="ud-windows" fill="#ffdf85">
            @foreach([258,265,272,280,337,345,352,359] as $x)
                <rect x="{{ $x }}" y="68" width="4" height="6" rx="1"/>
            @endforeach
        </g>
        @foreach([22, 62, 564, 604] as $x)
            <g transform="translate({{ $x }} 91)">
                <g class="ud-tree">
                    <path d="M0 0L0 -24M0 -12L-9 -20" stroke="#765834" stroke-width="3"/>
                    <path fill="var(--leaves)" d="M-12 -13C-28 -16 -21 -32 -12 -31C-10 -48 11 -46 12 -33C29 -30 21 -11 7 -14Q0 -8 -12 -13"/>
                    <path fill="#fff" opacity=".32" d="M-16 -25Q-8 -45 6 -38Q-5 -36 -8 -26Z"/>
                </g>
            </g>
        @endforeach
        <path class="ud-wave" fill="#3cc9fa" d="M-120 82Q-90 73 -60 82T0 82T60 82T120 82T180 82T240 82T300 82T360 82T420 82T480 82T540 82T600 82T660 82V100H-120Z"/>
    </svg>
</div>
<div class="ud-emblem" aria-hidden="true">
    <div class="ud-ring"></div>
    <svg viewBox="0 0 140 140">
        <defs>
            <linearGradient id="ud-cover" x2="1" y2="1">
                <stop stop-color="#65dcff"/><stop offset=".48" stop-color="#2974ef"/><stop offset="1" stop-color="#372baf"/>
            </linearGradient>
        </defs>
        <g class="ud-orbit" fill="currentColor">
            <path d="M69 0L71 6L77 8L71 10L69 16L67 10L61 8L67 6Z"/>
            <path d="M19 97L21 102L26 104L21 106L19 111L17 106L12 104L17 102Z"/>
            <circle cx="121" cy="106" r="3"/>
        </g>
        <g class="ud-academic">
            <g class="ud-books">
                @foreach([0,1] as $i)
                    <g transform="translate({{ 4 - $i * 6 }} {{ 91 - $i * 13 }})">
                        <path fill="url(#ud-cover)" d="M32 0L71 -10L105 0V13L66 25L32 14Q26 7 32 0"/>
                        <path fill="#ecf7ff" d="M34 4L66 14L102 4V10L66 21L34 11Z"/>
                    </g>
                @endforeach
            </g>
            <g class="ud-cap">
                <path fill="#133b9b" d="M42 49V67Q69 84 96 67V48Z"/>
                <path fill="url(#ud-cover)" stroke="#1a4aba" stroke-width="2" d="M20 45L69 26L119 44L69 63Z"/>
                <path stroke="#ffbe34" stroke-width="3" fill="none" d="M69 44L105 49V66"/>
                <path fill="#ffb314" d="M100 75L105 59L110 75Z"/><circle cx="105" cy="62" r="4" fill="#ffd451"/>
            </g>
        </g>
        <path class="ud-check" d="M37 71L60 94L104 47" fill="none" stroke="currentColor" stroke-width="11" stroke-linecap="round" stroke-linejoin="round"/>
        <path class="ud-warning" d="M70 38V77M70 98V99" stroke="currentColor" stroke-width="12" stroke-linecap="round"/>
    </svg>
    @for($i = 0; $i < 12; $i++)
        <i style="--angle:{{ $i * 30 }}deg"></i>
    @endfor
</div>

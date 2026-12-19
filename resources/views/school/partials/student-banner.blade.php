<svg class="study-waves" viewBox="0 0 1200 300" preserveAspectRatio="none" aria-hidden="true" focusable="false">
    <defs>
        <linearGradient id="study-wave-fill" x2="1" y2=".25">
            <stop stop-color="var(--primary)" stop-opacity=".52"/>
            <stop offset=".48" stop-color="var(--accent)" stop-opacity=".15"/>
            <stop offset="1" stop-color="var(--primary)" stop-opacity=".48"/>
        </linearGradient>
    </defs>
    <path fill="var(--surface)" opacity=".3" d="M0 0H560Q280 290 0 92Z"/>
    <g fill="url(#study-wave-fill)" stroke="var(--surface)" stroke-width="2">
        <path d="M-3 160C215 201 279 321 540 251S860 193 1203 236V305H-3Z" opacity=".65"/>
        <path d="M-3 211C250 192 351 338 654 256S990 338 1203 178V305H-3Z"/>
        <path d="M695 303Q825 269 943 266T1203 222V305Z" opacity=".35"/>
    </g>
</svg>
<svg class="study-books" viewBox="0 0 420 335" preserveAspectRatio="xMaxYMid meet" aria-hidden="true" focusable="false">
    <defs>
        <linearGradient id="study-cover" x2=".7" y2="1">
            <stop stop-color="var(--accent)"/>
            <stop offset=".65" stop-color="var(--primary)"/>
            <stop offset="1" stop-color="var(--action)"/>
        </linearGradient>
        <linearGradient id="study-pages" x2="0" y2="1">
            <stop stop-color="#b4d5f3"/><stop offset=".38" stop-color="#fff"/>
            <stop offset=".8" stop-color="#edf5ff"/><stop offset="1" stop-color="#badbfa"/>
        </linearGradient>
        <linearGradient id="study-leaf" x2="1" y2="1">
            <stop stop-color="#bee975"/><stop offset="1" stop-color="#32ab76"/>
        </linearGradient>
        <filter id="study-shadow" x="-20%" y="-30%" width="140%" height="175%">
            <feDropShadow dx="0" dy="5" stdDeviation="4" flood-color="#153558" flood-opacity=".23"/>
        </filter>
        <g id="study-book" stroke-linejoin="round">
            <path d="M20 43L219 62 305 24Q318 27 312 34L220 75 18 56Q-7 52 1 22Z" fill="url(#study-cover)"/>
            <path d="M21 7L218 24 305 -8Q299 6 306 27L218 64 20 45Q-1 43 7 17Q10 6 21 7Z" fill="url(#study-pages)"/>
            <path d="M218 24L305 -8Q299 6 306 27L218 64Q211 41 218 24" fill="var(--primary)" opacity=".14"/>
            <path d="M21 20L211 38M20 32L210 50M222 48L299 17" fill="none" stroke="#adc6e1" opacity=".28"/>
            <path d="M18 51C-5 49 -2 4 20 4L218 23 307 -13" fill="none" stroke="var(--action)" stroke-width="9" stroke-linecap="round"/>
            <path d="M19 1L110 -38Q115 -40 124 -39L307 -19Q320 -17 311 -12L219 22Z" fill="url(#study-cover)" stroke="#fff" stroke-opacity=".58"/>
            <path d="M218 25L307 -11" stroke="var(--action)" stroke-width="5" stroke-linecap="round"/>
        </g>
    </defs>
    <g fill="var(--primary)" opacity=".18" stroke="var(--surface)" stroke-width="2">
        <path d="M12 78L164 10Q172 6 183 11L333 70Q346 77 333 84L184 142Q175 146 164 142L12 94Q0 88 12 78Z"/>
        <path d="M78 121L165 151Q175 155 186 151L272 118 278 174Q174 235 72 179Z"/>
        <path d="M296 92V144H306V92M301 144Q279 184 301 193Q323 184 301 144Z" stroke="none"/>
        <circle cx="301" cy="146" r="10"/>
    </g>
    <g fill="url(#study-leaf)">
        <path d="M346 208Q319 188 330 150Q353 170 346 208M357 190Q356 155 391 142Q388 177 357 190M353 214Q372 184 406 197Q382 225 353 214"/>
        <path d="M335 244Q355 187 380 159M346 214L337 174M346 218L390 201" stroke="#56b970" fill="none" stroke-width="2"/>
    </g>
    <g filter="url(#study-shadow)">
        <use href="#study-book" transform="translate(98 255) scale(.84 .85)" opacity=".83"/>
        <path d="M183 274L214 277 209 321 195 308 178 318Z" fill="url(#study-cover)"/>
        <use href="#study-book" transform="translate(118 207) scale(.74 .81)"/>
    </g>
</svg>

<dialog id="ex-samples" aria-labelledby="ex-sample-title" data-stage="setup">
    <svg width="0" height="0" aria-hidden="true" style="position:absolute">
        <defs>
            <linearGradient id="fill-board" x2=".85" y2="1">
                <stop stop-color="#94caff"/><stop offset=".24" stop-color="#2d75b7"/><stop offset="1" stop-color="#133f83"/>
            </linearGradient>
            <linearGradient id="fill-page" x2=".8" y2="1">
                <stop stop-color="#fff"/><stop offset="1" stop-color="#eaf7ff"/>
            </linearGradient>
            <g id="fill-art">
                <ellipse cx="108" cy="191" rx="98" ry="10" fill="#479eda" opacity=".15"/>
                <use href="#ex-book" transform="translate(9 151)" color="#efa922"/>
                <use href="#ex-book" transform="translate(12 129)" color="#09b59a"/>
                <g transform="translate(45 39) rotate(-9)">
                    <rect y="4" width="119" height="155" rx="13" fill="url(#fill-board)"/>
                    <rect x="4" width="117" height="155" rx="12" fill="url(#ex-blue)"/>
                    <rect x="9" y="5" width="107" height="144" rx="8" fill="url(#fill-page)"/>
                    <path d="M35 15V4Q35-2 41-2H51a11 11 0 0 1 22 0H84Q90-2 90 4V15Z" fill="#b3cff6" stroke="#79a2dc" stroke-width="2"/>
                    <circle cx="62" cy="-3" r="4" fill="white"/>
                    <path d="M25 35h35M25 50h24" stroke="#c8dff9" stroke-linecap="round" stroke-width="5"/>
                    <circle cx="87" cy="50" r="19" fill="white" stroke="#ff7575" stroke-width="2"/>
                    <text x="72" y="58" font-size="22" font-weight="800" fill="#ff7070">A+</text>
                    @foreach([76,102,128] as $y)
                        <g transform="translate(22 {{ $y }})">
                            <rect width="14" height="14" rx="2" fill="#27bfe1"/>
                            <path d="M3 6l4 5 9-10" stroke="white" stroke-width="3" fill="none"/>
                            <path d="M24 3h50M24 12h32" stroke="#b2def8" stroke-width="5" stroke-linecap="round"/>
                        </g>
                    @endforeach
                </g>
                <g transform="translate(181 56) rotate(20)">
                    <rect width="16" height="69" rx="6" fill="url(#ex-gold)"/>
                    <path fill="#ffedb1" d="M0 10h16v6H0z"/>
                    <path fill="#1abd74" d="M0 15h16v51H0z"/>
                    <path stroke="#83ed8d" stroke-width="4" d="M5 15v51"/>
                    <path fill="#ffd07f" d="M0 66h16L8 85Z"/><path fill="#21406c" d="M5 78h6l-3 7Z"/>
                </g>
            </g>
        </defs>
    </svg>
    <svg class="sf-waves" aria-hidden="true" viewBox="0 0 500 100" preserveAspectRatio="none">
        <path fill="currentColor" opacity=".16" d="M0 66C80 130 95 8 175 63S394 122 500 26V100H0Z"/>
        <path fill="currentColor" opacity=".13" d="M0 47C110 104 145 115 304 88S424 0 500 54V100H0Z"/>
        @foreach(['','translate(500) scale(-1 1)'] as $side)
            <path transform="{{ $side }}" fill="currentColor" opacity=".58" d="M3 100Q7 70 0 26Q24 41 8 72Q13 42 37 45Q32 65 9 73Q25 60 48 76Q28 89 10 76L7 100Z"/>
        @endforeach
    </svg>
    <form>
        @csrf
        <svg class="sf-art" aria-hidden="true" viewBox="0 0 215 210"><use href="#fill-art"/></svg>
        <h2 id="ex-sample-title" tabindex="-1" autofocus>Fill blank scores with sample marks</h2>
        <p>For demo classes only. Random marks from 50% to 100% count toward grades and ranks. Existing scores, attendance and dated exams stay unchanged.</p>
        <div class="sf-fields">
            <label><i class="bi bi-person-badge"></i> Program
                <span><i class="bi bi-book"></i><select name="program">
                    <option value="*">All Programs</option>
                    @foreach($programs as $program)
                        <option value="{{ $program }}">{{ $program }}</option>
                    @endforeach
                </select></span>
            </label>
            <label><i class="bi bi-calendar3"></i> Month
                <span><i class="bi bi-calendar-event"></i><select name="month">
                    @foreach(range(1,12) as $number)
                        <option value="{{ sprintf('%04d-%02d', $year, $number) }}" @selected($number === (int) substr($currentMonth, 5))>{{ date('F', mktime(0,0,0,$number,1)) }} {{ $year }}</option>
                    @endforeach
                </select></span>
            </label>
        </div>
        <div class="sf-note">
            <i class="bi bi-layers"></i><strong role="status"></strong>
            <label><input type="checkbox" name="sample" value="1" required> Save sample marks to these class records</label>
        </div>
        <div class="sf-actions">
            <button type="button"><i class="bi bi-x-lg"></i> Close</button>
            <button type="submit"><i class="bi bi-lightning-charge-fill"></i> Fill blank scores</button>
        </div>
    </form>
    <section class="sf-progress" hidden>
        <div class="sf-ring"><svg aria-hidden="true" viewBox="0 0 215 210"><use href="#fill-art"/></svg></div>
        <h2 id="sf-running" tabindex="-1">Adding sample marks…</h2>
        <p role="status"></p>
        <div class="sf-track">
            <div class="sf-bar"><progress max="100" value="0" aria-label="Classes saved"></progress></div>
            <b></b>
        </div>
        <div class="sf-info"><i class="bi bi-info-circle"></i> <span></span></div>
        <button type="button"><i class="bi bi-square"></i> Stop after class</button>
    </section>
    <section class="sf-result" hidden>
        <div class="sf-celebration" aria-hidden="true">
            <div class="sf-rays"></div>
            @foreach([-168,-150,-134,-119,-98,-80,-62,-45,-27,-10,12,30,153,170] as $angle)
                <i style="--angle:{{ $angle }}deg;--reach:{{ 68 + ($loop->index * 23) % 43 }}px;--delay:{{ 235 + ($loop->index * 37) % 140 }}ms"></i>
            @endforeach
            <div class="sf-check">
                <svg viewBox="0 0 64 64" fill="none" stroke="white" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="32" cy="32" r="30" stroke-width="2" pathLength="1"/>
                    <path d="M17 32l10 10 20-21" stroke-width="7" pathLength="1"/>
                </svg>
            </div>
        </div>
        <h2 id="sf-complete" tabindex="-1">Completed!</h2>
        <p role="status"></p>
        <div class="sf-stats">
            <div><i class="bi bi-mortarboard-fill"></i><b></b>Classes</div>
            <div><i class="bi bi-receipt"></i><b></b>Marks Added</div>
            <div><i class="bi bi-calendar3"></i><b></b><span></span></div>
        </div>
        <button type="button"><i class="bi bi-check-circle-fill"></i> Done</button>
    </section>
</dialog>

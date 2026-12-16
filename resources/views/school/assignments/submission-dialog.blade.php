<dialog id="submission" aria-labelledby="sub-title" aria-describedby="sub-note" tabindex="-1">
    <div class="sub-body">
        <button type="button" class="sub-close" aria-label="Close" data-close><i class="bi bi-x-lg"></i></button>
        <div class="sub-art" aria-hidden="true">
            <div class="sub-ring"></div>
            <div class="sub-doc">
                <svg viewBox="0 0 80 96" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linejoin="round">
                    <defs>
                        <linearGradient id="sub-paper" x2="1" y2="1">
                            <stop stop-color="currentColor" stop-opacity=".08"/>
                            <stop offset="1" stop-color="currentColor" stop-opacity=".48"/>
                        </linearGradient>
                    </defs>
                    <path fill="url(#sub-paper)" d="M12 4H51L75 28V84Q75 92 67 92H12Q5 92 5 84V12Q5 4 12 4Z"/>
                    <path fill="currentColor" fill-opacity=".34" d="M51 4V23Q51 28 56 28H75Z"/>
                </svg>
                <i class="bi bi-arrow-up-short"></i>
                <i class="bi bi-cloud-arrow-up-fill"></i>
                <i class="bi bi-exclamation-lg"></i>
            </div>
            <svg class="sub-tick" viewBox="0 0 100 100">
                <path d="M27 50L43 66L73 35" fill="none" stroke="white" stroke-width="11" stroke-linecap="round" stroke-linejoin="round" pathLength="1"/>
            </svg>
            <div class="sub-sparks"></div>
        </div>
        <div role="status" aria-atomic="true">
            <h2 id="sub-title"></h2>
            <p id="sub-note"></p>
        </div>
        <div class="sub-meter">
            <div role="progressbar" aria-label="Upload progress" aria-valuemin="0" aria-valuemax="100">
                <div></div><b></b>
            </div>
            <div class="sub-steps">
                <span><i class="bi bi-check-lg"></i>File selected</span>
                <span><i class="bi bi-cloud-arrow-up-fill"></i>Uploading</span>
                <span><i class="bi bi-check-lg"></i>Complete</span>
            </div>
        </div>
        <div class="sub-receipt" hidden>
            <div class="sub-card"><i class="bi bi-file-earmark-arrow-up"></i><div><strong dir="auto"></strong><small></small></div><i class="bi bi-check-circle-fill"></i></div>
            <p><i class="bi bi-calendar-event"></i> Submitted on <span></span></p>
            <button type="button" data-close><i class="bi bi-check-lg"></i> Done</button>
        </div>
        <div class="sub-failure" hidden>
            <div class="sub-card" role="alert"><i class="bi bi-exclamation-circle"></i><span></span></div>
            <div class="sub-actions">
                <button type="button" data-close>Cancel</button>
                <button type="button" data-retry><i class="bi bi-arrow-clockwise"></i> Try Again</button>
            </div>
        </div>
        <svg class="sub-wave" aria-hidden="true" viewBox="0 0 880 50" preserveAspectRatio="none">
            <path fill="currentColor" d="M0 23 Q110 -16 220 23 T440 23 T660 23 T880 23 V50 H0Z"/>
        </svg>
    </div>
</dialog>

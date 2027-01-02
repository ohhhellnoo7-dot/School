(() => {
    const calendar = document.getElementById('dashboard-khmer-calendar');
    if (!calendar || !window.momentkh) return;

    const grid = calendar.querySelector('.khmer-calendar-grid');
    const body = grid.tBodies[0];
    const lunarDate = calendar.querySelector('[data-calendar-date]');
    const solarDate = calendar.querySelector('[data-calendar-solar]');
    const selectedHoliday = calendar.querySelector('[data-selected-holiday]');
    const selectedWeekend = calendar.querySelector('[data-selected-weekend]');
    const weekendLabel = selectedWeekend.querySelector('p').textContent;
    const locale = {en: 'en', km: 'km-KH-u-nu-khmr', zh: 'zh-CN'}[calendar.lang] || 'en';
    const holidayLabels = JSON.parse(calendar.dataset.holidayLabels);
    const fullDateLabel = new Intl.DateTimeFormat(locale, {timeZone: 'UTC', dateStyle: 'full'});
    const cambodiaClock = new Intl.DateTimeFormat(locale, {
        timeZone: 'Asia/Phnom_Penh', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
    });
    const cambodiaDate = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Phnom_Penh', year: 'numeric', month: 'numeric', day: 'numeric',
        hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    });
    const monthLabel = new Intl.DateTimeFormat(locale, {
        timeZone: 'UTC', month: 'long', year: 'numeric',
    });
    const numerals = new Intl.NumberFormat(locale);
    const holidays = calendar.querySelector('[data-calendar-holidays]');
    const holidayList = holidays.querySelector('ul');

    const holidaySchedules = JSON.parse(calendar.dataset.holidaySchedules);

    function clockParts() {
        return Object.fromEntries(cambodiaDate.formatToParts().map(({type, value}) => [type, value]));
    }

    function today(parts = clockParts()) {
        return new Date(Date.UTC(Number(parts.year), Number(parts.month) - 1, Number(parts.day)));
    }

    const studentDashboard = calendar.closest('.student-dashboard');
    calendar.closest('.teacher-dashboard-features')?.addEventListener('change', event => {
        if (!event.target.matches('[data-teaching-picker]')) return;
        const panel = event.target.closest('.teacher-schedule-panel');
        const key = event.target.value;
        for (const item of panel.querySelectorAll('[data-teaching-class]')) {
            item.hidden = Boolean(key && item.dataset.teachingClass !== key);
        }
        for (const group of panel.querySelectorAll('[data-session-block]')) {
            group.hidden = !group.querySelector('[data-teaching-class]:not([hidden])');
        }
    });
    const initialLessons = studentDashboard?.querySelector('[data-student-lessons]');
    const initialLessonDate = initialLessons?.dataset.date;
    let lessonMarkup = initialLessons?.outerHTML;
    let selected = initialLessonDate ? new Date(initialLessonDate + 'T00:00:00Z') : today();
    let schoolDay = today().getTime();
    let scheduleRequest;
    let lessonRequest;

    function selectClass(panel, key) {
        const picker = panel.querySelector('[data-study-picker]');
        if (!picker || ![...picker.options].some(option => option.value === key)) return;
        picker.value = key;
        panel.querySelectorAll('[data-study-group]').forEach(item => {
            item.hidden = item.dataset.studyGroup !== key;
        });
    }

    studentDashboard?.addEventListener('change', event => {
        if (event.target.matches('[data-study-picker]')) {
            selectClass(event.target.closest('[data-student-lessons]'), event.target.value);
            updateLessonStatuses();
        }
    });

    function updateLessonStatuses() {
        const panel = studentDashboard?.querySelector('[data-student-lessons]');
        if (!panel) return;
        const parts = clockParts();
        const currentDay = today(parts);
        const dateLabel = studentDashboard.querySelector('[data-school-today]');
        const dayKey = currentDay.toISOString().slice(0, 10);
        if (dateLabel && dateLabel.dateTime !== dayKey) {
            dateLabel.dateTime = dayKey;
            dateLabel.querySelector('span').textContent = fullDateLabel.format(currentDay);
        }
        if (currentDay.getTime() !== schoolDay) {
            // Follow midnight only when the student was viewing today's schedule.
            if (selected.getTime() === schoolDay) selected = currentDay;
            schoolDay = currentDay.getTime();
            renderMonth();
            return;
        }
        const isToday = panel.dataset.date === dayKey;
        const time = parts.hour + ':' + parts.minute;
        const rows = [...panel.querySelectorAll('[data-study-group]:not([hidden]) [data-lesson-start]')];
        const next = isToday ? rows.reduce((earliest, row) => {
            const start = row.dataset.lessonStart;
            return start > time && row.querySelector('[data-next]') && (!earliest || start < earliest.dataset.lessonStart)
                ? row : earliest;
        }, null) : null;

        for (const row of rows) {
            const current = isToday && row.dataset.lessonStart <= time && time < row.dataset.lessonEnd;
            const label = row.querySelector('[data-lesson-label]');
            const completed = panel.dataset.date < dayKey || (isToday && time >= row.dataset.lessonEnd);
            const status = current ? 'current' : row === next ? 'next' : completed ? 'completed' : 'upcoming';
            const text = label.dataset[status] ?? '';
            if (label.textContent !== text) label.textContent = text;
            label.hidden = !text;
            label.dataset.status = status;
            row.classList.toggle('sd-lesson-current', current);
        }
    }

    async function loadStudentLessons(date, {background = false} = {}) {
        const panel = studentDashboard?.querySelector('[data-student-lessons]');
        if (!panel || (background && lessonRequest)) return;
        lessonRequest?.abort();
        const content = panel.querySelector('[data-lesson-content]');
        const status = panel.querySelector('[data-lesson-status]');
        if (!background && panel.dataset.date === date) {
            content.hidden = false;
            status.hidden = true;
            panel.removeAttribute('aria-busy');
            updateLessonStatuses();
            return;
        }

        const request = new AbortController();
        lessonRequest = request;
        const url = new URL(panel.dataset.scheduleUrl);
        url.searchParams.set('date', date);
        if (!background) {
            panel.setAttribute('aria-busy', 'true');
            content.hidden = true;
            status.textContent = panel.dataset.loading;
            status.hidden = false;
        }
        try {
            const response = await fetch(url, {signal: request.signal, headers: {Accept: 'application/json'}});
            if (!response.ok || response.redirected) throw new Error('Lesson request failed');
            const {html} = await response.json();
            if (request.signal.aborted || !panel.isConnected) return;
            const template = document.createElement('template');
            template.innerHTML = html;
            const lessons = template.content.querySelector('[data-student-lessons]');
            if (!lessons) throw new Error('Lesson panel missing');
            if (lessons.outerHTML !== lessonMarkup) {
                lessonMarkup = lessons.outerHTML;
                selectClass(lessons, panel.querySelector('[data-study-picker]')?.value);
                panel.replaceWith(lessons);
            }
            updateLessonStatuses();
        } catch {
            if (!background && !request.signal.aborted) {
                panel.removeAttribute('aria-busy');
                status.textContent = panel.dataset.error;
            }
        } finally {
            if (lessonRequest === request) lessonRequest = undefined;
        }
    }

    function refreshStudentLessons() {
        if (!document.hidden) {
            loadStudentLessons(selected.toISOString().slice(0, 10), {background: true});
        }
    }

    async function loadTeachingSchedule(template, preview, dateKey) {
        const request = new AbortController();
        scheduleRequest = request;
        const url = new URL(template.dataset.scheduleUrl, window.location.href);
        url.searchParams.set('date', dateKey);
        const status = document.createElement('p');
        status.className = 'empty-state p-3 mb-0';
        status.setAttribute('role', 'status');
        status.textContent = template.dataset.scheduleLoading;
        preview.append(status);

        try {
            const response = await fetch(url, {signal: request.signal});
            if (!response.ok || response.redirected) throw new Error('Schedule request failed');
            const html = await response.text();
            if (!preview.isConnected || request.signal.aborted) return;
            const fragment = document.createElement('template');
            fragment.innerHTML = html;
            const schedule = fragment.content.querySelector('.teacher-schedule-panel');
            if (!schedule) throw new Error('Schedule panel missing');
            schedule.dataset.calendarDayPreview = '';
            preview.replaceWith(schedule);
        } catch {
            if (!request.signal.aborted) status.textContent = template.dataset.scheduleError;
        }
    }

    function renderDayPreview(key, label, date) {
        const row = calendar.closest('.dashboard-feature-row');
        const slot = row?.querySelector('[data-calendar-holiday-slot]');
        if (!slot) return;

        const defaultCard = slot.querySelector('[data-calendar-holiday-default]');
        const dateKey = date.toISOString().slice(0, 10);
        const showPreview = dateKey !== defaultCard.dataset.date;
        scheduleRequest?.abort();
        defaultCard.hidden = showPreview;
        slot.querySelector('[data-calendar-day-preview]')?.remove();
        if (!showPreview) return;

        const template = slot.querySelector(label ? '[data-calendar-holiday-template]' : '[data-calendar-schedule-template]');
        const preview = template.content.firstElementChild.cloneNode(true);
        preview.dataset.calendarDayPreview = '';
        const time = preview.querySelector('time');
        time.dateTime = dateKey;
        time.textContent = fullDateLabel.format(date);
        if (!label) {
            slot.append(preview);
            loadTeachingSchedule(template, preview, dateKey);
            return;
        }

        preview.classList.toggle('teaching-holiday--water-festival', key === 'water_festival');
        preview.querySelector('h2').textContent = label;

        const artwork = key === 'labour_and_visak' ? ['labour', 'visak'] : [key];
        const art = preview.querySelector('.teaching-holiday-art');
        art.classList.toggle('teaching-holiday-art-pair', artwork.length > 1);
        for (const name of artwork) {
            const image = new Image(800, 800);
            image.alt = '';
            image.decoding = 'async';
            image.src = `${template.dataset.artworkBase}/${encodeURIComponent(name)}.jpg`;
            art.append(image);
        }
        slot.append(preview);
    }

    function selectDay(date) {
        selected = date;
        const year = date.getUTCFullYear();
        const month = date.getUTCMonth() + 1;
        const day = date.getUTCDate();
        const lunar = momentkh.fromGregorian(year, month, day, 12);
        solarDate.textContent = fullDateLabel.format(date);
        lunarDate.textContent = momentkh.format(lunar);
        const key = holidaySchedules[year]?.[`${month}-${day}`];
        const holiday = holidayLabels[key];
        const weekend = date.getUTCDay() === 0 || date.getUTCDay() === 6;
        selectedHoliday.querySelector('p').textContent = holiday || '';
        selectedHoliday.hidden = !holiday;
        selectedWeekend.hidden = !weekend;
        const teaching = body.querySelector('[data-calendar-day="' + day + '"]')?.dataset.teaching;
        selectedWeekend.querySelector('p').textContent = teaching || weekendLabel;
        renderDayPreview(key, holiday, date);
        loadStudentLessons(date.toISOString().slice(0, 10));
        for (const button of body.querySelectorAll('button')) {
            button.setAttribute('aria-pressed', Number(button.dataset.calendarDay) === day);
        }
    }

    function renderMonth() {
        const year = selected.getUTCFullYear();
        const month = selected.getUTCMonth();
        const first = new Date(Date.UTC(year, month, 1));
        const start = (first.getUTCDay() + (calendar.closest('.study-side') ? 6 : 0)) % 7;
        const days = new Date(Date.UTC(year, month + 1, 0)).getUTCDate();
        const current = today().getTime();
        const schedule = holidaySchedules[year];
        const monthHolidays = new Map();
        const teacher = calendar.closest('.dashboard-feature-row')?.querySelector('[data-weekend-lessons]')?.dataset;
        const lessons = Number(teacher?.teachingYear) === year ? JSON.parse(teacher.weekendLessons) : {};
        const teachingKey = calendar.querySelector('[data-teaching-key]');
        if (teachingKey) teachingKey.hidden = !Object.keys(lessons).length;

        grid.caption.textContent = monthLabel.format(first);
        const visibleMonth = calendar.querySelector('[data-calendar-month-label]');
        if (visibleMonth) visibleMonth.textContent = grid.caption.textContent;
        body.replaceChildren();
        for (let slot = 0; slot < Math.ceil((start + days) / 7) * 7; slot++) {
            if (slot % 7 === 0) body.insertRow();
            const cell = body.rows[body.rows.length - 1].insertCell();
            const day = slot - start + 1;
            if (day < 1 || day > days) continue;

            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.calendarDay = day;
            button.textContent = numerals.format(day);
            const holiday = holidayLabels[schedule?.[`${month + 1}-${day}`]];
            if (holiday) {
                button.classList.add('is-holiday');
                button.title = holiday;
                button.setAttribute('aria-label', `${button.textContent} · ${holiday}`);
                const flag = document.createElement('i');
                flag.className = 'bi bi-flag-fill';
                flag.setAttribute('aria-hidden', 'true');
                if (!monthHolidays.has(holiday)) monthHolidays.set(holiday, []);
                monthHolidays.get(holiday).push(button.textContent);
                button.append(flag);
            }
            if ([0, 6].includes((first.getUTCDay() + day - 1) % 7)) {
                button.dataset.weekend = '';
                const date = new Date(Date.UTC(year, month, day));
                const starts = lessons[date.getUTCDay() === 6 ? 'Saturday' : 'Sunday'];
                if (!holiday && starts && starts <= date.toISOString().slice(0, 10)) {
                    button.dataset.teaching = teacher.teachingLabel;
                }
                button.title = [holiday || button.dataset.teaching, weekendLabel].filter(Boolean).join(' · ');
                button.setAttribute('aria-label', `${button.textContent} · ${button.title}`);
            }
            if (!holiday && button.hasAttribute('data-weekend')) {
                button.classList.add('is-weekend');
                const icon = document.createElement('i');
                icon.className = 'bi bi-calendar2-week';
                icon.setAttribute('aria-hidden', 'true');
                button.append(icon);
            }
            if (Date.UTC(year, month, day) === current) button.setAttribute('aria-current', 'date');
            cell.append(button);
        }
        holidayList.replaceChildren();
        for (const [name, dates] of monthHolidays) {
            const item = document.createElement('li');
            const dateBadge = document.createElement('span');
            dateBadge.textContent = dates.join(', ');
            item.append(dateBadge, name);
            holidayList.append(item);
        }
        holidayList.hidden = monthHolidays.size === 0;
        holidays.querySelector('[data-holiday-coverage]').hidden = Boolean(schedule);
        holidays.hidden = Boolean(schedule) && monthHolidays.size === 0;
        selectDay(selected);
    }

    calendar.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        const year = selected.getUTCFullYear();
        const month = selected.getUTCMonth();
        if (button.dataset.calendarDay) {
            selectDay(new Date(Date.UTC(year, month, Number(button.dataset.calendarDay))));
            return;
        }
        const action = button.dataset.calendarAction;
        if (!action) return;
        selected = action === 'today'
            ? today()
            : new Date(Date.UTC(year, month + (action === 'previous' ? -1 : 1), 1));
        renderMonth();
    });

    calendar.addEventListener('dashboard:refreshed', () => {
        if (calendar.querySelector('[data-teaching-key]')) renderMonth();
        else selectDay(selected);
    });
    renderMonth();
    const liveClockTime = calendar.querySelector('[data-calendar-live-time]');
    if (liveClockTime) {
        const updateLiveClock = () => {
            if (document.hidden) return;
            liveClockTime.textContent = cambodiaClock.format(new Date());
            const currentDay = today();
            if (currentDay.getTime() === schoolDay) return;
            const wasFollowingToday = selected.getTime() === schoolDay;
            schoolDay = currentDay.getTime();
            if (wasFollowingToday) selected = currentDay;
            renderMonth();
        };
        updateLiveClock();
        window.setInterval(updateLiveClock, 1000);
        document.addEventListener('visibilitychange', updateLiveClock);
    }
    if (studentDashboard) {
        window.setInterval(updateLessonStatuses, 1000);
        window.setInterval(refreshStudentLessons, 15000);
        document.addEventListener('visibilitychange', updateLessonStatuses);
        document.addEventListener('visibilitychange', refreshStudentLessons);
    }
    calendar.querySelector('[data-calendar-layout]').hidden = false;
    calendar.querySelector('[data-calendar-controls]').hidden = false;
    calendar.querySelector('[data-calendar-fallback]').hidden = true;
})();

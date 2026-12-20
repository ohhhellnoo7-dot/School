(() => {
    const content = document.getElementById('dashboard-content');
    const button = document.getElementById('dashboard-refresh');
    const status = document.getElementById('dashboard-sync-status');
    if (!content || !button || !status) return;

    let summaryStep = 0;
    function showTeacherSummaries() {
        for (const cycle of content.querySelectorAll('[data-summary-cycle]')) {
            const slides = cycle.querySelectorAll('.summary-slide');
            slides.forEach((slide, index) => {
                slide.setAttribute('aria-hidden', String(index !== summaryStep % slides.length));
            });
        }
    }
    if (content.querySelector('[data-summary-cycle]')) {
        window.setInterval(() => {
            if (document.hidden) return;
            summaryStep++;
            showTeacherSummaries();
        }, 3000);
    }

    let charts = [];
    let monthlyChart;
    let attendanceMode = 'combined';
    let latestPayload;
    let pending = null;
    let sessionExpired = false;
    const fragmentRequests = new Map();
    const weeklyFiltersAreEditing = () => content.querySelector('[data-weekly-filters]:focus-within, [data-weekly-filters][data-dirty]');
    const rosterIsEditing = () => content.querySelector('#class-attendance-roster form:focus-within, #class-attendance-roster form[data-dirty], [data-attendance-edit][aria-busy="true"]');

    function renderCharts(payload) {
        if (typeof Chart === 'undefined') return;
        latestPayload = payload;
        const night = document.documentElement.dataset.bsTheme === 'dark';
        const palette = getComputedStyle(content);
        const color = (name, fallback) => palette.getPropertyValue('--chart-' + name).trim() || fallback;
        const data = payload.charts;
        Chart.defaults.font.family = 'Inter, system-ui, sans-serif';
        Chart.defaults.font.size = 11;
        Chart.defaults.color = palette.getPropertyValue('--muted').trim() || '#98a4ab';
        const axes = () => ({x: {grid: {display: false}, border: {display: false}}, y: {beginAtZero: true, grid: {color: color('grid', night ? '#a7b7d225' : '#83909825')}, border: {display: false}, ticks: {maxTicksLimit: 5, precision: 0}}});
        const create = (id, config) => {
            const canvas = document.getElementById(id);
            if (!canvas) return;
            const chart = new Chart(canvas, config);
            charts.push(chart);
            return chart;
        };
        const options = {maintainAspectRatio: false, animation: false, plugins: {legend: {display: false}}};
        const monthlyCanvas = content.querySelector('#monthlyAttendanceChart');
        if (monthlyCanvas && data.monthlyAttendance) {
            const days = data.monthlyAttendance;
            const monthlyAxes = axes();
            const action = palette.getPropertyValue('--action').trim() || '#007c89';
            const rates = days.map(day => day.rate);
            const dateFormat = new Intl.DateTimeFormat(document.documentElement.lang || undefined, {dateStyle: 'medium', timeZone: 'UTC'});
            const shading = ({chart}) => {
                if (!chart.chartArea) return 'rgba(21, 190, 179, .35)';
                const fill = chart.ctx.createLinearGradient(0, chart.chartArea.top, 0, chart.chartArea.bottom);
                fill.addColorStop(0, 'rgba(21, 190, 179, .56)');
                fill.addColorStop(1, 'rgba(21, 190, 179, .1)');
                return fill;
            };
            monthlyChart = create('monthlyAttendanceChart', {
                type: 'line',
                data: {
                    labels: days.map(day => day.label),
                    datasets: [
                        {
                            label: monthlyCanvas.dataset.rateLabel,
                            data: rates,
                            hidden: attendanceMode === 'column',
                            borderColor: action,
                            borderWidth: 2,
                            backgroundColor: shading,
                            fill: attendanceMode === 'area' ? 'origin' : false,
                            cubicInterpolationMode: 'monotone',
                            pointBackgroundColor: palette.getPropertyValue('--surface').trim() || '#fff',
                            pointRadius: 3.5,
                            pointHoverRadius: 6,
                            pointHitRadius: 8,
                        },
                        {
                            data: days.map(() => 90),
                            borderColor: '#ee981d',
                            borderDash: [5, 4],
                            borderWidth: 1,
                            pointRadius: 0,
                            pointHitRadius: 0,
                            order: 1,
                        },
                        {
                            type: 'bar',
                            label: monthlyCanvas.dataset.rateLabel,
                            data: rates,
                            hidden: attendanceMode === 'area',
                            backgroundColor: shading,
                            hoverBackgroundColor: 'rgba(21, 190, 179, .8)',
                            maxBarThickness: 28,
                            order: 2,
                        },
                    ],
                },
                options: {
                    ...options,
                    layout: {padding: {top: 8, right: 8}},
                    scales: {
                        x: {...monthlyAxes.x, offset: true, ticks: {maxRotation: 0}},
                        y: {...monthlyAxes.y, min: 0, max: 100,
                            title: {display: true, text: monthlyCanvas.dataset.rateLabel},
                            ticks: {stepSize: 25, callback: value => value + '%'},
                        },
                    },
                    interaction: {mode: 'index', intersect: false},
                    plugins: {
                        ...options.plugins,
                        tooltip: {
                            filter: item => item.datasetIndex === (attendanceMode === 'column' ? 2 : 0),
                            callbacks: {
                                title: ([item]) => item ? dateFormat.format(new Date(days[item.dataIndex].date)) : '',
                                label: ({parsed}) => monthlyCanvas.dataset.rateLabel + ': ' + parsed.y + '%',
                                afterLabel: ({dataIndex}) => Object.entries(days[dataIndex].counts)
                                    .map(([status, count]) => monthlyCanvas.dataset[status] + ': ' + count),
                            },
                        },
                    },
                },
            });
            content.querySelectorAll('[data-attendance-mode]').forEach(control => {
                control.setAttribute('aria-pressed', String(control.dataset.attendanceMode === attendanceMode));
            });
        }
        const doughnut = (id, labels, values, colors, cutout = '77%') => create(id, {type: 'doughnut', data: {labels, datasets: [{data: values, backgroundColor: colors, borderWidth: 0, borderRadius: 5}]}, options: {...options, cutout}});
        const attendanceRows = content.querySelectorAll('.attendance-report-row');
        const attendanceColors = ({chart, dataIndex}) => {
            const tone = attendanceRows[dataIndex] ? getComputedStyle(attendanceRows[dataIndex]) : null;
            const dark = tone?.getPropertyValue('--status-accent').trim() || color('present', '#107b36');
            const light = tone?.getPropertyValue('--status-light').trim() || dark;
            if (!chart.chartArea) return dark;
            const fill = chart.ctx.createLinearGradient(0, chart.chartArea.top, 0, chart.chartArea.bottom);
            fill.addColorStop(0, light);
            fill.addColorStop(1, dark);
            return fill;
        };
        doughnut('attendanceChart', ['Present', 'Absent', 'Late', 'Excused'], data.attendance, attendanceColors);
        const teacherValues = data.teacherAttendance || [0, 0, 0, 0];
        const teacherTotal = teacherValues.reduce((sum, value) => sum + value, 0);
        create('teacherAttendanceChart', {type: 'doughnut', data: {labels: teacherTotal ? ['Present', 'Absent', 'Late', 'Excused'] : ['No records'], datasets: [{data: teacherTotal ? teacherValues : [1], backgroundColor: teacherTotal ? ['#329c7c', '#d45669', '#c68b25', '#8d96af'] : ['#dce5e2'], borderWidth: 0}]}, options: {...options, cutout: '77%', plugins: {legend: {display: false}, tooltip: {enabled: teacherTotal > 0}}}});
        const dashboardColor = (name, fallback) => palette.getPropertyValue('--dashboard-' + name).trim() || fallback;
        if (content.querySelector('#revenueChart')) {
            const revenue = data.revenue;
            const peak = Math.max(...revenue);
            const accent = dashboardColor('line', '#007c89');
            const ink = palette.getPropertyValue('--ink').trim() || '#253c34';
            const format = new Intl.NumberFormat(document.documentElement.lang || undefined, {maximumFractionDigits: 2});
            const money = new Intl.NumberFormat(document.documentElement.lang || undefined, {style: 'currency', currency: 'USD'});
            const revenueAxes = axes();

            create('revenueChart', {
                type: 'bar',
                data: {labels: data.labels, datasets: [{
                    data: revenue,
                    backgroundColor: ({raw}) => raw === 0 ? `color-mix(in srgb, ${accent} 22%, transparent)`
                        : raw === peak ? accent : `color-mix(in srgb, ${accent} 62%, transparent)`,
                    borderRadius: 8,
                    borderSkipped: 'bottom',
                    maxBarThickness: 68,
                    minBarLength: 3,
                }]},
                options: {
                    ...options,
                    layout: {padding: {top: 20, right: 8}},
                    scales: {
                        x: {...revenueAxes.x, ticks: {maxRotation: 0}},
                        y: {...revenueAxes.y, suggestedMax: peak > 0 ? peak * 1.1 : 1,
                            border: {...revenueAxes.y.border, dash: [4, 4]},
                            ticks: {...revenueAxes.y.ticks, callback: value => format.format(value)}},
                    },
                    interaction: {mode: 'index', intersect: false},
                    plugins: {...options.plugins, tooltip: {callbacks: {label: ({raw}) => money.format(raw)}}},
                },
                plugins: [{
                    id: 'revenueLabels',
                    afterDatasetsDraw(chart) {
                        const {ctx, chartArea} = chart;
                        const slotWidth = chartArea.width / revenue.length;
                        ctx.save();
                        ctx.font = '600 11px Inter, system-ui, sans-serif';
                        ctx.textAlign = 'center';
                        ctx.textBaseline = 'middle';
                        chart.getDatasetMeta(0).data.forEach(({x, y, base}, index) => {
                            const label = format.format(revenue[index]);
                            const width = ctx.measureText(label).width + 12;
                            if (width > slotWidth - 2) return;
                            const top = Math.min(y, base) - 23;
                            ctx.beginPath();
                            ctx.roundRect(x - width / 2, top, width, 18, 6);
                            ctx.fillStyle = `color-mix(in srgb, ${accent} 14%, ${palette.getPropertyValue('--surface').trim() || '#fff'})`;
                            ctx.fill();
                            ctx.fillStyle = ink;
                            ctx.fillText(label, x, top + 9);
                        });
                        ctx.restore();
                    },
                }],
            });
        }
        const genderColors = [dashboardColor('female', '#e54b99'), dashboardColor('male', '#168be4'), dashboardColor('other', '#8060d6')];
        if (data.gender.some(Boolean)) {
            doughnut('genderChart', ['Female', 'Male', 'Other'], data.gender, genderColors);
        } else {
            create('genderChart', {
                type: 'doughnut',
                data: {datasets: [{data: [1], backgroundColor: palette.getPropertyValue('--border-color').trim(), borderWidth: 0}]},
                options: {...options, cutout: '77%', events: []},
            });
        }
    }

    async function refresh({ automatic = false, afterUndo = false } = {}) {
        if (!content.isConnected || sessionExpired || weeklyFiltersAreEditing() || rosterIsEditing()) return;
        if (afterUndo) {
            // Responses requested before the restore can contain outdated attendance.
            pending?.abort();
            fragmentRequests.forEach(request => request.abort());
            fragmentRequests.clear();
        } else if (pending || fragmentRequests.size || document.hidden || content.querySelector('.attendance-actions[open]')) return;
        const controller = new AbortController();
        pending = controller;
        button.disabled = true;
        content.setAttribute('aria-busy', 'true');
        status.textContent = 'Updating dashboard…';
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const url = new URL(content.dataset.url, window.location.origin);
            if (automatic) url.searchParams.set('automatic', '1');
            const currentSearch = window.location.search;
            const selected = new URLSearchParams(currentSearch);
            for (const key of ['date', 'session', 'weekly_program', 'weekly_grade', 'weekly_class', 'weekly_session', 'attendance_scope', 'class_attendance_date', 'class_attendance_period', 'attendance_class']) {
                if (selected.get(key)) url.searchParams.set(key, selected.get(key));
            }
            const response = await fetch(url, {
                headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                credentials: 'same-origin', cache: 'no-store', signal: controller.signal
            });
            if (response.status === 401 || response.status === 403 || response.redirected) {
                sessionExpired = true;
                status.textContent = 'Your session has ended. Sign in again to refresh.';
                return;
            }
            if (!response.ok) throw new Error('Dashboard request failed');
            const payload = await response.json();
            if (pending !== controller) return;
            if (typeof payload.html !== 'string' || !payload.charts) throw new Error('Invalid dashboard response');
            if (!content.isConnected || fragmentRequests.size || currentSearch !== window.location.search || weeklyFiltersAreEditing() || rosterIsEditing()) {
                status.textContent = 'Dashboard refresh paused while editing attendance.';
                return;
            }
            charts.forEach(chart => chart.destroy());
            charts = [];
            const calendar = content.querySelector('#dashboard-khmer-calendar');
            const calendarFocus = calendar?.contains(document.activeElement) ? document.activeElement : null;
            const modeFocus = content.contains(document.activeElement) ? document.activeElement.dataset.attendanceMode : null;
            const ratesWereOpen = content.querySelector('[data-monthly-rates]')?.open;
            const previousFeed = content.querySelector('[data-attendance-message-feed]');
            const feedScroll = previousFeed?.scrollTop;
            const feedWasFocused = previousFeed && previousFeed === document.activeElement;
            content.innerHTML = payload.html;
            showTeacherSummaries();
            const feed = content.querySelector('[data-attendance-message-feed]');
            if (feed && previousFeed?.dataset.attendanceMessageFeed === feed.dataset.attendanceMessageFeed) {
                feed.scrollTop = feedScroll;
            }
            if (feedWasFocused) feed?.focus({preventScroll: true});
            const rates = content.querySelector('[data-monthly-rates]');
            if (rates && ratesWereOpen) rates.open = true;
            if (calendar) {
                content.querySelector('#dashboard-khmer-calendar')?.replaceWith(calendar);
                calendar.dispatchEvent(new Event('dashboard:refreshed'));
                const day = calendarFocus?.dataset.calendarDay;
                const focus = day ? calendar.querySelector(`[data-calendar-day="${day}"]`) : calendarFocus;
                focus?.focus({preventScroll: true});
            }
            renderCharts(payload);
            if (modeFocus) content.querySelector(`[data-attendance-mode="${modeFocus}"]`)?.focus({preventScroll: true});
            status.textContent = `Updated ${new Date().toLocaleTimeString()} · refreshes every 30 seconds`;
            return true;
        } catch (_) {
            if (pending !== controller) return;
            status.textContent = 'Could not refresh. Showing the last loaded data. Try Refresh again.';
        } finally {
            clearTimeout(timeout);
            if (pending === controller) {
                pending = null;
                button.disabled = sessionExpired;
                content.setAttribute('aria-busy', 'false');
            }
        }
    }

    renderCharts(JSON.parse(document.getElementById('dashboard-initial-data').textContent));
    new MutationObserver(() => {
        if (!latestPayload) return;
        charts.forEach(chart => chart.destroy());
        charts = [];
        renderCharts(latestPayload);
    }).observe(document.documentElement, {attributes: true, attributeFilter: ['data-theme']});
    content.refreshAfterUndo = () => refresh({ automatic: true, afterUndo: true });
    button.addEventListener('click', () => refresh());
    content.addEventListener('click', event => {
        const control = event.target.closest('[data-attendance-mode]');
        if (!control || !monthlyChart) return;
        attendanceMode = control.dataset.attendanceMode;
        content.querySelector('[data-attendance-mode][aria-pressed="true"]')?.setAttribute('aria-pressed', 'false');
        control.setAttribute('aria-pressed', 'true');
        monthlyChart.setDatasetVisibility(0, attendanceMode !== 'column');
        monthlyChart.setDatasetVisibility(2, attendanceMode !== 'area');
        monthlyChart.data.datasets[0].fill = attendanceMode === 'area' ? 'origin' : false;
        monthlyChart.update();
    });
    content.addEventListener('pointerover', event => {
        const dropdown = event.target.closest('.attendance-actions');
        if (dropdown && event.pointerType === 'mouse') dropdown.open = true;
    });
    content.addEventListener('pointerout', event => {
        const dropdown = event.target.closest('.attendance-actions');
        if (dropdown && !dropdown.contains(event.relatedTarget) && !dropdown.contains(document.activeElement)) dropdown.open = false;
    });
    document.addEventListener('click', event => {
        content.querySelectorAll('.attendance-actions[open]').forEach(dropdown => {
            if (!dropdown.contains(event.target)) dropdown.open = false;
        });
    });
    content.addEventListener('keydown', event => {
        const dropdown = event.target.closest('.attendance-actions');
        if (dropdown && event.key === 'Escape') {
            dropdown.open = false;
            dropdown.querySelector('summary').focus();
        }
    });
    content.addEventListener('change', event => {
        if ((event.target.id === 'class-attendance-period' && event.target.value) || event.target.id === 'attendance-report-class') {
            event.target.form.requestSubmit();
            return;
        }
        const attendanceForm = event.target.closest('[data-attendance-edit]');
        if (attendanceForm) {
            const select = attendanceForm.elements.status;
            select.dataset.status = select.value;
            attendanceForm.toggleAttribute('data-dirty', !select.selectedOptions[0].defaultSelected);
            attendanceForm.querySelector('[data-attendance-result]').textContent = '';
        } else {
            event.target.closest('#class-attendance-roster form')?.setAttribute('data-dirty', '');
        }
        const weeklyFilters = event.target.closest('[data-weekly-filters]');
        if (weeklyFilters) weeklyFilters.dataset.dirty = '';
        if ((event.target.id === 'attendance-report-date' && event.target.value) || event.target.id === 'attendance-report-session') {
            event.target.form.requestSubmit();
        }
    });
    async function loadDashboardFragment(fragmentId, source, feedback, filters, focusSelector) {
        const fragment = content.querySelector('#' + fragmentId);
        fragmentRequests.get(fragmentId)?.abort();
        const controller = new AbortController();
        fragmentRequests.set(fragmentId, controller);
        const timeout = setTimeout(() => controller.abort(), 15000);
        feedback.textContent = feedback.dataset.loading;
        const applyFilters = url => {
            for (const [key, value] of filters) {
                if (value) url.searchParams.set(key, value);
                else url.searchParams.delete(key);
            }
        };
        const dataUrl = new URL(content.dataset.url, window.location.origin);
        dataUrl.search = window.location.search;
        applyFilters(dataUrl);
        try {
            const response = await fetch(dataUrl, {
                headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                cache: 'no-store', signal: controller.signal
            });
            if (!response.ok || response.redirected) throw new Error('Dashboard request failed');
            const {html, charts: nextCharts} = await response.json();
            if (!content.isConnected || fragmentRequests.get(fragmentId) !== controller) return;
            const next = new DOMParser().parseFromString(html, 'text/html');
            const replacement = next.getElementById(fragmentId);
            if (!replacement) throw new Error('Missing dashboard section');
            const restoreFocus = source.contains(document.activeElement);
            const attendanceCanvas = fragment.querySelector('#attendanceChart');
            if (attendanceCanvas) {
                replacement.querySelector('#attendanceChart').replaceWith(attendanceCanvas);
                content.querySelector('.attendance-toolbar').replaceWith(next.querySelector('.attendance-toolbar'));
            }
            fragment.replaceWith(replacement);
            if (attendanceCanvas && latestPayload) {
                latestPayload.charts.attendance = nextCharts.attendance;
                const chart = Chart.getChart(attendanceCanvas);
                if (chart) {
                    chart.data.datasets[0].data = nextCharts.attendance;
                    chart.update();
                }
            }
            const pageUrl = new URL(window.location.href);
            applyFilters(pageUrl);
            history.replaceState(history.state, '', pageUrl);
            if (restoreFocus) replacement.querySelector(focusSelector)?.focus({preventScroll: true});
        } catch (_) {
            if (fragmentRequests.get(fragmentId) === controller) feedback.textContent = feedback.dataset.error;
        } finally {
            clearTimeout(timeout);
            if (fragmentRequests.get(fragmentId) === controller) fragmentRequests.delete(fragmentId);
        }
    }

    content.addEventListener('click', event => {
        const reportFilter = event.target.closest('[data-attendance-report-filter]');
        if (reportFilter) {
            const filter = reportFilter.closest('#student-attendance-report').querySelector('select')
                ?? content.querySelector('#attendance-report-date');
            filter?.focus();
            return;
        }

        const reportDownload = event.target.closest('[data-attendance-report-download]');
        if (reportDownload) {
            const report = reportDownload.closest('#student-attendance-report');
            const classLabel = report.querySelector('select')?.selectedOptions[0]?.textContent.trim() ?? '';
            const session = report.querySelector('[data-report-session]').textContent.trim();
            const rows = [...report.querySelectorAll('.attendance-report-row')].map(row => [
                report.dataset.reportDate, session, classLabel,
                row.querySelector('.attendance-report-status > span').textContent.trim(),
                row.querySelector('strong').textContent,
                row.querySelector('small').textContent,
            ]);
            const escapeCell = value => {
                const text = String(value);
                const safe = /^[\s]*[=+\-@]/.test(text) ? "'" + text : text;
                return '"' + safe.replaceAll('"', '""') + '"';
            };
            const csv = [['Date', 'Session', 'Class', 'Status', 'Count', 'Share'], ...rows]
                .map(row => row.map(escapeCell).join(',')).join('\r\n');
            const url = URL.createObjectURL(new Blob(['\ufeff', csv], { type: 'text/csv;charset=utf-8' }));
            const link = document.createElement('a');
            link.href = url;
            link.download = 'attendance-' + report.dataset.reportDate + '.csv';
            link.click();
            window.setTimeout(() => URL.revokeObjectURL(url), 1000);
            return;
        }

        const link = event.target.closest('#class-attendance-day-type a');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        const date = new URL(link.href).searchParams.get('class_attendance_date');
        const feedback = content.querySelector('[data-day-type-status]');
        loadDashboardFragment('class-attendance-roster', link.closest('nav'), feedback,
            [['class_attendance_date', date], ['class_attendance_period', '']], '#class-attendance-day-type [aria-current="true"]');
    });

    content.addEventListener('submit', async event => {
        const fragmentId = event.target.dataset.dashboardFragment;
        if (fragmentId) {
            event.preventDefault();
            const form = event.target;
            const filters = [...new FormData(form)].filter(([key]) => form.elements.namedItem(key).type !== 'hidden' || key === 'class_attendance_date');
            await loadDashboardFragment(fragmentId, form, form.querySelector('[data-fragment-status]'), filters, '[data-dashboard-fragment] select');
            return;
        }
        const form = event.target.closest('[data-attendance-edit]');
        if (!form) return;
        event.preventDefault();
        if (form.getAttribute('aria-busy') === 'true') return;

        const roster = form.closest('#class-attendance-roster');
        const result = form.querySelector('[data-attendance-result]');
        const select = form.elements.status;
        const saveButton = form.querySelector('button');
        const data = new FormData(form);
        form.setAttribute('aria-busy', 'true');
        select.disabled = saveButton.disabled = true;
        result.textContent = '';
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: data,
                headers: {'Accept': 'application/json'},
            });
            if (response.status !== 204) {
                const error = await response.json().catch(() => ({}));
                throw new Error(error.errors?.status?.[0] || roster.dataset.saveError);
            }
            const savedStatus = data.get('status');
            for (const option of select.options) option.defaultSelected = option.value === savedStatus;
            select.value = savedStatus;
            delete form.dataset.dirty;
            result.textContent = roster.dataset.saveSuccess;
        } catch (error) {
            result.textContent = error.message || roster.dataset.saveError;
        } finally {
            select.disabled = saveButton.disabled = false;
            form.removeAttribute('aria-busy');
        }
    });
    const refreshAutomatically = () => refresh({ automatic: true });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshAutomatically(); });
    window.addEventListener('pageshow', event => { if (event.persisted) refreshAutomatically(); });
    setInterval(refreshAutomatically, 60000);
})();
(() => {
    const dialog = document.getElementById('dashboard-announcement-dialog');
    if (typeof dialog?.showModal !== 'function') return;
    const body = dialog.querySelector('[data-announcement-content]');
    let pending;

    document.addEventListener('click', async (event) => {
        const link = event.target.closest('[data-open-announcement], #dashboard-announcement-dialog [data-announcement-step]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        pending?.abort();
        const request = new AbortController();
        pending = request;
        body.textContent = body.dataset.loading;
        if (!dialog.open) dialog.showModal();

        try {
            const response = await fetch(link.href, {
                headers: {'X-Requested-With': 'XMLHttpRequest'},
                signal: request.signal,
                cache: 'no-store',
            });
            if (!response.ok || response.redirected) throw new Error('Class announcement unavailable');
            const html = await response.text();
            if (request.signal.aborted) return;
            body.innerHTML = html;
            body.querySelector('textarea, a')?.focus();
        } catch {
            if (!request.signal.aborted) body.textContent = body.dataset.error;
        } finally {
            if (pending === request) pending = null;
        }
    });

    dialog.addEventListener('close', () => pending?.abort());
})();

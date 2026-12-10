(() => {
    const initializeSalaryCalculator = (dialog) => {
        const form = dialog.querySelector('#salary-calculator-weekday');
        const sliders = [...form.querySelectorAll('input[type="range"]')];
        const estimates = Object.fromEntries(
            [...dialog.querySelectorAll('[data-estimate]')].map((element) => [element.dataset.estimate, element])
        );
        const usd = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' });
        const formatDays = (days) => days === 1 ? '1 day' : `${days} days`;
        const weekdayTeacher = form.querySelector('#salary-weekday-teacher');
        const manualFields = form.querySelectorAll('[data-manual-estimate]');
        const formatHours = (hours) => Number(hours.toFixed(2));

        const update = () => {
            const schedule = weekdayTeacher?.value ? weekdayTeacher.selectedOptions[0].dataset : null;
            manualFields.forEach((field) => { field.hidden = Boolean(schedule); });
            estimates['schedule-label'].hidden = !schedule;
            const formula = estimates['schedule-formula'];
            formula.hidden = !schedule;
            if (schedule) {
                const weeklyHours = formatHours(Number(schedule.weeklyMinutes) / 60);
                const totalHours = formatHours(Number(schedule.monthMinutes) / 60);
                estimates['weekly-hours'].value = `${weeklyHours} h`;
                estimates['total-hours'].value = `${totalHours} h`;
                estimates.total.value = usd.format(Number(schedule.cents) / 100);
                formula.textContent = `${totalHours} h × ${usd.format(Number(formula.dataset.rateCents) / 100)}/h`;
                return;
            }
            const { morning, afternoon, evening, days } = Object.fromEntries(sliders.map((slider) => {
                const selected = slider.valueAsNumber;
                const min = Number(slider.min);
                const progress = 100 * (selected - min) / (Number(slider.max) - min);
                slider.closest('.salary-slider').style.setProperty('--slider-progress', `${progress}%`);
                dialog.querySelector(`[data-hours="${slider.name}"]`).textContent = slider.name === 'days' ? formatDays(selected) : `${selected} h/day`;
                return [slider.name, selected];
            }));
            const pay = (name, hours) => hours * Number(form.elements[name].dataset.hourlyCents) / 100;
            const daytimePay = pay('morning', morning) + pay('afternoon', afternoon);
            const eveningPay = pay('evening', evening);
            const dailyPay = daytimePay + eveningPay;
            estimates.daytime.textContent = usd.format(daytimePay);
            estimates.evening.textContent = usd.format(eveningPay);
            const dailyHours = morning + afternoon + evening;
            estimates.hours.textContent = `${formatHours(dailyHours)} h/day`;
            estimates['weekly-hours'].value = `${formatHours(dailyHours * 5)} h`;
            estimates['total-hours'].value = `${formatHours(dailyHours * days)} h`;
            estimates.daily.textContent = usd.format(dailyPay);
            estimates['formula-days'].textContent = formatDays(days);
            estimates.total.value = usd.format(dailyPay * days);
        };

        document.querySelector('[data-open-salary-calculator]')?.addEventListener('click', () => {
            update();
            dialog.showModal();
        });
        form.addEventListener('input', update);
        form.addEventListener('reset', () => requestAnimationFrame(update));

        const tabs = [...dialog.querySelectorAll('[data-calculator-tab]')];
        const weekend = dialog.querySelector('#salary-calculator-weekend');
        const selectTab = (active) => {
            tabs.forEach((tab) => {
                const selected = tab === active;
                tab.setAttribute('aria-pressed', String(selected));
                tab.classList.toggle('btn-primary', selected);
                tab.classList.toggle('btn-outline-primary', !selected);
                document.getElementById(tab.getAttribute('aria-controls')).hidden = !selected;
            });
        };
        tabs.forEach((tab) => tab.addEventListener('click', () => selectTab(tab)));

        const teacher = weekend.querySelector('#weekend-salary-teacher');
        const approvedRate = weekend.querySelector('#weekend-approved-rate');
        const approvedHours = weekend.querySelector('#weekend-approved-hours');
        const estimateRate = weekend.querySelector('#weekend-estimate-rate');
        const estimateHours = weekend.querySelector('#weekend-estimate-hours');
        const estimateDays = weekend.querySelector('#weekend-estimate-days');
        const number = new Intl.NumberFormat('en-US', { maximumFractionDigits: 2 });
        const renderEstimate = () => {
            const hours = estimateHours.valueAsNumber;
            const days = estimateDays.selectedOptions[0];
            const totalHours = hours * Number(days.dataset.count ?? days.value);
            const minHours = Number(estimateHours.min);
            const progress = (hours - minHours) / (Number(estimateHours.max) - minHours) * 100;
            estimateHours.closest('.salary-slider').style.setProperty('--slider-progress', `${progress}%`);
            weekend.querySelector('#weekend-hours-per-day').value = `${number.format(hours)} h`;
            weekend.querySelector('#weekend-estimated-hours').value = `${number.format(totalHours)} h`;
            weekend.querySelector('#weekend-estimated-pay').value = estimateRate.validity.valid ? usd.format(estimateRate.valueAsNumber * totalHours) : '—';
        };
        const renderSettings = () => {
            const rate = approvedRate.valueAsNumber;
            const day = rate * approvedHours.valueAsNumber;
            const amounts = { hour: rate, day, weekend: day * 2, monthly: day * 2 * 52 / 12 };
            weekend.querySelectorAll('[data-weekend-summary]').forEach((value) => {
                const amount = amounts[value.dataset.weekendSummary];
                value.textContent = approvedRate.validity.valid && Number.isFinite(amount) && amount >= 0 && (value.dataset.weekendSummary === 'hour' || approvedHours.validity.valid)
                    ? usd.format(amount)
                    : '—';
            });
            estimateRate.value = approvedRate.value;
            if (approvedHours.validity.valid) estimateHours.value = approvedHours.value;
            renderEstimate();
        };
        const loadTeacher = () => {
            const { rate, hours } = teacher.selectedOptions[0].dataset;
            approvedRate.value = rate;
            approvedHours.value = hours;
            renderSettings();
        };
        teacher.addEventListener('change', loadTeacher);
        [approvedRate, approvedHours].forEach((input) => input.addEventListener('input', renderSettings));
        [estimateRate, estimateHours, estimateDays].forEach((input) => input.addEventListener('input', renderEstimate));
        if (weekend.querySelector('.text-danger')) renderSettings();
        else loadTeacher();
        update();
        if (weekend.hasAttribute('data-reopen')) {
            selectTab(tabs[1]);
            dialog.showModal();
        } else if (weekdayTeacher) {
            const teacherId = new URLSearchParams(window.location.search).get('calculator_teacher');
            if (teacherId && [...weekdayTeacher.options].some((option) => option.value === teacherId)) {
                weekdayTeacher.value = teacherId;
                update();
                dialog.showModal();
            }
        }
    };
    document.querySelectorAll('#salary-calculator').forEach(initializeSalaryCalculator);
    document.addEventListener('salary-calculator-mounted', event => initializeSalaryCalculator(event.target));
})();

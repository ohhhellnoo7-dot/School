(() => {
    const form = document.querySelector('[data-exam-builder]');
    if (!form) return;

    const sectionList = form.querySelector('[data-section-list]');
    const sectionTemplate = document.querySelector('[data-section-template]');
    const questionTemplate = document.querySelector('[data-question-template]');
    const classSelect = form.querySelector('[data-class-select]');
    let nextSection = [...sectionList.querySelectorAll('[data-section]')]
        .reduce((largest, section) => Math.max(largest, Number(section.dataset.index) + 1), 0);

    const selectedMode = () => form.querySelector('[name="target_mode"]:checked')?.value || 'single';

    function syncTargets() {
        const all = selectedMode() === 'all';
        form.querySelectorAll('[data-single-field]').forEach(field => {
            field.hidden = all;
            field.querySelectorAll('select,input').forEach(input => { input.disabled = all; });
        });
        form.querySelectorAll('[data-all-field]').forEach(field => {
            field.hidden = !all;
            field.querySelectorAll('select,input').forEach(input => { input.disabled = !all; });
        });
        let classSubjects = [];
        if (!all && classSelect?.selectedOptions[0]) {
            try { classSubjects = JSON.parse(classSelect.selectedOptions[0].dataset.subjects || '[]'); } catch (_) { classSubjects = []; }
        }
        sectionList.querySelectorAll('[data-section-subject]').forEach(select => {
            [...select.options].forEach(option => {
                option.disabled = !all && !classSubjects.includes(option.value);
                option.hidden = !all && !classSubjects.includes(option.value);
            });
            if (select.selectedOptions[0]?.disabled) {
                const available = [...select.options].find(option => !option.disabled);
                if (available) select.value = available.value;
            }
        });
    }

    function updateCorrectAnswers(question) {
        const choices = [...question.querySelectorAll('[data-choice-list] input')];
        const select = question.querySelector('[data-choice-fields] select[name$="[answer]"]');
        const previous = select.value;
        select.replaceChildren(new Option('Choose correct answer', ''));
        choices.forEach((choice, index) => select.add(new Option(`${String.fromCharCode(65 + index)} — ${choice.value.trim() || 'Answer choice'}`, String(index))));
        if (choices.some((choice, index) => String(index) === previous)) select.value = previous;
        choices.forEach((choice, index) => {
            const letter = choice.closest('.online-choice-row')?.querySelector('span');
            if (letter) letter.textContent = String.fromCharCode(65 + index);
        });
    }

    function setQuestionType(question) {
        const multipleChoice = question.querySelector('[data-question-type]').value === 'multiple_choice';
        const fields = question.querySelector('[data-choice-fields]');
        fields.hidden = !multipleChoice;
        fields.querySelectorAll('input').forEach(input => {
            input.disabled = !multipleChoice;
            input.required = multipleChoice;
        });
        const answer = fields.querySelector('select[name$="[answer]"]');
        answer.disabled = !multipleChoice;
        answer.required = multipleChoice;
        if (multipleChoice && !fields.querySelector('[data-choice-list] .online-choice-row')) {
            for (let i = 0; i < 4; i++) addChoice(question);
        }
        updateCorrectAnswers(question);
    }

    function addChoice(question, value = '') {
        const choiceList = question.querySelector('[data-choice-list]');
        const choiceIndex = choiceList.querySelectorAll('.online-choice-row').length;
        const sectionIndex = question.closest('[data-section]').dataset.index;
        const questionIndex = question.dataset.index;
        const row = document.createElement('label');
        row.className = 'online-choice-row';
        row.innerHTML = `<span>${String.fromCharCode(65 + choiceIndex)}</span><input class="form-control" maxlength="500" required><button type="button" data-remove-choice aria-label="Remove choice"><i class="bi bi-x"></i></button>`;
        const input = row.querySelector('input');
        input.name = `sections[${sectionIndex}][questions][${questionIndex}][choices][${choiceIndex}]`;
        input.value = value;
        choiceList.append(row);
        updateCorrectAnswers(question);
    }

    function renumber() {
        [...sectionList.querySelectorAll('[data-section]')].forEach((section, sectionNumber) => {
            section.querySelector('[data-section-number]').textContent = sectionNumber + 1;
            [...section.querySelectorAll('[data-question]')].forEach((question, questionNumber) => {
                question.querySelector('[data-question-number]').textContent = questionNumber + 1;
            });
        });
    }

    function updateSectionTotal(section) {
        const total = [...section.querySelectorAll('[data-question-points]')]
            .reduce((sum, input) => sum + (Number.parseInt(input.value, 10) || 0), 0);
        section.querySelector('[data-section-total]').textContent = `${total} ${total === 1 ? 'point' : 'points'}`;
        const guidance = section.querySelector('[data-section-guidance]');
        guidance.textContent = total >= 10 ? 'This subject has at least 10 points.' : `Add ${10 - total} more ${10 - total === 1 ? 'point' : 'points'} for this subject.`;
        guidance.classList.toggle('is-ready', total >= 10);
    }

    function addQuestion(section) {
        const questionList = section.querySelector('[data-question-list]');
        const index = [...questionList.querySelectorAll('[data-question]')]
            .reduce((largest, question) => Math.max(largest, Number(question.dataset.index) + 1), 0);
        const sectionIndex = section.dataset.index;
        const question = questionTemplate.content.firstElementChild.cloneNode(true);
        question.dataset.index = index;
        question.innerHTML = question.innerHTML.replaceAll('__SECTION__', sectionIndex).replaceAll('__QUESTION__', String(index));
        questionList.append(question);
        renumber();
        updateSectionTotal(section);
        question.querySelector('textarea').focus();
    }

    function addSection() {
        const index = nextSection++;
        const section = sectionTemplate.content.firstElementChild.cloneNode(true);
        section.dataset.index = index;
        section.innerHTML = section.innerHTML.replaceAll('__SECTION__', String(index));
        sectionList.append(section);
        syncTargets();
        renumber();
        updateSectionTotal(section);
        section.querySelector('[data-section-subject]').focus();
    }

    form.querySelectorAll('[name="target_mode"]').forEach(input => input.addEventListener('change', syncTargets));
    classSelect?.addEventListener('change', syncTargets);
    form.querySelector('[data-add-section]')?.addEventListener('click', addSection);
    sectionList.addEventListener('click', event => {
        const section = event.target.closest('[data-section]');
        const question = event.target.closest('[data-question]');
        if (event.target.closest('[data-add-question]')) {
            addQuestion(section);
        } else if (event.target.closest('[data-add-choice]')) {
            addChoice(question);
        } else if (event.target.closest('[data-remove-choice]')) {
            event.target.closest('.online-choice-row').remove();
            updateCorrectAnswers(question);
        } else if (event.target.closest('[data-remove-question]')) {
            question.remove();
            renumber();
            updateSectionTotal(section);
        } else if (event.target.closest('[data-remove-section]')) {
            section.remove();
            renumber();
        }
    });
    sectionList.addEventListener('input', event => {
        const section = event.target.closest('[data-section]');
        if (event.target.matches('[data-question-points]')) updateSectionTotal(section);
        if (event.target.closest('[data-choice-list]')) updateCorrectAnswers(event.target.closest('[data-question]'));
    });
    sectionList.addEventListener('change', event => {
        if (event.target.matches('[data-question-type]')) setQuestionType(event.target.closest('[data-question]'));
    });
    sectionList.querySelectorAll('[data-question]').forEach(question => setQuestionType(question));
    sectionList.querySelectorAll('[data-section]').forEach(updateSectionTotal);
    syncTargets();
    renumber();

    form.addEventListener('submit', event => {
        const sections = [...sectionList.querySelectorAll('[data-section]')];
        const subjectNames = sections.map(section => section.querySelector('[data-section-subject]').value);
        const duplicateSubject = subjectNames.length !== new Set(subjectNames).size;
        const belowMinimum = sections.some(section => [...section.querySelectorAll('[data-question-points]')]
            .reduce((sum, input) => sum + (Number.parseInt(input.value, 10) || 0), 0) < 10);
        if (!sections.length || duplicateSubject || belowMinimum) {
            event.preventDefault();
            const target = duplicateSubject
                ? sectionList.querySelector('[data-section-subject]')
                : sectionList.querySelector('[data-section-guidance]') || form.querySelector('[data-add-section]');
            target?.focus();
            target?.scrollIntoView({block: 'center', behavior: 'smooth'});
        }
    });
})();

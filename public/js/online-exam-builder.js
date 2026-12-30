(() => {
    const form = document.querySelector('[data-exam-builder]');
    if (!form) return;

    const questions = form.querySelector('[data-question-list]');
    const template = document.querySelector('[data-question-template]');
    const classSelect = form.querySelector('[data-class-select]');
    const subjectSelect = form.querySelector('[data-subject-select]');
    let nextIndex = [...questions.querySelectorAll('[data-question]')].reduce((largest, question) => Math.max(largest, Number(question.dataset.index) + 1), 0);

    function selectedMode() {
        return form.querySelector('[name="target_mode"]:checked')?.value || 'single';
    }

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
        const activeClass = classSelect?.value;
        if (subjectSelect && activeClass) {
            const options = [...subjectSelect.options];
            options.forEach(option => { option.disabled = option.dataset.classId !== activeClass; });
            const current = subjectSelect.selectedOptions[0];
            if (!current || current.disabled) {
                const next = options.find(option => !option.disabled);
                if (next) subjectSelect.value = next.value;
            }
        }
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
        const index = choiceList.querySelectorAll('.online-choice-row').length;
        const questionIndex = question.dataset.index;
        const row = document.createElement('label');
        row.className = 'online-choice-row';
        row.innerHTML = `<span>${String.fromCharCode(65 + index)}</span><input class="form-control" maxlength="500" required><button type="button" data-remove-choice aria-label="Remove choice"><i class="bi bi-x"></i></button>`;
        const input = row.querySelector('input');
        input.name = `questions[${questionIndex}][choices][${index}]`;
        input.value = value;
        choiceList.append(row);
        updateCorrectAnswers(question);
    }

    function renumberQuestions() {
        [...questions.querySelectorAll('[data-question]')].forEach((question, index) => {
            question.querySelector('[data-question-number]').textContent = index + 1;
        });
    }

    function updateTotal() {
        const total = [...questions.querySelectorAll('[data-question-points]')]
            .reduce((sum, input) => sum + (Number.parseInt(input.value, 10) || 0), 0);
        form.querySelector('[data-question-total]').textContent = `${total} ${total === 1 ? 'point' : 'points'}`;
        const guidance = form.querySelector('[data-question-guidance]');
        guidance.textContent = total >= 10 ? 'Ready to publish.' : `Add ${10 - total} more ${10 - total === 1 ? 'point' : 'points'} to reach the 10-point minimum.`;
        guidance.classList.toggle('is-ready', total >= 10);
    }

    function addQuestion() {
        const index = nextIndex++;
        const question = template.content.firstElementChild.cloneNode(true);
        question.dataset.index = index;
        question.innerHTML = question.innerHTML.replaceAll('__INDEX__', String(index));
        questions.append(question);
        renumberQuestions();
        updateTotal();
        question.querySelector('textarea').focus();
    }

    form.querySelectorAll('[name="target_mode"]').forEach(input => input.addEventListener('change', syncTargets));
    classSelect?.addEventListener('change', syncTargets);
    form.querySelector('[data-add-question]')?.addEventListener('click', addQuestion);
    questions.addEventListener('click', event => {
        const removeQuestion = event.target.closest('[data-remove-question]');
        const removeChoice = event.target.closest('[data-remove-choice]');
        if (removeQuestion) {
            removeQuestion.closest('[data-question]').remove();
            renumberQuestions();
            updateTotal();
        } else if (removeChoice) {
            const question = removeChoice.closest('[data-question]');
            removeChoice.closest('.online-choice-row').remove();
            updateCorrectAnswers(question);
        } else if (event.target.closest('[data-add-choice]')) {
            addChoice(event.target.closest('[data-question]'));
        }
    });
    questions.addEventListener('input', event => {
        if (event.target.matches('[data-question-points]')) updateTotal();
        if (event.target.closest('[data-choice-list]')) updateCorrectAnswers(event.target.closest('[data-question]'));
    });
    questions.addEventListener('change', event => {
        if (event.target.matches('[data-question-type]')) setQuestionType(event.target.closest('[data-question]'));
    });
    questions.querySelectorAll('[data-question]').forEach(question => setQuestionType(question));
    syncTargets();
    renumberQuestions();
    updateTotal();

    form.addEventListener('submit', event => {
        const total = [...questions.querySelectorAll('[data-question-points]')]
            .reduce((sum, input) => sum + (Number.parseInt(input.value, 10) || 0), 0);
        if (!questions.querySelector('[data-question]') || total < 10) {
            event.preventDefault();
            form.querySelector('[data-add-question]').focus();
            form.querySelector('[data-question-guidance]').scrollIntoView({block: 'center', behavior: 'smooth'});
        }
    });
})();

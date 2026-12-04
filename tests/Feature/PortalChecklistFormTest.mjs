import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import {runInNewContext} from 'node:vm';

const template = readFileSync(new URL('../../resources/views/portal/form.blade.php', import.meta.url), 'utf8');
const scripts = [...template.matchAll(/<script>([\s\S]*?)<\/script>/g)].map((match) => match[1]);
const fieldScript = scripts[0];
const checklistScript = scripts[1];
const stepScript = scripts[2];

/** A stand-in for the elements the scripts read, keyed by the selectors they use. */
const element = (properties = {}, selectors = {}) => {
    const listeners = new Map();
    const attributes = new Map();
    const classes = new Set();

    return Object.assign({
        hidden: false,
        disabled: false,
        dataset: {},
        listeners,
        attributes,
        classList: {toggle: (name, on) => (on ? classes.add(name) : classes.delete(name)), contains: (name) => classes.has(name)},
        setAttribute: (name, value) => attributes.set(name, value),
        removeAttribute: (name) => attributes.delete(name),
        addEventListener: (name, listener) => listeners.set(name, listener),
        querySelector: (selector) => (selectors[selector] ?? [null])[0] ?? null,
        querySelectorAll: (selector) => selectors[selector] ?? [],
    }, properties);
};

const fileList = (names) => names.map((name) => ({name, size: name.endsWith('.big.pdf') ? 11 * 1024 * 1024 : 2048}));

test('every non-visa category offers recommended workers while quantity fields keep their category', () => {
    const category = element({selectedOptions: []});
    const groups = ['DLS', 'VA', 'CPA', 'recommended-workers'].map((code) => {
        const input = element({type: code === 'recommended-workers' ? 'select-one' : 'number'});

        return {code, input, group: element({dataset: {portalFields: code}}, {'input, select': [input]})};
    });
    const form = element({}, {
        '[data-portal-category]': [category],
        '[data-portal-fields]': groups.map(({group}) => group),
    });
    runInNewContext(fieldScript, {document: {querySelectorAll: () => [form]}});

    for (const code of ['DLS', 'WR', 'CJC', 'RC', 'RM', 'RN', 'AP', 'AN', 'AFN', 'O', 'AC', 'VA', '']) {
        category.selectedOptions = [{dataset: {categoryCode: code, supportsRecommendedWorkers: code && code !== 'VA' ? '1' : '0'}}];
        category.listeners.get('change')();

        for (const {code: fieldCode, input, group} of groups) {
            const visible = fieldCode === 'recommended-workers' ? code !== '' && code !== 'VA' : fieldCode === code;
            assert.equal(group.hidden, !visible, `${code || 'no category'}: ${fieldCode} visibility`);
            assert.equal(input.disabled, !visible, `${code || 'no category'}: ${fieldCode} enabled`);
            assert.equal(input.required, visible, `${code || 'no category'}: ${fieldCode} required`);
        }
    }
});

/**
 * One upload row of the checklist, with its file input and, optionally, a reuse choice, an explanation box,
 * and saved files that can be removed (with the "No longer required" notice and the upload controls).
 */
const checklistRow = ({key, dataset = {}, required = '1', serverProvided = 'none', serverState = '', exception = false, link = null, removableFiles = false, requiredFile = false} = {}) => {
    const fileInput = element({files: [], required: false, dataset: {maxBytes: String(10 * 1024 * 1024), maxLabel: '10 MB'}});
    const reason = exception ? element({value: '', type: 'textarea'}) : null;
    const panel = exception ? element({}, {textarea: [reason]}) : null;
    const reviewState = element({textContent: '', className: ''});
    const review = element({}, {'[data-review-state]': [reviewState]});
    const linkSelect = link ? element({value: '', dataset: {linkLabel: link}, selectedOptions: []}) : null;
    const notice = removableFiles ? element() : null;
    const controls = removableFiles ? element() : null;
    const removeBox = removableFiles ? element({checked: false}) : null;
    const row = element({dataset: {checklistRequirement: key, required, serverProvided, serverState, ...(removableFiles ? {removableFiles: ''} : {}), ...dataset}}, {
        'input[type="file"]': [fileInput],
        '[data-exception-panel]': panel ? [panel] : [],
        '[data-attested-select]': linkSelect ? [linkSelect] : [],
        '[data-no-longer-required]': notice ? [notice] : [],
        '[data-upload-controls]': controls ? [controls] : [],
        '[data-remove-document]': removeBox ? [removeBox] : [],
        '[data-required-file]': requiredFile ? [fileInput] : [],
    });

    return {row, fileInput, reason, panel, review, reviewState, linkSelect, notice, controls, removeBox};
};

/** A review line made from the template, as the script adds it for a row the page did not list. */
const templateReviewRow = () => {
    const label = element({textContent: ''});
    const state = element({textContent: '', className: ''});

    return element({label, state}, {'[data-review-label]': [label], '[data-review-state]': [state]});
};

/**
 * $rows are listed on the review when the page loads; $otherRows (category 9) and $laterRows (category 7)
 * are not, so the script has to add their review lines from the template.
 */
const createChecklistForm = ({category = '7', workers = '', files = [], maxFileUploads = '20', recommended = null, fixedRecommended = null, holdsDemandLetter = '0', rows = [], laterRows = [], otherRows = []} = {}) => {
    const workerInput = element({value: workers, type: 'number'});
    const belowThreshold = element({dataset: {checklistRequirement: '3', requiredAboveWorkers: '5'}});
    const visaGroup = element({dataset: {checklistCategory: '7', workerField: 'required_visa_attestation'}}, {
        '[data-checklist-requirement]': [belowThreshold, ...rows.map((row) => row.row), ...laterRows.map((row) => row.row)],
    });
    const otherGroup = element({dataset: {checklistCategory: '9', workerField: ''}}, {'[data-checklist-requirement]': otherRows.map((row) => row.row)});
    const reviewList = element({children: [], appendChild(child) { this.children = this.children.filter((existing) => existing !== child).concat(child); }});
    const reviewTemplate = element({content: {firstElementChild: {cloneNode: templateReviewRow}}});
    const uploadPanel = element();
    const letterPanel = element();
    const letterSelect = element({dataset: {attestedFor: 'portal', requiredWhenActive: '1'}, closest: () => letterPanel, options: [], value: ''});
    const copyInput = element({dataset: {attestedFor: 'upload', requiredWhenActive: '1'}, closest: () => uploadPanel});
    const source = {value: 'portal'};
    const attestedChoice = element({}, {
        '[data-attested-for]': [letterSelect, copyInput],
    });
    attestedChoice.querySelector = (selector) => selector === '[data-attested-source]:checked' ? source : null;
    const fileInputs = files.map(({names, maxBytes = String(10 * 1024 * 1024)}) => element({
        files: fileList(names),
        dataset: {maxBytes, maxLabel: '10 MB'},
    }));
    const categorySelect = element({value: category, selectedOptions: [{dataset: {holdsDemandLetter}}]});
    const card = element();
    const noChecklist = element();
    const demandLetterInput = element({type: 'file'});
    const demandLetter = element({}, {input: [demandLetterInput]});
    const recommendedInput = recommended === null ? null : element({value: recommended, type: 'select-one'});
    const fixed = fixedRecommended === null ? null : element({dataset: {fixedRecommendedWorkers: fixedRecommended}});
    const limitAlert = element({textContent: '', scrollIntoView: () => {}});
    const selectors = {
        '[data-portal-category]': [categorySelect],
        '[data-checklist-card]': [card],
        '[data-no-checklist]': [noChecklist],
        '[data-demand-letter-field]': [demandLetter],
        '[data-upload-limit-alert]': [limitAlert],
        '[name="required_visa_attestation"]': [workerInput],
        '[data-checklist-category]': [visaGroup, otherGroup],
        '[data-attested-choice]': [attestedChoice],
        '[data-attested-select]': [letterSelect],
        'input[type="file"]': [...fileInputs, ...[...rows, ...laterRows, ...otherRows].map((row) => row.fileInput)],
        '[data-review-list]': [reviewList],
        '[data-review-row-template]': [reviewTemplate],
    };
    if (recommendedInput) {
        selectors['[data-recommended-workers]'] = [recommendedInput];
    }
    if (fixed) {
        selectors['[data-fixed-recommended-workers]'] = [fixed];
    }
    for (const row of rows) {
        selectors[`[data-review-row="${row.row.dataset.checklistRequirement}"]`] = [row.review];
    }
    const form = element({dataset: {maxFileUploads, maxPostBytes: '0'}}, selectors);

    runInNewContext(checklistScript, {document: {querySelectorAll: () => [form]}, parseInt, isNaN, Array});

    const submit = () => {
        let prevented = false;
        form.listeners.get('submit')({preventDefault: () => { prevented = true; }});

        return prevented;
    };
    const change = () => form.listeners.get('change')({target: {}});

    return {form, categorySelect, card, noChecklist, visaGroup, otherGroup, belowThreshold, workerInput, attestedChoice, source, letterSelect, copyInput, letterPanel, uploadPanel, limitAlert, submit, change, recommendedInput, demandLetter, demandLetterInput, reviewList};
};

test('the review lists only the selected category, adding lines for another category or more recommended workers', () => {
    const letters = checklistRow({key: '1', dataset: {rowLabel: '1. Demand letters and authorization'}});
    const worker = checklistRow({key: '11-1', dataset: {recommendedSlot: '1', rowLabel: '11. Recommended Worker 1'}});
    const otherLetters = checklistRow({key: '21', dataset: {rowLabel: '1. Application letters'}});
    const form = createChecklistForm({recommended: '0', rows: [letters], laterRows: [worker], otherRows: [otherLetters]});
    const listed = () => form.reviewList.children.filter((line) => !line.hidden).map((line) => line.label?.textContent ?? line.dataset.reviewRow ?? 'server line');

    assert.deepEqual(listed(), ['server line'], 'only the selected category is listed, with no recommended worker');

    form.recommendedInput.value = '1';
    form.recommendedInput.listeners.get('change')();
    assert.deepEqual(listed(), ['server line', '11. Recommended Worker 1']);
    const workerLine = form.reviewList.children.at(-1);
    assert.equal(workerLine.dataset.reviewRow, '11-1');
    assert.equal(workerLine.state.textContent, 'Missing');

    form.categorySelect.value = '9';
    form.categorySelect.listeners.get('change')();
    assert.deepEqual(listed(), ['1. Application letters']);
    assert.equal(letters.review.hidden, true);

    form.categorySelect.value = '7';
    form.categorySelect.listeners.get('change')();
    assert.deepEqual(listed(), ['server line', '11. Recommended Worker 1'], 'switching back reuses the lines in checklist order');
});

test('only the selected category shows its required documents', () => {
    const form = createChecklistForm({category: '7'});

    assert.equal(form.visaGroup.hidden, false);
    assert.equal(form.visaGroup.disabled, false);
    assert.equal(form.otherGroup.hidden, true);
    assert.equal(form.otherGroup.disabled, true);
    assert.equal(form.card.hidden, false);
    assert.equal(form.noChecklist.hidden, true);

    form.categorySelect.value = '12';
    form.categorySelect.listeners.get('change')();

    assert.equal(form.visaGroup.hidden, true);
    assert.equal(form.visaGroup.disabled, true);
    assert.equal(form.card.hidden, true);
    assert.equal(form.noChecklist.hidden, false);
});

for (const [workers, applies] of [['', false], ['5', false], ['6', true]]) {
    test(`company-wide documents ${applies ? 'appear' : 'stay hidden'} for ${workers || 'no'} workers`, () => {
        const form = createChecklistForm({workers});

        assert.equal(form.belowThreshold.hidden, !applies);
        assert.equal(form.belowThreshold.disabled, !applies);
    });
}

test('changing the number of workers updates the company-wide documents', () => {
    const form = createChecklistForm({workers: '3'});

    form.workerInput.value = '8';
    form.form.listeners.get('input')({target: form.workerInput});

    assert.equal(form.belowThreshold.hidden, false);
});

test('each recommended worker gets their own documents, and only up to the number chosen', () => {
    const first = checklistRow({key: '11-1', dataset: {recommendedSlot: '1'}});
    const second = checklistRow({key: '11-2', dataset: {recommendedSlot: '2'}});
    const form = createChecklistForm({recommended: '', rows: [first, second]});

    assert.deepEqual([first.row.hidden, second.row.hidden], [true, true]);
    assert.deepEqual([first.review.hidden, second.review.hidden], [true, true]);

    for (const [value, visible] of [['1', [true, false]], ['2', [true, true]], ['0', [false, false]]]) {
        form.recommendedInput.value = value;
        form.recommendedInput.listeners.get('change')();

        assert.deepEqual([!first.row.hidden, !second.row.hidden], visible, `recommended workers ${value}`);
        assert.deepEqual([!first.row.disabled, !second.row.disabled], visible);
        assert.deepEqual([!first.review.hidden, !second.review.hidden], visible);
    }
});

test('a recommended worker row needs its file only while that worker is part of the application', () => {
    const first = checklistRow({key: '11-1', dataset: {recommendedSlot: '1'}, requiredFile: true});
    const form = createChecklistForm({recommended: '0', rows: [first]});

    assert.equal(first.fileInput.required, false);

    form.recommendedInput.value = '1';
    form.recommendedInput.listeners.get('change')();
    assert.equal(first.fileInput.required, true);
});

test('a draft row that no longer applies keeps its saved files visible so they can be removed', () => {
    const second = checklistRow({key: '11-2', dataset: {recommendedSlot: '2'}, serverProvided: 'files', serverState: 'Already uploaded: worker-2.pdf', removableFiles: true, requiredFile: true});
    const third = checklistRow({key: '11-3', dataset: {recommendedSlot: '3'}});
    const form = createChecklistForm({recommended: '1', rows: [second, third]});

    assert.equal(second.row.hidden, false);
    assert.equal(second.row.disabled, false);
    assert.equal(second.notice.hidden, false);
    assert.equal(second.controls.hidden, true);
    assert.equal(second.controls.disabled, true);
    assert.equal(second.fileInput.required, false);
    assert.equal(second.review.hidden, true);
    assert.deepEqual([third.row.hidden, third.row.disabled], [true, true]);

    form.recommendedInput.value = '2';
    form.recommendedInput.listeners.get('change')();
    assert.equal(second.notice.hidden, true);
    assert.equal(second.controls.hidden, false);
    assert.equal(second.controls.disabled, false);
    assert.equal(second.fileInput.required, true);
    assert.equal(second.review.hidden, false);
    assert.equal(second.reviewState.textContent, 'Already uploaded: worker-2.pdf');

    form.categorySelect.value = '9';
    form.categorySelect.listeners.get('change')();
    assert.deepEqual([second.row.hidden, second.row.disabled], [true, true]);
});

test('a returned token keeps the recommended workers it was submitted with', () => {
    const first = checklistRow({key: '11-1', dataset: {recommendedSlot: '1'}});
    const second = checklistRow({key: '11-2', dataset: {recommendedSlot: '2'}});
    createChecklistForm({fixedRecommended: '1', rows: [first, second]});

    assert.deepEqual([first.row.hidden, second.row.hidden], [false, true]);
});

test('the separate demand letter upload is hidden when the category checklist holds the demand letter', () => {
    const form = createChecklistForm({holdsDemandLetter: '1'});

    assert.equal(form.demandLetter.hidden, true);
    assert.equal(form.demandLetterInput.disabled, true);

    form.categorySelect.selectedOptions = [{dataset: {holdsDemandLetter: '0'}}];
    form.categorySelect.listeners.get('change')();

    assert.equal(form.demandLetter.hidden, false);
    assert.equal(form.demandLetterInput.disabled, false);
});

test('an explanation can be given only while no file is chosen, and the review shows what will be sent', () => {
    const wages = checklistRow({key: '9', exception: true});
    const form = createChecklistForm({rows: [wages]});

    assert.equal(wages.panel.hidden, false);
    assert.equal(wages.reason.disabled, false);
    assert.equal(wages.reviewState.textContent, 'Missing');
    assert.equal(wages.reviewState.className, 'text-danger fw-semibold');

    wages.reason.value = 'The company started hiring Bangladeshi workers this month.';
    form.change();
    assert.equal(wages.reviewState.textContent, 'Explained why it is not available');

    wages.fileInput.files = fileList(['wages.pdf']);
    form.change();
    assert.equal(wages.panel.hidden, true);
    assert.equal(wages.reason.disabled, true);
    assert.equal(wages.reviewState.textContent, 'New file chosen: wages.pdf');
});

test('the review counts an accepted explanation of a closed section as provided', () => {
    const closed = checklistRow({key: '9', serverProvided: 'explained', serverState: 'Explained why it is not available'});
    const open = checklistRow({key: '6', exception: true, serverProvided: 'explained', serverState: 'Explained why it is not available'});
    createChecklistForm({rows: [closed, open]});

    assert.equal(closed.reviewState.textContent, 'Explained why it is not available');
    assert.equal(closed.reviewState.className, 'text-secondary');
    assert.equal(open.panel.hidden, false);
    assert.equal(open.reviewState.textContent, 'Missing', 'an open section follows its explanation box, which is empty here');
});

test('the review shows saved, reused and optional documents', () => {
    const saved = checklistRow({key: '1', serverProvided: 'files', serverState: 'Already uploaded: letters.pdf'});
    const reused = checklistRow({key: '4', link: 'Reused verified file'});
    const optional = checklistRow({key: '10', required: '0'});
    const form = createChecklistForm({rows: [saved, reused, optional]});

    assert.equal(saved.reviewState.textContent, 'Already uploaded: letters.pdf');
    assert.equal(optional.reviewState.textContent, 'Not provided (optional)');
    assert.equal(optional.reviewState.className, 'text-secondary');

    reused.linkSelect.value = '55';
    reused.linkSelect.selectedOptions = [{text: 'DLS-00000001 · Harbour Company · profile.pdf'}];
    form.change();
    assert.equal(reused.reviewState.textContent, 'Reused verified file: DLS-00000001 · Harbour Company · profile.pdf');
});

test('the attested demand letter is either chosen from the portal or uploaded, never both', () => {
    const form = createChecklistForm();

    assert.equal(form.letterSelect.disabled, false);
    assert.equal(form.letterSelect.required, true);
    assert.equal(form.copyInput.disabled, true);
    assert.equal(form.uploadPanel.hidden, true);

    form.source.value = 'upload';
    form.attestedChoice.listeners.get('change')();

    assert.equal(form.letterSelect.disabled, true);
    assert.equal(form.letterPanel.hidden, true);
    assert.equal(form.copyInput.disabled, false);
    assert.equal(form.copyInput.required, true);
});

for (const [label, files, message] of [
    ['a file that is not a PDF', [{names: ['visa.png']}], 'visa.png is not a PDF. Upload PDF files only.'],
    ['a file over its size limit', [{names: ['scan.big.pdf']}], 'scan.big.pdf is larger than 10 MB.'],
    ['more files than the server accepts at once', [{names: ['1.pdf', '2.pdf']}, {names: ['3.pdf']}], 'You selected 3 files, but at most 2 can be sent at once. Save a draft with some of them, then add the rest.'],
]) {
    test(`submitting ${label} is stopped with a message`, () => {
        const form = createChecklistForm({files, maxFileUploads: '2'});

        assert.equal(form.submit(), true);
        assert.equal(form.limitAlert.hidden, false);
        assert.equal(form.limitAlert.textContent, message);
    });
}

test('valid PDF uploads are sent', () => {
    const form = createChecklistForm({files: [{names: ['visa-1.pdf', 'visa-2.pdf']}]});

    assert.equal(form.submit(), false);
    assert.equal(form.limitAlert.hidden, true);
});

/** The four steps of the form, with their navigation, Back/Next buttons and the final submit button. */
const createStepForm = ({initialStep = '1'} = {}) => {
    const steps = ['1', '2', '3', '4'].map((formStep) => element({dataset: {formStep}}));
    const targets = steps.map((step) => element({dataset: {stepTarget: step.dataset.formStep}}));
    const next = element({dataset: {stepGo: 'next'}});
    const back = element({dataset: {stepGo: 'back'}});
    const submit = element();
    const nav = element({hidden: true});
    const controls = element({hidden: true});
    const headings = steps.map(() => element({focused: false, focus() { this.focused = true; }}));
    const selectors = {
        '[data-form-step]': steps,
        '[data-step-target]': targets,
        '[data-step-go="next"]': [next],
        '[data-step-go="back"]': [back],
        '[data-final-action]': [submit],
        '[data-step-nav], [data-step-controls]': [nav, controls],
    };
    headings.forEach((heading, index) => { selectors[`#portal-step-${index + 1}-title`] = [heading]; });
    const form = element({dataset: {initialStep}}, selectors);
    const timers = [];

    runInNewContext(stepScript, {document: {querySelectorAll: () => [form]}, parseInt, Math, Array, setTimeout: (callback) => timers.push(callback)});

    const visibleStep = () => steps.filter((step) => !step.hidden).map((step) => step.dataset.formStep);
    const click = (button) => form.listeners.get('click')({target: {closest: () => button}, preventDefault: () => {}});
    const invalid = (step) => {
        form.listeners.get('invalid')({target: {closest: () => step}});
    };
    const flushTimers = () => timers.splice(0).forEach((callback) => callback());

    return {steps, targets, next, back, submit, nav, controls, headings, visibleStep, click, invalid, flushTimers};
};

test('the form shows one step at a time once the script runs, and submits only from the last step', () => {
    const form = createStepForm();

    assert.equal(form.nav.hidden, false);
    assert.equal(form.controls.hidden, false);
    assert.deepEqual(form.visibleStep(), ['1']);
    assert.equal(form.back.hidden, true);
    assert.equal(form.submit.hidden, true);
    assert.equal(form.targets[0].attributes.get('aria-current'), 'step');

    form.click(form.next);
    assert.deepEqual(form.visibleStep(), ['2']);
    assert.equal(form.headings[1].focused, true);
    assert.equal(form.targets[0].attributes.has('aria-current'), false);

    form.click(form.targets[3]);
    assert.deepEqual(form.visibleStep(), ['4']);
    assert.equal(form.next.hidden, true);
    assert.equal(form.submit.hidden, false);

    form.click(form.back);
    assert.deepEqual(form.visibleStep(), ['3']);
    assert.equal(form.submit.hidden, true);
});

test('the form opens on the step with the first error', () => {
    const form = createStepForm({initialStep: '3'});

    assert.deepEqual(form.visibleStep(), ['3']);
    assert.equal(form.headings[2].focused, false);
});

test('a required field left empty in another step opens that step when submitting', () => {
    const form = createStepForm({initialStep: '4'});

    form.invalid(form.steps[0]);
    form.invalid(form.steps[1]);
    assert.deepEqual(form.visibleStep(), ['1']);

    form.flushTimers();
    form.click(form.targets[3]);
    form.invalid(form.steps[3]);
    assert.deepEqual(form.visibleStep(), ['4']);
});

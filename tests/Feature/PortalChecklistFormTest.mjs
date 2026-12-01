import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import {runInNewContext} from 'node:vm';

const template = readFileSync(new URL('../../resources/views/portal/form.blade.php', import.meta.url), 'utf8');
const script = [...template.matchAll(/<script>([\s\S]*?)<\/script>/g)][1][1];

/** A stand-in for the elements the checklist script reads, keyed by the selectors it uses. */
const element = (properties = {}, selectors = {}) => {
    const listeners = new Map();

    return Object.assign({
        hidden: false,
        disabled: false,
        dataset: {},
        listeners,
        addEventListener: (name, listener) => listeners.set(name, listener),
        querySelector: (selector) => (selectors[selector] ?? [null])[0] ?? null,
        querySelectorAll: (selector) => selectors[selector] ?? [],
    }, properties);
};

const createChecklistForm = ({category = '7', workers = '', files = [], maxFileUploads = '20'} = {}) => {
    const workerInput = element({value: workers, type: 'number'});
    const belowThreshold = element({dataset: {requiredAboveWorkers: '5'}});
    const visaGroup = element({dataset: {checklistCategory: '7', workerField: 'required_visa_attestation'}}, {
        '[data-required-above-workers]': [belowThreshold],
    });
    const otherGroup = element({dataset: {checklistCategory: '9', workerField: ''}}, {'[data-required-above-workers]': []});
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
        files: names.map((name) => ({name, size: name.endsWith('.big.pdf') ? 11 * 1024 * 1024 : 2048})),
        dataset: {maxBytes, maxLabel: '10 MB'},
    }));
    const categorySelect = element({value: category});
    const card = element();
    const limitAlert = element({textContent: '', scrollIntoView: () => {}});
    const form = element({dataset: {maxFileUploads, maxPostBytes: '0'}}, {
        '[data-portal-category]': [categorySelect],
        '[data-checklist-card]': [card],
        '[data-upload-limit-alert]': [limitAlert],
        '[name="required_visa_attestation"]': [workerInput],
        '[data-checklist-category]': [visaGroup, otherGroup],
        '[data-attested-choice]': [attestedChoice],
        '[data-attested-select]': [letterSelect],
        'input[type="file"]': fileInputs,
    });

    runInNewContext(script, {document: {querySelectorAll: () => [form]}, parseInt, isNaN, Array});

    const submit = () => {
        let prevented = false;
        form.listeners.get('submit')({preventDefault: () => { prevented = true; }});

        return prevented;
    };

    return {form, categorySelect, card, visaGroup, otherGroup, belowThreshold, workerInput, attestedChoice, source, letterSelect, copyInput, letterPanel, uploadPanel, limitAlert, submit};
};

test('only the selected category shows its required documents', () => {
    const form = createChecklistForm({category: '7'});

    assert.equal(form.visaGroup.hidden, false);
    assert.equal(form.visaGroup.disabled, false);
    assert.equal(form.otherGroup.hidden, true);
    assert.equal(form.otherGroup.disabled, true);
    assert.equal(form.card.hidden, false);

    form.categorySelect.value = '12';
    form.categorySelect.listeners.get('change')();

    assert.equal(form.visaGroup.hidden, true);
    assert.equal(form.visaGroup.disabled, true);
    assert.equal(form.card.hidden, true);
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

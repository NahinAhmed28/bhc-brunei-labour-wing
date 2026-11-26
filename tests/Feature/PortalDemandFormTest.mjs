import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import {runInNewContext} from 'node:vm';

const template = readFileSync(new URL('../../resources/views/portal/form.blade.php', import.meta.url), 'utf8');
const script = template.match(/<script>([\s\S]*?)<\/script>/)[1];

const createDemandForm = (initialCode) => {
    const listeners = new Map();
    const category = {
        selectedOptions: [{dataset: {categoryCode: initialCode}}],
        addEventListener: (name, listener) => listeners.set(name, listener),
    };
    const groups = ['DLS', 'VA', 'CPA', 'DLS'].map((code, index) => {
        const inputs = index === 3
            ? [{type: 'hidden'}, {type: 'checkbox'}]
            : [{type: 'number'}];

        return {dataset: {portalFields: code}, hidden: false, inputs, querySelectorAll: () => inputs};
    });
    const form = {querySelector: () => category, querySelectorAll: () => groups};

    runInNewContext(script, {document: {querySelectorAll: () => [form]}});

    return {
        groups,
        select(code) {
            category.selectedOptions = code ? [{dataset: {categoryCode: code}}] : [];
            listeners.get('change')();
        },
    };
};

for (const code of ['DLS', 'VA', 'CPA', 'OTHER', '']) {
    test(`initial ${code || 'empty'} category enables only its applicable demand controls`, () => {
        const {groups} = createDemandForm(code);

        for (const group of groups) {
            const isApplicable = group.dataset.portalFields === code;
            assert.equal(group.hidden, !isApplicable);
            for (const input of group.inputs) {
                assert.equal(input.disabled, !isApplicable);
                if (input.type === 'number') assert.equal(input.required, isApplicable);
            }
        }
    });
}

test('changing service category removes irrelevant fields from submission and required validation', () => {
    const form = createDemandForm('DLS');

    for (const code of ['VA', 'CPA', 'DLS', '']) {
        form.select(code);
        const enabledNumbers = form.groups.filter((group) => group.inputs[0].type === 'number' && !group.inputs[0].disabled);
        assert.deepEqual(enabledNumbers.map((group) => group.dataset.portalFields), code ? [code] : []);
        assert.equal(form.groups[3].inputs.some((input) => !input.disabled), code === 'DLS');
    }
});

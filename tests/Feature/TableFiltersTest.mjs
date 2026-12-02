import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import {runInNewContext} from 'node:vm';

const script = readFileSync(new URL('../../public/assets/js/table-filters.js', import.meta.url), 'utf8');

const createFilterForm = () => {
    const requests = [];
    const history = [];
    const timers = new Map();
    let nextTimerId = 0;
    const element = (properties = {}) => {
        const listeners = new Map();

        return {
            hidden: true,
            textContent: '',
            attributes: {},
            setAttribute(name, value) { this.attributes[name] = value; },
            addEventListener: (name, listener) => listeners.set(name, listener),
            dispatch: (name, event) => listeners.get(name)?.(event),
            ...properties,
        };
    };
    const fields = {
        q: element({name: 'q', type: 'text', value: ''}),
        module: element({name: 'module', type: 'select-one', value: ''}),
        from_date: element({name: 'from_date', type: 'hidden', value: ''}),
        drafts: element({name: 'drafts', type: 'checkbox', value: '1', checked: false}),
    };
    fields.from_date._flatpickr = {clear: (triggerChange) => {
        assert.equal(triggerChange, false);
        fields.from_date.value = '';
    }};
    const results = element({innerHTML: 'Original results'});
    const status = element();
    const errorMessage = element();
    const clearFilters = element();
    const form = element({
        action: 'https://platform.test/audit',
        dataset: {liveFilter: 'audit-results'},
        querySelector: () => clearFilters,
        querySelectorAll: () => Object.values(fields),
    });

    runInNewContext(script, {
        document: {
            addEventListener: (name, listener) => listener(),
            querySelectorAll: () => [form],
            querySelector: (selector) => selector.includes('status') ? status : errorMessage,
            getElementById: () => results,
        },
        window: {history: {replaceState: (state, title, url) => history.push(url.toString())}},
        URL,
        URLSearchParams,
        AbortController,
        FormData: class {
            forEach(callback) {
                Object.values(fields).filter((field) => field.type !== 'checkbox' || field.checked)
                    .forEach((field) => callback(field.value, field.name));
            }
        },
        DOMParser: class {
            parseFromString(html) {
                return {getElementById: (id) => html.includes(id) ? {innerHTML: html.split('|')[1]} : null};
            }
        },
        fetch: (url, options) => new Promise((resolve) => {
            requests.push({
                url,
                options,
                complete: (html) => resolve({ok: true, text: async () => `audit-results|${html}`}),
                respond: resolve,
            });
        }),
        setTimeout: (callback) => {
            timers.set(++nextTimerId, callback);

            return nextTimerId;
        },
        clearTimeout: (id) => timers.delete(id),
    });

    return {
        form, fields, results, status, errorMessage, clearFilters, requests, history,
        flushTimers: () => {
            const callbacks = [...timers.values()];
            timers.clear();
            callbacks.forEach((callback) => callback());
        },
    };
};

const settleRequests = () => new Promise(setImmediate);
const clickEvent = (link = null, overrides = {}) => ({
    button: 0,
    defaultPrevented: false,
    target: {closest: () => link},
    preventDefault() { this.defaultPrevented = true; },
    ...overrides,
});

test('typing updates the list once after a pause, without empty fields in the address', async () => {
    const state = createFilterForm();
    state.fields.q.value = 'H';
    state.fields.q.dispatch('input');
    state.fields.q.value = 'Harbour';
    state.fields.q.dispatch('input');
    assert.equal(state.requests.length, 0);
    state.flushTimers();

    assert.equal(state.requests.length, 1);
    assert.equal(state.requests[0].url.search, '?q=Harbour');
    assert.equal(state.requests[0].options.redirect, 'manual');
    assert.equal(state.results.attributes['aria-busy'], 'true');
    state.requests[0].complete('Filtered');
    await settleRequests();

    assert.equal(state.results.innerHTML, 'Filtered');
    assert.equal(state.results.attributes['aria-busy'], 'false');
    assert.equal(state.status.hidden, true);
    assert.deepEqual(state.history, ['https://platform.test/audit?q=Harbour']);
});

for (const [name, change] of Object.entries({
    module: (field) => { field.value = 'tokens'; },
    from_date: (field) => { field.value = '2026-12-01'; },
    drafts: (field) => { field.checked = true; },
})) {
    test(`${name} updates the list at once`, () => {
        const state = createFilterForm();
        change(state.fields[name]);
        state.fields[name].dispatch('change');

        assert.equal(state.requests.length, 1);
        assert.deepEqual([...state.requests[0].url.searchParams.keys()], [name]);
    });
}

test('the search button applies the filters without leaving the page', () => {
    const state = createFilterForm();
    const event = clickEvent();
    state.fields.q.value = 'Harbour';
    state.fields.q.dispatch('input');
    state.form.dispatch('submit', event);
    state.flushTimers();

    assert.equal(event.defaultPrevented, true);
    assert.equal(state.requests.length, 1);
});

test('an older response cannot overwrite newer results', async () => {
    const state = createFilterForm();
    state.form.dispatch('submit', clickEvent());
    state.form.dispatch('submit', clickEvent());
    assert.equal(state.requests[0].options.signal.aborted, true);
    state.requests[1].complete('New');
    await settleRequests();
    state.requests[0].complete('Old');
    await settleRequests();

    assert.equal(state.results.innerHTML, 'New');
    assert.equal(state.history.length, 1);
});

for (const [name, response] of Object.entries({
    'a redirect (refused values or an ended session)': {ok: false, type: 'opaqueredirect'},
    'a page without the list': {ok: true, text: async () => 'Sign in'},
})) {
    test(`${name} keeps the list and shows an error`, async () => {
        const state = createFilterForm();
        state.form.dispatch('submit', clickEvent());
        state.requests[0].respond(response);
        await settleRequests();

        assert.equal(state.results.innerHTML, 'Original results');
        assert.equal(state.errorMessage.hidden, false);
        assert.deepEqual(state.history, []);
    });
}

test('clear empties every kind of field and reloads the whole list', () => {
    const state = createFilterForm();
    state.fields.q.value = 'Harbour';
    state.fields.from_date.value = '2026-12-01';
    state.fields.drafts.checked = true;
    state.clearFilters.dispatch('click', clickEvent());

    assert.equal(state.fields.q.value, '');
    assert.equal(state.fields.from_date.value, '');
    assert.equal(state.fields.drafts.checked, false);
    assert.equal(state.requests[0].url.search, '');
});

test('pagination loads in place, and starts again when the filters changed since', () => {
    const state = createFilterForm();
    state.fields.q.value = 'Harbour';
    state.results.dispatch('click', clickEvent({href: 'https://platform.test/audit?q=Harbour&page=2'}));
    assert.equal(state.requests[0].url.searchParams.get('page'), '2');

    state.fields.q.value = 'Dhaka';
    state.results.dispatch('click', clickEvent({href: 'https://platform.test/audit?q=Harbour&page=2'}));
    assert.equal(state.requests[1].url.search, '?q=Dhaka');
});

test('modified clicks and row actions keep their normal behavior', () => {
    const state = createFilterForm();
    const modified = clickEvent({href: 'https://platform.test/audit?page=2'}, {ctrlKey: true});
    state.results.dispatch('click', modified);
    state.results.dispatch('click', clickEvent());

    assert.equal(modified.defaultPrevented, false);
    assert.equal(state.requests.length, 0);
});

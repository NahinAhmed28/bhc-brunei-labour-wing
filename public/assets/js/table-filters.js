// Lists whose filter form has data-live-filter="<id of the results>": the results update without reloading
// the page. Text fields update after a short pause in typing; dropdowns, dates and checkboxes at once.
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('form[data-live-filter]').forEach((form) => {
        const results = document.getElementById(form.dataset.liveFilter);
        const status = document.querySelector('[data-live-filter-status]');
        const errorMessage = document.querySelector('[data-live-filter-error]');
        const clearFilters = form.querySelector('[data-filter-clear]');
        const fields = Array.from(form.querySelectorAll('input[name], select[name]'));
        let submitTimer;
        let activeRequest = null;

        if (! results) {
            return;
        }

        const cancelPendingUpdate = () => {
            clearTimeout(submitTimer);
            activeRequest?.abort();
            activeRequest = null;
            results.setAttribute('aria-busy', 'false');
            status.hidden = true;
        };

        const updateResults = async (url) => {
            cancelPendingUpdate();
            const request = new AbortController();
            activeRequest = request;
            results.setAttribute('aria-busy', 'true');
            status.hidden = false;
            errorMessage.hidden = true;

            try {
                // A redirect means the values were refused or the session ended, so it is not followed.
                const response = await fetch(url, {
                    headers: {'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest'},
                    redirect: 'manual',
                    signal: request.signal,
                });

                if (! response.ok) {
                    throw new Error('Filters were refused.');
                }

                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const updated = page.getElementById(form.dataset.liveFilter);

                if (! updated) {
                    throw new Error('Results are missing.');
                }

                if (request.signal.aborted) {
                    return;
                }

                results.innerHTML = updated.innerHTML;
                window.history.replaceState(null, '', url);
            } catch (error) {
                if (! request.signal.aborted) {
                    errorMessage.textContent = 'The list could not be updated. Check the filters, or refresh the page if you were signed out.';
                    errorMessage.hidden = false;
                }
            } finally {
                if (activeRequest === request) {
                    activeRequest = null;
                    results.setAttribute('aria-busy', 'false');
                    status.hidden = true;
                }
            }
        };

        // Empty fields are left out of the address so shared links stay short.
        const filterUrl = () => {
            const url = new URL(form.action);
            const params = new URLSearchParams();
            new FormData(form).forEach((value, name) => {
                if (String(value).trim() !== '') {
                    params.append(name, value);
                }
            });
            url.search = params.toString();

            return url;
        };

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            updateResults(filterUrl());
        });

        fields.forEach((field) => {
            const isTextInput = ['search', 'text'].includes(field.type);

            field.addEventListener(isTextInput ? 'input' : 'change', () => {
                cancelPendingUpdate();

                if (isTextInput) {
                    submitTimer = setTimeout(() => updateResults(filterUrl()), 350);
                } else {
                    updateResults(filterUrl());
                }
            });
        });

        const isPlainClick = (event) => ! event.defaultPrevented && event.button === 0
            && ! event.ctrlKey && ! event.metaKey && ! event.shiftKey && ! event.altKey;

        clearFilters?.addEventListener('click', (event) => {
            if (! isPlainClick(event)) {
                return;
            }

            event.preventDefault();
            fields.forEach((field) => {
                if (field._flatpickr) {
                    field._flatpickr.clear(false);
                } else if (field.type === 'checkbox') {
                    field.checked = false;
                } else {
                    field.value = '';
                }
            });
            updateResults(new URL(form.action));
        });

        results.addEventListener('click', (event) => {
            const link = event.target.closest('.list-pagination a[href]');

            if (! link || ! isPlainClick(event)) {
                return;
            }

            event.preventDefault();
            const url = new URL(link.href);
            const current = filterUrl().searchParams;
            const isStale = fields.some((field) => (url.searchParams.get(field.name) ?? '') !== (current.get(field.name) ?? ''));

            updateResults(isStale ? filterUrl() : url);
        });
    });
});

// Worker list: filters and search update the table without reloading the page (same behaviour as
// token-filters.js). Text fields update after a short pause in typing; dropdowns and dates at once.
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('worker-filter-form');
    const results = document.getElementById('worker-results');
    const status = document.getElementById('worker-filter-status');
    const errorMessage = document.getElementById('worker-filter-error');
    const clearFilters = document.getElementById('worker-filter-clear');

    if (! form || ! results) {
        return;
    }

    const fields = form.querySelectorAll('input[name], select[name]');
    const genericError = 'Unable to update workers. Please try again.';
    let submitTimer;
    let activeRequest;
    // The address of the table currently shown (or being loaded). Used to skip repeat requests when
    // a field fires more than one event for the same change, e.g. the date picker sends input + change.
    let shownUrl = window.location.href;

    const cancelPendingUpdate = () => {
        clearTimeout(submitTimer);

        if (activeRequest) {
            // The table still shows the last finished result, so a repeat of the cancelled filters must load again.
            shownUrl = window.location.href;
        }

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
        let failureMessage = genericError;

        try {
            const response = await fetch(url, {
                headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                signal: request.signal,
            });

            if (response.status === 422) {
                const validation = await response.json();
                failureMessage = Object.values(validation.errors).flat().join(' ');
                throw new Error(failureMessage);
            }

            if (! response.ok) {
                throw new Error(genericError);
            }

            const data = await response.json();

            if (request.signal.aborted) {
                return;
            }

            results.innerHTML = data.html;
            window.history.replaceState(null, '', url);
        } catch (error) {
            if (! request.signal.aborted) {
                shownUrl = window.location.href;
                errorMessage.textContent = error instanceof SyntaxError
                    ? 'Unable to update workers. Please refresh the page and try again.'
                    : failureMessage;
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

    const applyFilters = () => {
        const url = filterUrl();

        if (url.toString() === shownUrl) {
            return;
        }

        updateResults(url);
        shownUrl = url.toString();
    };

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        clearTimeout(submitTimer);
        applyFilters();
    });

    // Every filter updates the table by itself; no button press is needed.
    // Typing fields (search, BHC No.) wait for a short pause so each letter does not start a request;
    // dropdowns and dates update straight away.
    const isTypingField = (field) => field.matches('input[type="search"], input[type="text"]') && ! field._flatpickr;

    fields.forEach((field) => {
        if (field.hasAttribute('data-filter-keep')) {
            return;
        }

        const typing = isTypingField(field);
        const onFieldChange = () => {
            clearTimeout(submitTimer);

            if (typing) {
                submitTimer = setTimeout(applyFilters, 350);
            } else {
                applyFilters();
            }
        };

        field.addEventListener('input', onFieldChange);
        field.addEventListener('change', onFieldChange);

        // Date pickers: also listen to the picker itself, so picking, typing or clearing a date
        // updates the table even if the browser does not pass the event on to the hidden field.
        if (field._flatpickr) {
            field._flatpickr.config.onChange.push(onFieldChange);
            field._flatpickr.config.onClose.push(onFieldChange);
        }
    });

    // Back/forward navigation can restore old values into the fields without firing any events,
    // which would leave the table out of step with the filters. Bring them back in line.
    // Only the filter fields are compared, so a page number or page size in the address is kept.
    window.addEventListener('pageshow', () => {
        const params = new URLSearchParams(window.location.search);

        if (Array.from(fields).some((field) => (params.get(field.name) ?? '') !== field.value)) {
            clearTimeout(submitTimer);
            applyFilters();
        }
    });

    const isPlainClick = (event) => ! event.defaultPrevented && event.button === 0
        && ! event.ctrlKey && ! event.metaKey && ! event.shiftKey && ! event.altKey;

    clearFilters?.addEventListener('click', (event) => {
        if (! isPlainClick(event)) {
            return;
        }

        event.preventDefault();
        fields.forEach((field) => {
            if (field.hasAttribute('data-filter-keep')) {
                return;
            }

            if (field._flatpickr) {
                field._flatpickr.clear(false);
            } else {
                field.value = '';
            }
        });
        // Clear keeps the token scope (opened from a token pop-up); "Show all workers" removes it.
        clearTimeout(submitTimer);
        applyFilters();
    });

    // Pagination links inside the results load in place, keeping the current filters.
    results.addEventListener('click', (event) => {
        const link = event.target.closest('.list-pagination a[href]');

        if (! link || ! isPlainClick(event)) {
            return;
        }

        event.preventDefault();
        const url = new URL(link.href);

        if (Array.from(fields).some((field) => (url.searchParams.get(field.name) ?? '') !== field.value)) {
            form.requestSubmit();
            return;
        }

        updateResults(url);
        shownUrl = url.toString();
    });
});

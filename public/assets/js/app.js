const sidebar = document.querySelector('.sidebar');
const sidebarToggles = document.querySelectorAll('[data-sidebar-toggle]');
const desktopSidebar = window.matchMedia('(min-width: 992px)');

const updateSidebarControls = () => {
    const isExpanded = desktopSidebar.matches
        ? ! document.body.classList.contains('sidebar-collapsed')
        : document.body.classList.contains('sidebar-open');

    sidebarToggles.forEach((button) => button.setAttribute('aria-expanded', String(isExpanded)));
};

const closeMobileSidebar = () => {
    document.body.classList.remove('sidebar-open');
    updateSidebarControls();
};

sidebarToggles.forEach((button) => {
    button.addEventListener('click', () => {
        if (desktopSidebar.matches) {
            document.body.classList.toggle('sidebar-collapsed');
        } else {
            document.body.classList.toggle('sidebar-open');
        }

        updateSidebarControls();
    });
});

document.querySelectorAll('[data-sidebar-dismiss]').forEach((button) => {
    button.addEventListener('click', closeMobileSidebar);
});

sidebar?.querySelectorAll('a').forEach((link) => {
    link.addEventListener('click', () => {
        if (! desktopSidebar.matches) {
            closeMobileSidebar();
        }
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && ! desktopSidebar.matches) {
        closeMobileSidebar();
    }
});

desktopSidebar.addEventListener('change', () => {
    document.body.classList.remove('sidebar-open');
    updateSidebarControls();
});

updateSidebarControls();

// Delegated, so forms in rows loaded later (live search, pagination) are confirmed too.
document.addEventListener('submit', (event) => {
    const form = event.target.closest('form[data-confirm]');

    if (form && ! window.confirm(form.dataset.confirm)) {
        event.preventDefault();
    }
});

document.querySelectorAll('[data-no-hyphen]').forEach((input) => {
    const hyphenPattern = /[-\u00ad\u2010-\u2015\u2212]/u;
    const allHyphensPattern = /[-\u00ad\u2010-\u2015\u2212]/gu;

    input.addEventListener('beforeinput', (event) => {
        if (event.data && hyphenPattern.test(event.data)) {
            event.preventDefault();
        }
    });

    input.addEventListener('input', () => {
        input.value = input.value.replace(allHyphensPattern, '');
    });
});

document.querySelectorAll('[data-token-lookup]').forEach((input) => {
    const form = input.closest('form');
    const tokenIdInput = form?.querySelector('[data-token-lookup-value]');
    const bhcNumberInput = form?.querySelector('[data-token-bhc-number]');
    const linkedTokenUrl = form?.querySelector('[data-linked-token-url]');
    const options = Array.from(document.querySelectorAll(`#${input.list.id} option`));

    const matchToken = () => {
        const query = input.value.trim().toLocaleLowerCase();
        const option = options.find((candidate) => [candidate.value, candidate.dataset.bhcNumber]
            .filter(Boolean)
            .some((identifier) => identifier.toLocaleLowerCase() === query));

        if (tokenIdInput) {
            tokenIdInput.value = option?.dataset.tokenId ?? '';
        }

        if (bhcNumberInput) {
            bhcNumberInput.value = option?.dataset.bhcNumber || 'Pending';
        }

        if (linkedTokenUrl) {
            const linkedTokenNumber = linkedTokenUrl.querySelector('[data-linked-token-number]');
            if (linkedTokenNumber) {
                linkedTokenNumber.textContent = option ? `Token ${option.value}` : 'No token selected';
            }
            linkedTokenUrl.href = option?.dataset.tokenUrl ?? '#';
            linkedTokenUrl.classList.toggle('disabled', ! option);
            linkedTokenUrl.setAttribute('aria-disabled', option ? 'false' : 'true');
        }

        input.setCustomValidity(query && ! option ? 'Select an authorized BHC or token number from the suggestions.' : '');
    };

    input.addEventListener('input', matchToken);
    input.addEventListener('change', matchToken);
    form?.addEventListener('submit', matchToken);
    matchToken();
});

const tokenModalElement = document.querySelector('#tokenDetailsModal');
const tokenModalContent = tokenModalElement?.querySelector('[data-token-modal-content]');
let tokenModalRequest;

// The shared details pop-up serves tokens and workers; "label" names what is loading.
let tokenModalLabel = 'token';

const tokenModalLoading = () => `
    <div class="modal-header">
        <h2 class="modal-title" id="tokenDetailsModalLabel">${tokenModalLabel === 'token' ? 'Token' : 'Worker'} details</h2>
        <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close ${tokenModalLabel} details"></button>
    </div>
    <div class="modal-body text-center py-5">
        <div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading ${tokenModalLabel} details</span></div>
        <p class="text-secondary mt-3 mb-0">${tokenModalLabel === 'token' ? 'Loading token dossier and attachments' : 'Loading worker details'}</p>
    </div>`;

const tokenModalError = () => `
    <div class="modal-header">
        <h2 class="modal-title" id="tokenDetailsModalLabel">${tokenModalLabel === 'token' ? 'Token' : 'Worker'} details unavailable</h2>
        <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close ${tokenModalLabel} details"></button>
    </div>
    <div class="modal-body py-5 text-center">
        <i class="bi bi-exclamation-triangle text-danger fs-2" aria-hidden="true"></i>
        <p class="mt-3 mb-0">The ${tokenModalLabel} details could not be loaded. Close this window and try again.</p>
    </div>`;

const openTokenModal = async (url, label = 'token') => {
    if (! tokenModalElement || ! tokenModalContent) {
        return;
    }

    tokenModalLabel = label;

    tokenModalRequest?.abort();
    tokenModalRequest = new AbortController();
    tokenModalContent.innerHTML = tokenModalLoading();
    bootstrap.Modal.getOrCreateInstance(tokenModalElement).show();

    try {
        const response = await fetch(url, {
            headers: {'X-Requested-With': 'XMLHttpRequest'},
            signal: tokenModalRequest.signal,
        });

        if (! response.ok) {
            throw new Error(`Token modal request failed with ${response.status}`);
        }

        tokenModalContent.innerHTML = await response.text();
    } catch (error) {
        if (error.name !== 'AbortError') {
            tokenModalContent.innerHTML = tokenModalError();
        }
    }
};

document.addEventListener('click', (event) => {
    const interactiveElement = event.target.closest('a, button, input, select, textarea, label');

    if (interactiveElement && ! interactiveElement.matches('[data-token-modal-url]')) {
        return;
    }

    const trigger = interactiveElement?.matches('[data-token-modal-url]')
        ? interactiveElement
        : event.target.closest('tr[data-token-modal-url]');

    if (! trigger) {
        return;
    }

    // Rows and links that also have a page (worker rows) keep Ctrl/Cmd/Shift-click for a new tab.
    const page = trigger.closest('[data-row-href]') || (trigger.matches('a[href]') ? trigger : null);
    if (page && (event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0)) {
        return;
    }

    event.preventDefault();
    openTokenModal(trigger.dataset.tokenModalUrl, trigger.dataset.modalLabel || 'token');
});

document.addEventListener('keydown', (event) => {
    const row = event.target.closest('tr[data-token-modal-url]');

    if (! row || event.target !== row || ! ['Enter', ' '].includes(event.key)) {
        return;
    }

    event.preventDefault();
    openTokenModal(row.dataset.tokenModalUrl, row.dataset.modalLabel || 'token');
});

tokenModalElement?.addEventListener('hidden.bs.modal', () => {
    tokenModalRequest?.abort();
    tokenModalContent.innerHTML = tokenModalLoading();
});

document.addEventListener('click', (event) => {
    const link = event.target.closest('[data-bhc-token-urls]');

    if (! link || event.defaultPrevented || event.button !== 0) {
        return;
    }

    const urls = JSON.parse(link.dataset.bhcTokenUrls);

    if (urls.length < 2) {
        return;
    }

    event.preventDefault();
    let blockedTabs = false;

    urls.forEach((url) => {
        const tokenTab = window.open('', '_blank');

        if (tokenTab) {
            tokenTab.opener = null;
            tokenTab.location.href = url;
        } else {
            blockedTabs = true;
        }
    });

    const fallback = document.querySelector('[data-bhc-token-fallback]');

    if (fallback) {
        fallback.hidden = ! blockedTabs;
    }
});

// Clickable table rows: <tr data-row-href="...">. Delegated on document so rows
// rendered later (pagination, search, filters, sorting, AJAX) work without rebinding.
const rowLinkIgnoreSelector = [
    'a', 'button', 'input', 'select', 'textarea', 'label', 'summary', 'details',
    '[contenteditable]', '[role="button"]', '[role="menu"]', '[role="menuitem"]',
    '[role="checkbox"]', '[role="switch"]', '[role="listbox"]', '[role="option"]',
    '.dropdown', '.dropdown-menu', '.form-check', '[data-bs-toggle]', '[data-row-link-ignore]',
].join(',');

const rowLinkTarget = (event) => {
    if (! (event.target instanceof Element)) {
        return null;
    }

    const row = event.target.closest('tr[data-row-href]');

    if (! row || event.defaultPrevented) {
        return null;
    }

    const interactive = event.target.closest(rowLinkIgnoreSelector);

    if (interactive && row.contains(interactive)) {
        return null;
    }

    const selection = window.getSelection();

    if (selection && ! selection.isCollapsed && selection.toString().trim() !== '' && row.contains(selection.anchorNode)) {
        return null;
    }

    return row;
};

const openRowLinkInNewTab = (url) => {
    const tab = window.open(url, '_blank', 'noopener');

    if (tab) {
        tab.opener = null;
    }
};

document.addEventListener('click', (event) => {
    if (event.button !== 0) {
        return;
    }

    const row = rowLinkTarget(event);

    if (! row) {
        return;
    }

    if (event.ctrlKey || event.metaKey || event.shiftKey) {
        openRowLinkInNewTab(row.dataset.rowHref);
    } else {
        window.location.assign(row.dataset.rowHref);
    }
});

// Middle click: suppress the autoscroll cursor on rows, then open in a new tab.
document.addEventListener('mousedown', (event) => {
    if (event.button === 1 && rowLinkTarget(event)) {
        event.preventDefault();
    }
});

document.addEventListener('auxclick', (event) => {
    if (event.button !== 1) {
        return;
    }

    const row = rowLinkTarget(event);

    if (row) {
        event.preventDefault();
        openRowLinkInNewTab(row.dataset.rowHref);
    }
});

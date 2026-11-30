const previewDelay = 250;
const ignoredFields = new Set(['_token', 'submission_token', 'paid_on', 'method', 'notes', 'distribution_signature']);

/** Query string with the fields that change the distribution, so the server preview sees what will be submitted. */
export function previewQuery(entries) {
    const params = new URLSearchParams();
    for (const [name, value] of entries) {
        if (!ignoredFields.has(name) && typeof value === 'string') {
            params.append(name, value.trim());
        }
    }

    return params.toString();
}

function setUpPreview(container) {
    if (container.dataset.previewReady) {
        return;
    }
    container.dataset.previewReady = 'true';

    const form = container.closest('form');
    const input = form.elements.amount;
    const manualTable = form.querySelector('[data-manual-allocations]');
    let timer;
    let request;
    let previewedQuery = null;

    const currentQuery = () => previewQuery(new FormData(form).entries());

    function syncMode() {
        const isManual = form.querySelector('[data-distribution-mode]:checked')?.value === 'manual';
        if (manualTable) {
            manualTable.hidden = !isManual;
            manualTable.querySelectorAll('input').forEach((field) => { field.disabled = !isManual; });
        }
        form.querySelectorAll('[data-mode-hint]').forEach((hint) => { hint.hidden = hint.dataset.modeHint !== (isManual ? 'manual' : 'automatic'); });
    }

    async function loadPreview() {
        const query = currentQuery();
        request?.abort();
        const current = new AbortController();
        request = current;
        container.setAttribute('aria-busy', 'true');

        const url = new URL(container.dataset.paymentDistribution, window.location.href);
        url.search = query;

        try {
            const response = await fetch(url, { headers: { Accept: 'text/html' }, signal: current.signal, cache: 'no-store' });
            if (!response.ok) {
                throw new Error('preview');
            }
            container.innerHTML = await response.text();
            previewedQuery = query;
        } catch (error) {
            if (error.name !== 'AbortError') {
                previewedQuery = null;
                container.innerHTML = '<p class="payment-distribution-message">Não foi possível calcular a distribuição agora. Tente novamente em instantes.</p>';
            }
        } finally {
            if (request === current) {
                container.removeAttribute('aria-busy');
            }
        }
    }

    function schedulePreview() {
        window.clearTimeout(timer);
        timer = window.setTimeout(loadPreview, previewDelay);
    }

    form.addEventListener('input', (event) => {
        if (event.target === input || event.target.name?.startsWith('allocations[')) {
            schedulePreview();
        }
    });

    form.addEventListener('change', (event) => {
        if (event.target.matches('[data-distribution-mode]')) {
            syncMode();
            schedulePreview();
        } else if (event.target.name === 'anticipate') {
            window.clearTimeout(timer);
            loadPreview();
        }
    });

    // The payment must be confirmed against the distribution the user is looking at.
    form.addEventListener('submit', (event) => {
        if (previewedQuery === currentQuery() && !container.hasAttribute('aria-busy')) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        window.clearTimeout(timer);
        loadPreview().then(() => (container.querySelector('[role="alert"], table')?.closest('[tabindex], [role="alert"]') ?? container).focus?.());
    }, true);

    syncMode();
    if (input.value.trim() !== '') {
        loadPreview();
    }
}

/** Opening the installment drawer from a row preselects that installment. */
function preselectInstallment(event) {
    const opener = event.target.closest('[data-installment-id]');
    const select = opener && document.getElementById(opener.dataset.dialogOpen)?.querySelector('[data-installment-select]');
    if (select) {
        select.value = opener.dataset.installmentId;
    }
}

export function initializePaymentDistributions() {
    document.querySelectorAll('[data-payment-distribution]').forEach(setUpPreview);
    document.addEventListener('click', preselectInstallment, true);
    document.addEventListener('live-regions:replaced', (event) => {
        event.detail.regions.forEach((region) => region.querySelectorAll('[data-payment-distribution]').forEach(setUpPreview));
    });
}

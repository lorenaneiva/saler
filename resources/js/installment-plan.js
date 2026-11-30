const previewDelay = 300;
const previewFields = /^(items\[|discount$|sold_on$|down_payment|installment_count$|first_due_on$)/;

/** Shows the installment fields only when the sale is paid in installments and keeps their preview up to date. */
function setUpInstallmentPlan(fieldset) {
    const form = fieldset.closest('form');
    const fields = fieldset.querySelector('[data-installment-fields]');
    const preview = fieldset.querySelector('[data-installment-preview]');
    let timer;
    let request;

    const isEnabled = () => form.querySelector('[data-installment-toggle]:checked')?.value === '1';

    async function loadPreview() {
        if (!isEnabled()) {
            return;
        }

        request?.abort();
        const current = new AbortController();
        request = current;
        const params = new URLSearchParams();
        for (const [name, value] of new FormData(form).entries()) {
            if (previewFields.test(name) && typeof value === 'string') {
                params.append(name, value.trim());
            }
        }
        const url = new URL(preview.dataset.installmentPreview, window.location.href);
        url.search = params.toString();
        preview.setAttribute('aria-busy', 'true');

        try {
            const response = await fetch(url, { headers: { Accept: 'text/html' }, signal: current.signal, cache: 'no-store' });
            if (!response.ok) {
                throw new Error('preview');
            }
            preview.innerHTML = await response.text();
        } catch (error) {
            if (error.name !== 'AbortError') {
                preview.innerHTML = '<p class="payment-distribution-message">Não foi possível calcular as parcelas agora. Tente novamente em instantes.</p>';
            }
        } finally {
            if (request === current) {
                preview.removeAttribute('aria-busy');
            }
        }
    }

    function schedulePreview() {
        window.clearTimeout(timer);
        timer = window.setTimeout(loadPreview, previewDelay);
    }

    function syncFields() {
        const enabled = isEnabled();
        fields.hidden = !enabled;
        fields.querySelectorAll('input, select').forEach((field) => { field.disabled = !enabled; });
        if (enabled) {
            schedulePreview();
        }
    }

    form.addEventListener('change', (event) => {
        if (event.target.matches('[data-installment-toggle]')) {
            syncFields();
        } else if (previewFields.test(event.target.name ?? '')) {
            schedulePreview();
        }
    });
    form.addEventListener('input', (event) => {
        if (previewFields.test(event.target.name ?? '')) {
            schedulePreview();
        }
    });
    // Removing an item changes the total without an input event.
    new MutationObserver(schedulePreview).observe(form.querySelector('[data-line-items]'), { childList: true });

    syncFields();
}

export function initializeInstallmentPlans() {
    document.querySelectorAll('[data-installment-plan]').forEach(setUpInstallmentPlan);
}

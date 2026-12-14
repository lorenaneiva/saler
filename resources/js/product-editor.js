import { commercialSummary, formatProductPrice, parseProductPrice } from './product-pricing';
import { focusFormControl, initializeAutocompletes } from './autocomplete';
import { renderCommercialSummary } from './commercial-summary';
import { syncTableFillers } from './table-fillers';

/** Money fields use Brazilian formatting while typing and are sent as plain decimals. */
function prepareMoneyInput(input) {
    const initial = input.value;
    input.type = 'text';
    input.inputMode = 'decimal';
    input.autocomplete = 'off';
    input.value = formatProductPrice(initial);

    const validate = () => {
        const isEmptyOptional = input.value.trim() === '' && !input.required;
        input.setCustomValidity(isEmptyOptional || parseProductPrice(input.value) !== null ? '' : 'Informe um valor válido, como 1.234,56.');
    };
    input.addEventListener('input', validate);
    input.addEventListener('blur', () => {
        const value = parseProductPrice(input.value);
        if (value !== null) {
            input.value = formatProductPrice(value);
        }
    });
    validate();
}

function moneyValue(field) {
    return field && !field.disabled ? parseProductPrice(field.value) : null;
}

function prepareProductForm(form) {
    form.querySelectorAll('[data-money-input]').forEach(prepareMoneyInput);

    const toggle = form.querySelector('[data-initial-purchase-toggle]');
    const panel = form.querySelector('[data-initial-purchase-panel]');
    const purchaseFields = form.querySelector('[data-initial-purchase-fields]');
    const supplier = form.elements.namedItem('supplier_id');
    const summary = form.querySelector('[data-commercial-summary]');
    const averageCost = form.dataset.averageCost === '' ? null : form.dataset.averageCost;

    function updateSummary() {
        const withPurchase = Boolean(toggle?.checked);
        const quantity = form.elements.namedItem('quantity');
        renderCommercialSummary(summary, commercialSummary({
            salePrice: moneyValue(form.elements.namedItem('sale_price')),
            averageCost,
            ...(withPurchase ? {
                quantity: quantity.value.trim() === '' ? null : quantity.value.trim(),
                unitCost: moneyValue(form.elements.namedItem('unit_cost')),
                discount: moneyValue(form.elements.namedItem('discount')),
            } : {}),
        }));
    }

    function applyInitialPurchase() {
        const enabled = toggle.checked;
        panel.toggleAttribute('data-open', enabled);
        purchaseFields.disabled = !enabled;
        supplier.required = enabled;
        form.querySelector('[data-supplier-optional]').hidden = enabled;
        form.querySelector('[data-supplier-required]').hidden = !enabled;
        updateSummary();
    }

    if (toggle) {
        toggle.addEventListener('change', () => {
            applyInitialPurchase();
            if (toggle.checked) {
                focusFormControl(supplier.value === '' ? supplier : form.elements.namedItem('quantity'));
            }
        });
        applyInitialPurchase();
    }

    form.addEventListener('input', updateSummary);
    form.addEventListener('change', updateSummary);
    updateSummary();
}

/** Replaces formatted money values with plain decimals in the data that will be sent. */
function normalizeMoney(form, body) {
    form.querySelectorAll('[data-money-input]').forEach((field) => {
        if (!field.disabled && body.has(field.name)) {
            body.set(field.name, parseProductPrice(field.value) ?? field.value);
        }
    });
    return body;
}

export function initializeProductEditor(closeDialog) {
    document.querySelectorAll('[data-product-form]').forEach((form) => {
        prepareProductForm(form);
        form.addEventListener('submit', () => {
            form.querySelectorAll('[data-money-input]').forEach((field) => {
                field.value = parseProductPrice(field.value) ?? field.value;
            });
        });
    });

    const drawer = document.getElementById('product-editor');
    if (!drawer) {
        return;
    }

    const content = drawer.querySelector('[data-product-editor-content]');
    const discardDialog = document.getElementById('discard-product-changes');
    const feedback = document.querySelector('[data-product-feedback]');
    const title = drawer.querySelector('#product-editor-title');
    let form;
    let original = '';
    let saving = false;
    let loader;
    let openerUrl;
    let scrollPosition;
    let previousOverflow;

    function values() {
        if (!form) {
            return '';
        }

        return JSON.stringify([...normalizeMoney(form, new FormData(form)).entries()]
            .filter(([key]) => !['_token', '_method', 'submission_token'].includes(key)));
    }

    const dirty = () => form && values() !== original;

    function showFeedback(message, retry = false) {
        feedback.replaceChildren(document.createTextNode(message));
        feedback.classList.toggle('notice-success', !retry);
        feedback.classList.toggle('notice-error', retry);
        if (retry) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'button-secondary button-small';
            button.textContent = 'Atualizar dados';
            button.addEventListener('click', async () => {
                button.disabled = true;
                try {
                    await refreshList();
                    showFeedback('Dados atualizados.');
                } catch {
                    button.disabled = false;
                }
            });
            feedback.append(button);
        }
        feedback.hidden = false;
    }

    async function refreshList() {
        const response = await fetch(window.location.href, { headers: { Accept: 'text/html' }, cache: 'no-store' });
        if (!response.ok || response.redirected) {
            throw new Error('Não foi possível atualizar os dados.');
        }
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const regions = [...document.querySelectorAll('[data-product-refresh][id]')];
        const replacements = regions.map((current) => page.getElementById(current.id));
        if (!regions.length || replacements.includes(null)) {
            throw new Error('Conteúdo indisponível.');
        }

        const position = { left: window.scrollX, top: window.scrollY };
        regions.forEach((current, index) => {
            const replacement = replacements[index];
            const horizontalScroll = current.querySelector('.table-region')?.scrollLeft ?? 0;
            replacement.style.minHeight = `${current.getBoundingClientRect().height}px`;
            current.replaceWith(replacement);
            syncTableFillers(replacement);
            const table = replacement.querySelector('.table-region');
            if (table) {
                table.scrollLeft = horizontalScroll;
            }
        });
        document.title = page.title;
        window.scrollTo({ ...position, behavior: 'instant' });
    }

    function showError(message, errors = {}) {
        const unplaced = { ...errors };
        form.querySelectorAll('[data-product-field-error]').forEach((element) => {
            const messages = errors[element.dataset.productFieldError];
            delete unplaced[element.dataset.productFieldError];
            element.textContent = messages?.join(' ') ?? '';
            element.hidden = !messages?.length;
            if (messages?.length) {
                form.elements.namedItem(element.dataset.productFieldError).setAttribute('aria-invalid', 'true');
            }
        });

        const summary = form.querySelector('[data-product-error]');
        summary.textContent = message ?? Object.values(unplaced).flat().join(' ');
        summary.hidden = summary.textContent === '';
    }

    async function submit(event) {
        event.preventDefault();
        if (saving) {
            return;
        }

        form.querySelector('[data-product-error]').hidden = true;
        form.querySelectorAll('[aria-invalid]').forEach((field) => field.removeAttribute('aria-invalid'));
        form.querySelectorAll('[data-product-field-error]').forEach((error) => { error.hidden = true; });
        const body = normalizeMoney(form, new FormData(form));
        saving = true;
        form.setAttribute('aria-busy', 'true');
        const controls = [...form.querySelectorAll('input, select, button')];
        controls.forEach((field) => { field.disabled = true; });
        const save = form.querySelector('[data-product-save]');
        save.setAttribute('data-busy', '');

        try {
            const response = await fetch(form.action, { method: 'POST', body, headers: { Accept: 'application/json' } });
            if (response.status === 422) {
                const result = await response.json();
                showError(null, result.errors);
            } else if (response.status === 401 || response.status === 419) {
                showError('Sua sessão expirou. Entre novamente em outra aba e tente salvar.');
            } else if (!response.ok) {
                showError('Não foi possível salvar. Os dados digitados foram mantidos.');
            } else {
                const result = await response.json();
                original = values();
                try {
                    await refreshList();
                    showFeedback(result.message);
                } catch {
                    showFeedback(`${result.message} Não foi possível atualizar os dados exibidos.`, true);
                }
                saving = false;
                closeDialog(drawer);
                return;
            }
        } catch {
            showError('Não foi possível confirmar o salvamento. Verifique a conexão antes de tentar novamente.');
        } finally {
            saving = false;
            form.removeAttribute('aria-busy');
            controls.forEach((field) => { field.disabled = false; });
            save.removeAttribute('data-busy');
        }

        focusFormControl(form.querySelector('[aria-invalid]') ?? form.querySelector('[data-product-error]'));
    }

    document.addEventListener('click', (event) => {
        const opener = event.target.closest('[data-product-open]');
        if (!opener || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) {
            return;
        }
        event.preventDefault();
        openEditor(opener);
    });

    /** Links elsewhere (e.g. the dashboard quick action) reach the listing at #novo-produto to start a new product. */
    const creator = document.querySelector('[data-product-create]');
    if (window.location.hash === '#novo-produto' && creator) {
        window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
        openEditor(creator);
    }

    async function openEditor(opener) {
        if (drawer.open) {
            return;
        }

        openerUrl = opener.href;
        scrollPosition = { left: window.scrollX, top: window.scrollY };
        previousOverflow = document.documentElement.style.overflow;
        document.documentElement.style.overflow = 'hidden';
        form = null;
        original = '';
        feedback.hidden = true;
        title.textContent = opener.hasAttribute('data-product-create') ? 'Novo produto' : 'Editar produto';
        const loading = document.createElement('p');
        loading.className = 'p-5 text-sm';
        loading.setAttribute('role', 'status');
        loading.textContent = 'Carregando produto…';
        content.replaceChildren(loading);
        drawer.showModal();
        content.setAttribute('aria-busy', 'true');
        loader = new AbortController();

        try {
            const response = await fetch(openerUrl, { headers: { Accept: 'application/json' }, signal: loader.signal, cache: 'no-store' });
            if (!response.ok) {
                throw new Error('Não foi possível carregar o produto. Feche o painel e tente novamente.');
            }
            const result = await response.json();
            content.innerHTML = result.html;
            initializeAutocompletes(content);
            form = content.querySelector('[data-product-form]');
            if (form) {
                prepareProductForm(form);
                original = values();
                form.addEventListener('submit', submit);
                form.querySelector('[data-product-cancel]').addEventListener('click', (cancelEvent) => {
                    cancelEvent.preventDefault();
                    closeDialog(drawer);
                });
                form.elements.namedItem('barcode').focus({ preventScroll: true });
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                loading.textContent = 'Não foi possível carregar o produto. Feche o painel e tente novamente.';
                loading.setAttribute('role', 'alert');
            }
        } finally {
            content.removeAttribute('aria-busy');
        }
    }

    drawer.addEventListener('dialog:before-close', (event) => {
        if (saving) {
            event.preventDefault();
        } else if (dirty()) {
            event.preventDefault();
            if (!discardDialog.open) {
                discardDialog.showModal();
            }
        }
    });
    discardDialog.querySelector('[data-product-discard]').addEventListener('click', () => {
        original = values();
        discardDialog.addEventListener('close', () => closeDialog(drawer), { once: true });
        closeDialog(discardDialog);
    });
    drawer.addEventListener('close', () => {
        loader?.abort();
        document.documentElement.style.overflow = previousOverflow;
        const opener = [...document.querySelectorAll('[data-product-open]')].find((link) => link.href === openerUrl);
        (opener ?? document.querySelector('[data-product-open]'))?.focus({ preventScroll: true });
        window.scrollTo({ ...scrollPosition, behavior: 'instant' });
    });
    window.addEventListener('beforeunload', (event) => {
        if (drawer.open && (dirty() || saving)) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
}

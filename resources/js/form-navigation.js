import { focusFormControl } from './autocomplete';

const entryFields = 'input:not([type="hidden"], [type="submit"], [type="button"], [type="reset"], [type="image"], [type="file"]), select, textarea';
const submitButtons = 'button[type="submit"], button:not([type]), input[type="submit"]';
/** Buttons that are part of filling the form, such as adding another item, take their turn among the fields. */
const fillingButtons = '[data-line-add]';

function isReachable(element) {
    if (element.matches(':disabled') || element.readOnly || element.tabIndex < 0 || element.matches('[data-autocomplete-source]')) {
        return false;
    }

    return element.checkVisibility
        ? element.checkVisibility({ visibilityProperty: true })
        : element.getClientRects().length > 0;
}

/** A radio group is a single stop: its checked option, or the first one when none is checked. */
function isRadioGroupStop(field, form) {
    if (field.type !== 'radio' || !field.name) {
        return true;
    }

    const group = Array.from(form.elements).filter((element) => element.type === 'radio' && element.name === field.name && isReachable(element));

    return field === (group.find((element) => element.checked) ?? group[0]);
}

/** The fields (and filling buttons) after the current one, in form order, followed by the submit buttons. */
function nextStops(form, current) {
    const elements = Array.from(form.elements);
    const position = elements.indexOf(current);
    const sameRadioGroup = (element) => current.type === 'radio' && element.type === 'radio' && element.name === current.name;
    const fields = elements.filter((element, index) => index > position && !sameRadioGroup(element) && isReachable(element)
        && (element.matches(fillingButtons) || (element.matches(entryFields) && isRadioGroupStop(element, form))));

    return [...fields, ...elements.filter((element) => element.matches(submitButtons) && isReachable(element))];
}

/**
 * Enter moves from one field to the next instead of submitting, stopping at the button that adds another item,
 * and the last field leads to the submit button, where Enter completes the form. In a textarea, Shift+Enter breaks the line.
 * Search and other GET forms keep submitting on Enter.
 */
export function initializeEnterNavigation() {
    document.addEventListener('keydown', (event) => {
        const field = event.target;
        if (event.key !== 'Enter' || event.isComposing || event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
            return;
        }

        if (!field.form || field.form.method.toLowerCase() === 'get' || !field.matches?.(entryFields)) {
            return;
        }

        event.preventDefault();
        focusNextStop(field.form, field);
    });
}

/** Focuses the first field (or filling button, or submit button) after the given element that accepts focus. */
export function focusNextStop(form, from) {
    const previous = document.activeElement;
    nextStops(form, from).some((stop) => {
        focusFormControl(stop);

        return document.activeElement !== previous && document.activeElement !== document.body;
    });
}

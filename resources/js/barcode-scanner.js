/** Keyboard-mode barcode readers type every character within a few milliseconds; people take far longer between keys. */
export const scannerKeyGap = 50;
export const scannerMinimumKeys = 4;

/**
 * Whether an Enter closes a burst of keys typed at reader speed, telling a reading apart from Enter pressed by hand.
 *
 * @param {number[]} keyTimes moments (ms) of the characters typed in the field, oldest first
 * @param {number} enterTime moment (ms) of the Enter
 */
export function isScannerEnter(keyTimes, enterTime) {
    if (keyTimes.length < scannerMinimumKeys) {
        return false;
    }

    const times = [...keyTimes.slice(-scannerMinimumKeys), enterTime];

    return times.every((time, index) => index === 0 || time - times[index - 1] <= scannerKeyGap);
}

/**
 * The Enter a reader sends at the end of a reading keeps the focus in the barcode field, with the code selected,
 * so whatever the reader sends next replaces it there instead of landing in the following field.
 * An Enter pressed by hand still moves on to the next field.
 */
export function initializeBarcodeScanner() {
    const typing = new WeakMap();

    document.addEventListener('keydown', (event) => {
        const field = event.target;
        if (!field.matches?.('[data-barcode-input]') || event.isComposing) {
            return;
        }

        if (event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) {
            const times = typing.get(field) ?? [];
            if (times.length && event.timeStamp - times.at(-1) > scannerKeyGap) {
                times.length = 0;
            }
            times.push(event.timeStamp);
            typing.set(field, times.slice(-scannerMinimumKeys));
        } else if (event.key === 'Enter') {
            const scanned = isScannerEnter(typing.get(field) ?? [], event.timeStamp);
            typing.delete(field);
            if (scanned) {
                event.preventDefault();
                field.select();
            }
        }
    }, { capture: true });
}

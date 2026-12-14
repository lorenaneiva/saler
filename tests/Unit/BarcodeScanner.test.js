import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isScannerEnter } from '../../resources/js/barcode-scanner.js';

test('recognizes the Enter that closes a reading typed at reader speed', () => {
    assert.equal(isScannerEnter([1000, 1008, 1015, 1023, 1030, 1038], 1045), true);
    assert.equal(isScannerEnter([1000, 1050, 1100, 1150], 1200), true);
});

test('treats Enter pressed by hand as navigation', () => {
    assert.equal(isScannerEnter([1000, 1180, 1350, 1520, 1700], 1900), false, 'typed by a person');
    assert.equal(isScannerEnter([1000, 1008, 1015, 1023], 1600), false, 'Enter pressed later, after a reading');
    assert.equal(isScannerEnter([1000, 1008, 1015], 1020), false, 'too few characters');
    assert.equal(isScannerEnter([], 1000), false, 'empty field');
});

test('only the last characters before Enter decide', () => {
    assert.equal(isScannerEnter([100, 400, 900, 1000, 1008, 1015, 1023], 1030), true);
    assert.equal(isScannerEnter([1000, 1008, 1015, 1023, 1300], 1305), false);
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { previewQuery } from '../../resources/js/payment-distribution.js';

test('preview query sends only the fields that change the distribution', () => {
    const query = previewQuery([
        ['_token', 'secret'],
        ['submission_token', 'uuid'],
        ['amount', ' 180.00 '],
        ['paid_on', '2026-11-30'],
        ['method', 'pix'],
        ['notes', 'Recebido no balcão'],
        ['distribution_mode', 'manual'],
        ['allocations[10:3]', '60.00'],
        ['anticipate', '1'],
        ['distribution_signature', 'abc'],
    ]);

    assert.equal(query, 'amount=180.00&distribution_mode=manual&allocations%5B10%3A3%5D=60.00&anticipate=1');
});

test('a changed amount produces a different preview query, so stale previews are never submitted', () => {
    assert.notEqual(previewQuery([['amount', '100.00']]), previewQuery([['amount', '100.01']]));
});

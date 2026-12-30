const test = require('node:test');
const assert = require('node:assert/strict');
const { splitReceipt } = require('../../public/js/receipt-tip-preview.js');

test('splits excess cents exactly and supports already-paid bookings', () => {
    assert.deepEqual(splitReceipt('40', 2, '3000'), { appointment: 3000n, tip: 1000n });
    assert.deepEqual(splitReceipt('30.01', 2, '3000'), { appointment: 3000n, tip: 1n });
    assert.deepEqual(splitReceipt('20', 2, '3000'), { appointment: 2000n, tip: 0n });
    assert.deepEqual(splitReceipt('10', 2, '0'), { appointment: 0n, tip: 1000n });
});

test('honours currency precision without floating point rounding', () => {
    assert.deepEqual(splitReceipt('40', 0, '30'), { appointment: 30n, tip: 10n });
    assert.deepEqual(splitReceipt('40.001', 3, '30000'), { appointment: 30000n, tip: 10001n });
    for (const invalid of ['', '-1', 'a', '1.001', '1e3']) {
        assert.equal(splitReceipt(invalid, 2, '3000'), null);
    }
    assert.equal(splitReceipt('1.0', 0, '0'), null);
});

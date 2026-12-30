import { test } from 'node:test';
import assert from 'node:assert/strict';

import { measuredValue, monthsInOrder } from '../../assets/lib/statistic_series.js';

test('months run from the oldest to the newest', () => {
    const months = ['2026-12', '2026-02', '2025-11'];

    assert.deepEqual(monthsInOrder(months), ['2025-11', '2026-02', '2026-12']);
    assert.deepEqual(months, ['2026-12', '2026-02', '2025-11'], 'the source list stays as it is');
});

test('a missing estimate is a gap, not a zero', () => {
    for (const value of ['0', 0, '', undefined, null, 'abc']) {
        assert.equal(measuredValue(value), null, String(value));
    }

    assert.equal(measuredValue('120'), 120);
    assert.equal(measuredValue('1.5'), 1.5);
});

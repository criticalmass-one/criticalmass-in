// Ein Ladevorgang der Heatmap im Hintergrund: wann gezeichnet wird und was ein Abbruch hinterlaesst.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { HeatLoad } from '../../assets/lib/heat_load.js';

const settle = () => new Promise((resolve) => setImmediate(resolve));
const year = (name, count) => Array.from({ length: count }, (unused, index) => ({ name: name + '-' + index }));

/**
 * Ein Holen, das die Jahre auf Zuruf liefert: Jeder Aufruf von `load` ist ein
 * Lauf mit eigenem `deliver`, `finish` und `fail`.
 */
function harness({ withFirst = true } = {}) {
    const runs = [];
    const shown = [];
    const firsts = [];

    const loader = new HeatLoad({
        load: (onLines, options) => new Promise((resolve, reject) => {
            runs.push({
                options,
                deliver: (lines) => onLines(lines),
                finish: (complete = true) => resolve(complete),
                fail: () => reject(new Error('HTTP 500')),
            });
        }),
        show: (lines) => shown.push(lines),
        onFirst: withFirst ? (lines) => firsts.push(lines) : null,
    });

    return { loader, runs, shown, firsts };
}

test('five years are drawn twice: with the first lines and at the end', async () => {
    const { loader, runs, shown, firsts } = harness();
    const done = loader.start();
    const years = [year('a', 3), year('b', 2), year('c', 4), year('d', 1), year('e', 2)];

    runs[0].deliver(years[0]);
    assert.equal(shown.length, 1);
    assert.deepEqual(shown[0], years[0]);

    for (const lines of years.slice(1)) {
        runs[0].deliver(lines);
    }

    assert.equal(shown.length, 1);

    runs[0].finish();
    await done;

    assert.equal(shown.length, 2);
    assert.deepEqual(shown[1], years.flat());
    assert.equal(firsts.length, 1);
    assert.deepEqual(firsts[0], years[0]);
    assert.equal(loader.loaded, true);
    assert.equal(loader.running, false);
});

test('an empty first year postpones the first drawing', async () => {
    const { loader, runs, shown, firsts } = harness();
    const done = loader.start();
    const second = year('b', 2);

    runs[0].deliver([]);
    assert.equal(shown.length, 0);
    assert.equal(firsts.length, 0);

    runs[0].deliver(second);
    assert.equal(shown.length, 1);
    assert.deepEqual(firsts, [second]);

    runs[0].finish();
    await done;

    assert.equal(shown.length, 1);
});

test('a single year is drawn once', async () => {
    const { loader, runs, shown } = harness();
    const done = loader.start();

    runs[0].deliver(year('a', 5));
    runs[0].finish();
    await done;

    assert.equal(shown.length, 1);
    assert.equal(loader.loaded, true);
});

test('no lines at all draw nothing', async () => {
    const { loader, runs, shown, firsts } = harness();
    const done = loader.start();

    runs[0].deliver([]);
    runs[0].finish();
    await done;

    assert.equal(shown.length, 0);
    assert.equal(firsts.length, 0);
    assert.equal(loader.loaded, true);
});

test('every drawing gets a list of its own', async () => {
    const { loader, runs, shown } = harness();
    const done = loader.start();

    runs[0].deliver(year('a', 2));
    runs[0].deliver(year('b', 2));
    runs[0].finish();
    await done;

    assert.notEqual(shown[0], shown[1]);
    assert.equal(shown[0].length, 2);
    assert.equal(shown[1].length, 4);

    shown[1].push({ name: 'foreign' });
    assert.equal(shown[0].length, 2);
});

test('it works without a listener for the first lines', async () => {
    const { loader, runs, shown } = harness({ withFirst: false });
    const done = loader.start();

    runs[0].deliver(year('a', 2));
    runs[0].finish();
    await done;

    assert.equal(shown.length, 1);
});

test('stopping aborts the signal and nothing is drawn afterwards', async () => {
    const { loader, runs, shown, firsts } = harness();
    const done = loader.start();

    runs[0].deliver(year('a', 2));
    assert.equal(runs[0].options.signal.aborted, false);
    assert.equal(runs[0].options.alive(), true);

    loader.stop();

    assert.equal(runs[0].options.signal.aborted, true);
    assert.equal(runs[0].options.alive(), false);
    assert.equal(loader.running, false);

    runs[0].deliver(year('b', 2));
    runs[0].finish();
    await done;

    assert.equal(shown.length, 1);
    assert.equal(firsts.length, 1);
    assert.equal(loader.loaded, false);
});

test('stopping before the first lines draws nothing', async () => {
    const { loader, runs, shown } = harness();
    const done = loader.start();

    loader.stop();
    runs[0].deliver(year('a', 2));
    runs[0].fail();
    await done;

    assert.equal(shown.length, 0);
    assert.equal(loader.loaded, false);
});

test('a restart right after stopping is a run of its own', async () => {
    const { loader, runs, shown, firsts } = harness();
    const first = loader.start();

    runs[0].deliver(year('old', 2));
    loader.stop();

    const second = loader.start();

    assert.equal(runs.length, 2);
    assert.notEqual(runs[1].options.signal, runs[0].options.signal);
    assert.equal(runs[1].options.signal.aborted, false);
    assert.equal(runs[1].options.alive(), true);
    assert.equal(runs[0].options.alive(), false);
    assert.equal(loader.running, true);

    // Die spaete Antwort des alten Laufs.
    runs[0].deliver(year('old-late', 3));
    runs[0].finish();
    await first;

    assert.equal(shown.length, 1);
    assert.equal(loader.loaded, false);
    assert.equal(loader.running, true);

    const fresh = [year('new', 2), year('new-b', 1)];
    runs[1].deliver(fresh[0]);
    runs[1].deliver(fresh[1]);
    runs[1].finish();
    await second;

    assert.equal(shown.length, 3);
    assert.deepEqual(shown[1], fresh[0]);
    assert.deepEqual(shown[2], fresh.flat());
    assert.equal(firsts.length, 2);
    assert.equal(loader.loaded, true);
});

test('an aborted run that ends with an error stays silent', async () => {
    const { loader, runs, shown } = harness();
    const first = loader.start();

    loader.stop();
    const second = loader.start();

    runs[0].fail();
    await first;

    assert.equal(loader.running, true);

    runs[1].deliver(year('a', 1));
    runs[1].finish();
    await second;

    assert.equal(shown.length, 1);
    assert.equal(loader.loaded, true);
});

test('a failure in the third year draws what is there and allows a new run', async () => {
    const { loader, runs, shown } = harness();
    const done = loader.start();
    const years = [year('a', 2), year('b', 3)];

    runs[0].deliver(years[0]);
    runs[0].deliver(years[1]);
    runs[0].fail();
    await done;

    assert.equal(shown.length, 2);
    assert.deepEqual(shown[1], years.flat());
    assert.equal(loader.loaded, false);
    assert.equal(loader.running, false);

    const again = loader.start();

    assert.equal(runs.length, 2);

    runs[1].deliver(years[0]);
    runs[1].finish();
    await again;

    // Der neue Lauf sammelt fuer sich: nichts aus dem gescheiterten.
    assert.deepEqual(shown[2], years[0]);
    assert.equal(loader.loaded, true);
});

test('a run that the map ended is not complete', async () => {
    const { loader, runs, shown } = harness();
    const done = loader.start();

    runs[0].deliver(year('a', 2));
    runs[0].finish(false);
    await done;

    assert.equal(shown.length, 1);
    assert.equal(loader.loaded, false);
});

test('once everything is loaded nothing is fetched again', async () => {
    const { loader, runs, shown } = harness();
    const done = loader.start();

    runs[0].deliver(year('a', 2));
    runs[0].finish();
    await done;

    loader.stop();
    await loader.start();
    await settle();

    assert.equal(runs.length, 1);
    assert.equal(shown.length, 1);
    assert.equal(loader.loaded, true);
});

test('starting during a run does not begin a second one', async () => {
    const { loader, runs } = harness();
    const done = loader.start();

    loader.start();
    loader.start();

    assert.equal(runs.length, 1);

    runs[0].finish();
    await done;
});

test('a load function that throws at once is a silent failure', async () => {
    const shown = [];
    const loader = new HeatLoad({
        load: () => {
            throw new Error('offline');
        },
        show: (lines) => shown.push(lines),
    });

    await loader.start();

    assert.equal(shown.length, 0);
    assert.equal(loader.loaded, false);
    assert.equal(loader.running, false);
});

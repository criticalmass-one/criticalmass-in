// Wann der Entwurf geschrieben und wann er verworfen wird (DraftKeeper in route_draft.js).
import { test, beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';

import { DraftKeeper, removeDraft } from '../../assets/lib/route_draft.js';

const NAME = 'criticalmass.route.draft.7-neu';
const DELAY = 400;

class Storage {
    constructor() {
        this.entries = new Map();
        this.writes = 0;
    }

    getItem(name) {
        return this.entries.has(name) ? this.entries.get(name) : null;
    }

    setItem(name, value) {
        this.writes += 1;
        this.entries.set(name, String(value));
    }

    removeItem(name) {
        this.entries.delete(name);
    }
}

// Eine Uhr, die nur laeuft, wenn der Test sie stellt.
class Clock {
    constructor() {
        this.now = 0;
        this.next = 1;
        this.timers = new Map();
    }

    set(callback, milliseconds) {
        const id = this.next++;

        this.timers.set(id, { callback, at: this.now + milliseconds });

        return id;
    }

    clear(id) {
        this.timers.delete(id);
    }

    advance(milliseconds) {
        this.now += milliseconds;

        for (const [id, timer] of [...this.timers]) {
            if (timer.at <= this.now && this.timers.has(id)) {
                this.timers.delete(id);
                timer.callback();
            }
        }
    }
}

let storage;
let clock;
let route;
let keeper;

function stored() {
    const text = storage.getItem(NAME);

    return null === text ? null : JSON.parse(text).polyline;
}

// Eine Aenderung an der Route durch die Person.
function change(polyline) {
    route.polyline = polyline;
    keeper.schedule();
}

beforeEach(() => {
    storage = new Storage();
    clock = new Clock();
    route = { polyline: 'saved' };
    globalThis.window = { sessionStorage: storage };
    keeper = new DraftKeeper({ key: '7-neu', state: () => ({ ...route }), delay: DELAY, timer: clock });
});

afterEach(() => {
    delete globalThis.window;
});

test('a change is written after the delay, not before', () => {
    change('a');
    clock.advance(DELAY - 1);

    assert.equal(stored(), null);

    clock.advance(1);

    assert.equal(stored(), 'a');
    assert.equal(storage.writes, 1);
});

test('several changes in a row are written once, with the last state', () => {
    change('a');
    clock.advance(200);
    change('b');
    clock.advance(DELAY);

    assert.equal(stored(), 'b');
    assert.equal(storage.writes, 1);
});

test('leaving writes a change that is still waiting, and nothing without one', () => {
    keeper.leave();

    assert.equal(stored(), null);

    change('a');
    keeper.leave();

    assert.equal(stored(), 'a');

    clock.advance(DELAY);

    assert.equal(storage.writes, 1);
});

test('hiding the page writes a change that is still waiting, and nothing without one', () => {
    keeper.hide();

    assert.equal(stored(), null);

    change('a');
    keeper.hide();

    assert.equal(stored(), 'a');

    keeper.hide();

    assert.equal(storage.writes, 1);
});

test('a reload right after a change keeps the change', () => {
    change('a');
    keeper.asking();

    assert.equal(stored(), 'a');

    keeper.leave();

    assert.equal(stored(), 'a');
    assert.equal(storage.writes, 1);
});

test('the back arrow, confirmed, removes the draft and drops the waiting change', () => {
    change('a');
    clock.advance(DELAY);
    change('b');

    keeper.discard();
    keeper.asking();
    keeper.hide();
    keeper.leave();

    assert.equal(stored(), null);

    clock.advance(DELAY);

    assert.equal(stored(), null);
    assert.equal(storage.writes, 1);
});

test('the back arrow without changes removes a draft that was restored', () => {
    storage.setItem(NAME, JSON.stringify({ polyline: 'restored' }));

    keeper.discard();
    keeper.asking();
    keeper.leave();

    assert.equal(stored(), null);
});

test('a browser that never asks does not discard', () => {
    change('a');

    keeper.discard();
    keeper.leave();

    assert.equal(stored(), 'a');
});

test('leaving without a question from the browser does not discard', () => {
    // Nothing unsaved in the eyes of the page: beforeunload fires, but nobody is asked.
    change('a');
    clock.advance(DELAY);

    keeper.keep();
    keeper.discard();
    keeper.asking(false);
    keeper.leave();

    assert.equal(stored(), 'a');
});

test('leaving without a question still writes a pending change', () => {
    change('a');

    keeper.discard();
    keeper.asking(false);
    keeper.leave();

    assert.equal(stored(), 'a');
});

test('after an unasked leaving, a later confirmed question discards', () => {
    change('a');
    clock.advance(DELAY);

    keeper.discard();
    keeper.asking(false);
    keeper.discard();
    keeper.asking(true);
    keeper.leave();

    assert.equal(stored(), null);
});

test('a refused question followed by leaving through the browser keeps the draft', () => {
    change('a');

    keeper.discard();
    keeper.asking();
    // Abgelehnt, die Seite nicht beruehrt, dann der Zurueck-Knopf des Browsers.
    keeper.asking();
    keeper.leave();

    assert.equal(stored(), 'a');
});

test('a refused question lets the waiting change be written after the delay', () => {
    change('a');

    keeper.discard();
    keeper.asking();

    assert.equal(stored(), null);

    clock.advance(DELAY);

    assert.equal(stored(), 'a');
});

test('staying on the page after the back arrow keeps the draft', () => {
    change('a');

    keeper.discard();
    keeper.asking();
    keeper.keep();
    keeper.leave();

    assert.equal(stored(), 'a');
});

test('drawing on after the back arrow keeps the draft', () => {
    change('a');

    keeper.discard();
    keeper.asking();
    change('b');
    keeper.asking();
    keeper.leave();

    assert.equal(stored(), 'b');
});

test('a second click on the back arrow, confirmed, discards', () => {
    change('a');

    keeper.discard();
    keeper.asking();
    keeper.keep();
    keeper.discard();
    keeper.asking();
    keeper.leave();

    assert.equal(stored(), null);
});

test('a segment that arrives by itself is written but does not undo the discarding', () => {
    change('a');
    keeper.discard();
    keeper.asking();

    route.polyline = 'routed';
    keeper.record();
    clock.advance(DELAY);

    assert.equal(stored(), 'routed');

    keeper.leave();

    assert.equal(stored(), null);
});

test('saving writes once, and nothing brings the draft back after the view removed it', () => {
    change('a');

    // finishSubmit(), dann die Navigation zur Ansicht.
    keeper.keep();
    keeper.flush();
    keeper.asking();
    keeper.leave();

    assert.equal(stored(), 'a');
    assert.equal(storage.writes, 1);

    // Die Routenansicht raeumt auf.
    removeDraft('7-neu');

    keeper.hide();
    keeper.leave();
    keeper.asking();
    clock.advance(DELAY);

    assert.equal(stored(), null);
    assert.equal(storage.writes, 1);
});

test('saving after the back arrow was refused keeps the draft', () => {
    change('a');
    keeper.discard();
    keeper.asking();

    keeper.keep();
    keeper.flush();
    keeper.leave();

    assert.equal(stored(), 'a');
});

test('stop writes nothing any more', () => {
    change('a');
    keeper.stop();
    clock.advance(DELAY);
    keeper.leave();

    assert.equal(stored(), null);
    assert.equal(storage.writes, 0);
});

test('nothing throws when the storage refuses every call', () => {
    globalThis.window = {
        sessionStorage: {
            setItem() {
                throw new Error('locked');
            },
            removeItem() {
                throw new Error('locked');
            },
        },
    };

    change('a');

    assert.doesNotThrow(() => keeper.flush());
    assert.doesNotThrow(() => {
        keeper.discard();
        keeper.asking();
        keeper.leave();
    });
});

test('segments that arrive by themselves write nothing as long as nobody changed the route', () => {
    // Eine gespeicherte Route mit offenen Abschnitten wird geoeffnet, die Abschnitte kommen nach.
    route.polyline = 'routed';
    keeper.record();
    clock.advance(DELAY);
    keeper.hide();
    keeper.asking(false);
    keeper.leave();

    assert.equal(stored(), null);
    assert.equal(storage.writes, 0);
});

test('an unsaved state from the start is written when segments arrive', () => {
    // Uebernommener Entwurf oder abgelehntes Formular: ungespeichert, ohne Aenderung in dieser Sitzung.
    keeper.touch();
    route.polyline = 'routed';
    keeper.record();
    clock.advance(DELAY);

    assert.equal(stored(), 'routed');
});

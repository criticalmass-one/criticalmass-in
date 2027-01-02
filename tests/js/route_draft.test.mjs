// Der Entwurf im sessionStorage. Das Modul liest window.sessionStorage erst beim Aufruf.
import { test, afterEach } from 'node:test';
import assert from 'node:assert/strict';

import { readDraft, writeDraft, removeDraft, removeForeignDrafts, removeAllDrafts, DraftKeeper } from '../../assets/lib/route_draft.js';

const PREFIX = 'criticalmass.route.draft.';

class Storage {
    constructor(entries = {}) {
        this.entries = new Map(Object.entries(entries));
    }

    get length() {
        return this.entries.size;
    }

    key(index) {
        return [...this.entries.keys()][index] ?? null;
    }

    getItem(name) {
        return this.entries.has(name) ? this.entries.get(name) : null;
    }

    setItem(name, value) {
        this.entries.set(name, String(value));
    }

    removeItem(name) {
        this.entries.delete(name);
    }

    names() {
        return [...this.entries.keys()].sort();
    }
}

// Ein privates Fenster: Jeder Zugriff wirft.
class LockedStorage {
    get length() {
        throw new Error('locked');
    }

    key() {
        throw new Error('locked');
    }

    getItem() {
        throw new Error('locked');
    }

    setItem() {
        throw new Error('locked');
    }

    removeItem() {
        throw new Error('locked');
    }
}

function use(storage) {
    globalThis.window = { sessionStorage: storage };

    return storage;
}

afterEach(() => {
    delete globalThis.window;
});

test('writeDraft, readDraft and removeDraft work under the prefix', () => {
    const storage = use(new Storage());
    const draft = { polyline: 'abc', waypoints: [{ i: 0 }], profile: 'gravel' };

    writeDraft('7-neu', draft);

    assert.deepEqual(storage.names(), [PREFIX + '7-neu']);
    assert.deepEqual(readDraft('7-neu'), draft);
    assert.equal(readDraft('7-3-1700000000'), null);

    removeDraft('7-neu');

    assert.deepEqual(storage.names(), []);
    assert.equal(readDraft('7-neu'), null);
});

test('readDraft is null for broken JSON and for JSON that is no object', () => {
    use(new Storage({
        [PREFIX + 'broken']: '{"polyline":',
        [PREFIX + 'text']: '"x"',
        [PREFIX + 'number']: '5',
        [PREFIX + 'null']: 'null',
        [PREFIX + 'empty']: '',
    }));

    for (const key of ['broken', 'text', 'number', 'null', 'empty', 'missing']) {
        assert.equal(readDraft(key), null, key);
    }
});

test('nothing throws when the storage refuses every call', () => {
    use(new LockedStorage());

    assert.equal(readDraft('7-neu'), null);
    assert.doesNotThrow(() => writeDraft('7-neu', { polyline: 'abc' }));
    assert.doesNotThrow(() => removeDraft('7-neu'));
    assert.doesNotThrow(() => removeForeignDrafts('7-neu'));
});

test('nothing throws without a window', () => {
    assert.equal(typeof globalThis.window, 'undefined');

    assert.equal(readDraft('7-neu'), null);
    assert.doesNotThrow(() => writeDraft('7-neu', { polyline: 'abc' }));
    assert.doesNotThrow(() => removeDraft('7-neu'));
    assert.doesNotThrow(() => removeForeignDrafts('7-neu'));
});

test('removeForeignDrafts removes the drafts of other accounts only', () => {
    const storage = use(new Storage({
        [PREFIX + '7-neu']: '{}',
        [PREFIX + '7-3-1700000000']: '{}',
        [PREFIX + '8-neu']: '{}',
        [PREFIX + '71-3-1700000000']: '{}',
        'criticalmass.route.heatmap': 'off',
        other: 'x',
    }));

    removeForeignDrafts('7-neu');

    assert.deepEqual(storage.names(), [PREFIX + '7-3-1700000000', PREFIX + '7-neu', 'criticalmass.route.heatmap', 'other'].sort());
});

test('removeForeignDrafts removes nothing for a key without an account', () => {
    const storage = use(new Storage({ [PREFIX + '7-neu']: '{}', [PREFIX + '8-neu']: '{}' }));

    removeForeignDrafts('neu');

    assert.equal(storage.length, 2);
});

test('removeAllDrafts removes every draft and keeps the page from writing another', () => {
    const storage = use(new Storage({
        [PREFIX + '7-neu']: '{}',
        [PREFIX + '8-3-1700000000']: '{}',
        other: 'x',
    }));
    const keeper = new DraftKeeper({ key: '7-neu', state: () => ({ polyline: 'abc' }), timer: { set: () => 1, clear: () => {} } });
    keeper.schedule();

    removeAllDrafts();
    keeper.asking();
    keeper.leave();

    assert.deepEqual(storage.names(), ['other']);

    // Doch geblieben und weitergezeichnet.
    keeper.schedule();
    keeper.leave();

    assert.deepEqual(storage.names(), [PREFIX + '7-neu', 'other']);
});

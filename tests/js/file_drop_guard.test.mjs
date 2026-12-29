import assert from 'node:assert/strict';
import { test } from 'node:test';
import { guardFileDrops } from '../../assets/lib/file_drop_guard.js';

function drag(type, types) {
    const event = new Event(type, { cancelable: true });
    event.dataTransfer = { types, dropEffect: 'copy' };

    return event;
}

test('a file dropped beside the upload area is not opened by the browser', () => {
    const page = new EventTarget();
    guardFileDrops(page);

    for (const type of ['dragover', 'drop']) {
        const event = drag(type, ['Files']);
        page.dispatchEvent(event);

        assert.equal(event.defaultPrevented, true);
        assert.equal(event.dataTransfer.dropEffect, 'none');
    }
});

test('a drop the upload area has accepted stays as it is', () => {
    const page = new EventTarget();
    page.addEventListener('dragover', (event) => event.preventDefault());
    guardFileDrops(page);

    const event = drag('dragover', ['Files']);
    page.dispatchEvent(event);

    assert.equal(event.dataTransfer.dropEffect, 'copy');
});

test('dragged text is left alone', () => {
    const page = new EventTarget();
    guardFileDrops(page);

    const event = drag('drop', ['text/plain']);
    page.dispatchEvent(event);

    assert.equal(event.defaultPrevented, false);
});

test('the guard can be removed', () => {
    const page = new EventTarget();
    guardFileDrops(page)();

    const event = drag('drop', ['Files']);
    page.dispatchEvent(event);

    assert.equal(event.defaultPrevented, false);
});

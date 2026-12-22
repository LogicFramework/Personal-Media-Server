// Discover's buttons without reloading (public/assets/js/discover.js). Run: node --test tests/js

import assert from 'node:assert/strict';
import { test } from 'node:test';

/** Just enough of a form of modules/Discovery/Views/buttons.php, with its field named "action". */
function markForm(fields, item, disabled = false) {
    const inputs = Object.fromEntries(Object.entries(fields).map(([name, value]) => [name, { name, value }]));
    const button = { disabled, textContent: 'Hide', className: '', focused: false, focus() { this.focused = true; } };

    return {
        listeners: [],
        submitted: 0,
        button,
        inputs,
        // As in a browser: a field's name wins over the form's own property.
        action: inputs.action,
        getAttribute: (name) => (name === 'action' ? '/suggestions/mark' : null),
        querySelector: (selector) => (selector === 'button' ? button : inputs[/\[name="(\w+)"\]/.exec(selector)?.[1]] ?? null),
        closest: (selector) => (selector === '[data-suggestion]' ? item : null),
        cloneNode: () => markForm(fields, null, button.disabled),
        addEventListener(type, listener) { this.listeners.push(listener); },
        removeEventListener() {},
        submit() { this.submitted++; },
    };
}

test('a button posts to its form\'s address, and the message with its way back takes the title\'s place', async () => {
    const item = { place: null, replaceWith(box) { this.place = box; } };
    const form = markForm({ kind: 'movie', tmdb_id: '604', action: 'want' }, item);
    const status = { dataset: { undoLabel: 'Undo' }, shown: null, replaceChildren(box) { this.shown = box; } };
    const wanted = { textContent: 'Wanted (0)' };
    const posted = [];
    let reloads = 0;

    globalThis.window = { location: { reload() { reloads++; } } };
    globalThis.document = {
        querySelector: (selector) => ({ '[data-discover-status]': status, '[data-discover-wanted]': wanted }[selector] ?? null),
        querySelectorAll: () => [form],
        createElement: () => ({ children: [], append(...items) { this.children.push(...items); } }),
    };
    globalThis.FormData = class {};
    globalThis.fetch = async (address) => {
        posted.push(String(address));

        return {
            ok: true,
            json: async () => (posted.length === 1
                ? { message: 'On your list.', undo: { kind: 'movie', tmdbId: 604, action: 'unwant' }, wanted: 'Wanted (1)' }
                : { message: 'Off your list.', undo: null, wanted: 'Wanted (0)' }),
        };
    };

    await import('../../public/assets/js/discover.js');
    await form.listeners[0]({ currentTarget: form, preventDefault() {} });

    assert.deepEqual(posted, ['/suggestions/mark']);
    assert.equal(form.submitted, 0, 'The page is not posted a second time.');
    assert.equal(wanted.textContent, 'Wanted (1)');
    assert.equal(status.shown.textContent, 'On your list.');

    const [text, undo] = item.place.children;
    assert.equal(text.textContent, 'On your list.');
    assert.equal(undo.inputs.action.value, 'unwant');
    assert.equal(undo.button.textContent, 'Undo');
    assert.equal(undo.button.disabled, false, 'The way back can be pressed.');
    assert.equal(undo.button.focused, true);

    await undo.listeners[0]({ currentTarget: undo, preventDefault() {} });

    assert.equal(posted.length, 2);
    assert.equal(reloads, 1, 'Taking it back shows the list as it is now.');
});

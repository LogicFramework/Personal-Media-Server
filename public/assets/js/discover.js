// The buttons of Discover, Wanted and Hidden without reloading: a line with the message and its
// "Undo" button takes the place of the title, until the next one. Without this script the forms
// post and the page comes back with that line at its top.
const status = document.querySelector('[data-discover-status]');

/** The line of the last title, still on the page. */
let last = null;

function undoForm(source, undo) {
    const form = source.cloneNode(true);
    form.querySelector('[name="kind"]').value = undo.kind;
    form.querySelector('[name="tmdb_id"]').value = String(undo.tmdbId);
    form.querySelector('[name="action"]').value = undo.action;
    const button = form.querySelector('button');
    button.textContent = status?.dataset.undoLabel ?? button.textContent;
    button.className = 'btn btn-sm btn-quiet';
    // The button it was copied from is disabled since it was pressed.
    button.disabled = false;
    form.addEventListener('submit', submit);
    return form;
}

/** The line of the title before goes, and its section when nothing else is in it. */
function clearLast() {
    const section = last?.closest('[data-suggestions]');
    last?.remove();
    last = null;

    if (section?.querySelector('[data-suggestion]') === null) {
        section.remove();
    }
}

function say(item, answer, source) {
    const box = document.createElement('div');
    box.className = 'alert alert-info pms-suggestion-done d-flex flex-wrap align-items-center gap-2 mb-0';
    const text = document.createElement('span');
    text.className = 'me-auto min-w-0 text-break';
    text.textContent = answer.message;
    const form = undoForm(source, answer.undo);
    box.append(text, form);
    item.replaceWith(box);
    clearLast();
    last = box;
    form.querySelector('button').focus({ preventScroll: true });

    // Read out by screen readers; the line itself is what is seen.
    const spoken = document.createElement('span');
    spoken.className = 'visually-hidden';
    spoken.textContent = answer.message;
    status?.replaceChildren(spoken);
}

async function submit(event) {
    const form = event.currentTarget;
    event.preventDefault();
    const button = form.querySelector('button');
    button.disabled = true;

    try {
        // Not form.action: the field named "action" hides it.
        const response = await fetch(form.getAttribute('action'), {
            method: 'POST',
            body: new FormData(form),
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        const answer = await response.json();
        const item = form.closest('[data-suggestion]');

        if (item === null || answer.undo === null) {
            // Taking something back shows the list as it is now.
            window.location.reload();
            return;
        }

        const wanted = document.querySelector('[data-discover-wanted]');

        if (wanted !== null) {
            wanted.textContent = answer.wanted;
        }

        say(item, answer, form);
    } catch {
        // The page itself does it.
        form.removeEventListener('submit', submit);
        form.submit();
    }
}

for (const form of document.querySelectorAll('form[data-discover-mark]')) {
    form.addEventListener('submit', submit);
}

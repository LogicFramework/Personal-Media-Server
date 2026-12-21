// The buttons of Discover, Wanted and Hidden without reloading: the title leaves the page and the
// message with its "Undo" button takes the place of the status line. Without this script the forms
// post and the page comes back the same way.
const status = document.querySelector('[data-discover-status]');

function undoForm(source, undo) {
    const form = source.cloneNode(true);
    form.querySelector('[name="kind"]').value = undo.kind;
    form.querySelector('[name="tmdb_id"]').value = String(undo.tmdbId);
    form.querySelector('[name="action"]').value = undo.action;
    form.querySelector('button').textContent = status?.dataset.undoLabel ?? form.querySelector('button').textContent;
    form.querySelector('button').className = 'btn btn-sm btn-quiet';
    return form;
}

function say(message, undo, source) {
    if (status === null) {
        return;
    }

    const box = document.createElement('div');
    box.className = 'alert alert-info d-flex flex-wrap align-items-center gap-2';
    const text = document.createElement('span');
    text.className = 'me-auto';
    text.textContent = message;
    box.append(text);

    if (undo !== null) {
        const form = undoForm(source, undo);
        form.addEventListener('submit', submit);
        box.append(form);
    }

    status.replaceChildren(box);
}

async function submit(event) {
    const form = event.currentTarget;
    event.preventDefault();
    const button = form.querySelector('button');
    button.disabled = true;

    try {
        const response = await fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        const answer = await response.json();
        const action = form.querySelector('[name="action"]').value;

        if (action === 'restore' || action === 'unwant') {
            // Taking something back shows the list as it is now.
            window.location.reload();
            return;
        }

        const item = form.closest('[data-suggestion], .list-group-item');
        const next = item?.nextElementSibling?.querySelector('button, a');
        item?.remove();
        say(answer.message, answer.undo, form);
        next?.focus();
    } catch {
        // The page itself does it.
        form.removeEventListener('submit', submit);
        form.submit();
    }
}

for (const form of document.querySelectorAll('form[data-discover-mark]')) {
    form.addEventListener('submit', submit);
}

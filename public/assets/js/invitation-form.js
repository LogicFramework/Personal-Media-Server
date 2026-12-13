// The invitation form: what depends on the kind, on "all libraries" or a selection, and on
// "custom" uses is shown or hidden, and movies, series and collections are found by searching.
export function initInvitationForm() {
    const form = document.querySelector('[data-invite-form]');

    if (!form) {
        return;
    }

    const text = JSON.parse(form.dataset.strings ?? '{}');

    function sync() {
        const kind = form.querySelector('input[name="kind"]:checked')?.value;
        const access = form.querySelector('input[name="access"]:checked')?.value;
        const uses = form.querySelector('select[name="uses"]')?.value;

        for (const element of form.querySelectorAll('[data-for-kind]')) {
            element.hidden = element.dataset.forKind !== kind;
        }

        for (const element of form.querySelectorAll('[data-for-access]')) {
            element.hidden = element.dataset.forAccess !== access;
        }

        for (const element of form.querySelectorAll('[data-for-uses]')) {
            element.hidden = kind !== 'link' || element.dataset.forUses !== uses;
        }

        form.elements.email.required = kind === 'email';
    }

    form.addEventListener('change', sync);
    sync();

    for (const picker of form.querySelectorAll('[data-picker]')) {
        initPicker(picker, text);
    }
}

function initPicker(picker, text) {
    const kind = picker.dataset.picker;
    const input = picker.querySelector('[data-picker-input]');
    const results = picker.querySelector('[data-picker-results]');
    const chosen = picker.querySelector('[data-picker-chosen]');
    const status = picker.querySelector('[data-picker-status]');
    let timer;
    let pending;

    function describe(item) {
        return item.year ? `${item.name} (${item.year})` : item.name;
    }

    function chosenValues() {
        return new Set([...chosen.querySelectorAll('input[type="hidden"]')].map((field) => field.value));
    }

    function choose(item) {
        if (chosenValues().has(item.value)) {
            return;
        }

        const row = document.createElement('li');
        const label = document.createElement('span');
        const hidden = document.createElement('input');
        const remove = document.createElement('button');

        row.className = 'd-flex align-items-center gap-2 mb-1';
        label.className = 'text-break';
        label.dir = 'auto';
        label.textContent = describe(item);
        hidden.type = 'hidden';
        hidden.name = 'picks[]';
        hidden.value = item.value;
        remove.type = 'button';
        remove.className = 'btn btn-sm btn-quiet';
        remove.dataset.pickerRemove = '';
        remove.textContent = text.remove;
        remove.setAttribute('aria-label', `${text.remove}: ${describe(item)}`);
        row.append(label, hidden, remove);
        chosen.append(row);
        status.textContent = `${text.added}: ${describe(item)}`;
    }

    chosen.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-picker-remove]');

        if (remove) {
            remove.closest('li').remove();
            input.focus();
        }
    });

    async function search() {
        const term = input.value.trim();
        pending?.abort();
        results.replaceChildren();

        if (term.length < 2) {
            status.textContent = '';
            return;
        }

        pending = new AbortController();

        try {
            const url = `/admin/invitations/search?kind=${encodeURIComponent(kind)}&q=${encodeURIComponent(term)}`;
            const response = await fetch(url, { signal: pending.signal, headers: { Accept: 'application/json' } });

            if (!response.ok) {
                status.textContent = text.failed;
                return;
            }

            const { data } = await response.json();

            for (const item of data) {
                const row = document.createElement('li');
                const add = document.createElement('button');

                add.type = 'button';
                add.className = 'btn btn-sm btn-outline-secondary text-start';
                add.textContent = describe(item);
                add.dir = 'auto';
                add.addEventListener('click', () => {
                    choose({ ...item, value: item.value });
                    results.replaceChildren();
                    input.value = '';
                    input.focus();
                });
                row.className = 'mb-1';
                row.append(add);
                results.append(row);
            }

            status.textContent = data.length === 0 ? text.none : `${data.length} ${text.found}`;
        } catch (error) {
            if (error.name !== 'AbortError') {
                status.textContent = text.failed;
            }
        }
    }

    input.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(search, 250);
    });

    // Enter in the search box must not submit the whole form.
    input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            clearTimeout(timer);
            search();
        }
    });
}

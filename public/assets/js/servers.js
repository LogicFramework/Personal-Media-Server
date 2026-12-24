// The server chooser (/servers): shortcuts to independent servers, kept in this browser only.
// Each server has its own sign-in and its own browser storage; nothing is shared between them.
import {
    add, ensureCurrent, load, parseServerUrl, remove, rename, save, select,
} from './servers-store.js';

export function initServers() {
    const root = document.querySelector('[data-servers]');

    if (!root) {
        return;
    }

    const text = JSON.parse(root.dataset.strings ?? '{}');
    const listElement = root.querySelector('[data-servers-list]');
    const status = root.querySelector('[data-servers-status]');
    const addForm = root.querySelector('[data-servers-add]');
    const errorElement = root.querySelector('[data-servers-error]');
    const urlInput = addForm.elements.url;

    let storage;

    try {
        storage = window.localStorage;
        storage.getItem('pms.servers.probe');
    } catch {
        storage = null;
    }

    root.querySelector('[data-servers-nojs]').hidden = true;

    if (storage === null) {
        const note = document.createElement('p');
        note.className = 'alert alert-warning';
        note.textContent = text.storageOff;
        root.append(note);

        return;
    }

    addForm.hidden = false;

    const origin = window.location.origin;
    let servers = ensureCurrent(load(storage), origin, root.dataset.serverName);
    save(storage, servers);

    const reasons = {
        name: text.errName, url: text.errUrl, scheme: text.errScheme, credentials: text.errCredentials, path: text.errPath,
        query: text.errQuery, fragment: text.errFragment, insecure: text.errInsecure, duplicate: text.errDuplicate,
    };

    function announce(message) {
        status.textContent = '';
        // A change of the text is what a screen reader announces.
        window.setTimeout(() => { status.textContent = message; }, 20);
    }

    function commit(next) {
        servers = next;
        save(storage, servers);
        render();
    }

    function button(label, className, onClick) {
        const element = document.createElement('button');
        element.type = 'button';
        element.className = `btn btn-sm ${className}`;
        element.textContent = label;
        element.addEventListener('click', onClick);

        return element;
    }

    function renameForm(entry, item) {
        const form = document.createElement('form');
        const id = `rename-${servers.indexOf(entry)}`;
        const label = document.createElement('label');
        const input = document.createElement('input');
        const group = document.createElement('div');

        form.className = 'mt-2';
        label.className = 'form-label small';
        label.htmlFor = id;
        label.textContent = text.nameLabel;
        input.className = 'form-control form-control-sm mb-2';
        input.id = id;
        input.maxLength = 60;
        input.value = entry.name;
        input.dir = 'auto';
        input.required = true;
        group.className = 'd-flex gap-2';
        group.append(
            Object.assign(document.createElement('button'), { type: 'submit', className: 'btn btn-sm btn-primary', textContent: text.save }),
            button(text.cancel, 'btn-quiet', () => { form.remove(); item.querySelector('[data-action="rename"]').focus(); }),
        );
        form.append(label, input, group);
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            const result = rename(servers, entry.url, input.value);

            if (!result.ok) {
                input.setCustomValidity(text.errName);
                input.reportValidity();
                input.setCustomValidity('');

                return;
            }

            commit(result.list);
            announce(text.renamed);
        });

        return form;
    }

    function removeBlock(entry, item) {
        const block = document.createElement('div');
        const title = document.createElement('p');
        const body = document.createElement('p');
        const link = document.createElement('a');
        const actions = document.createElement('div');

        block.className = 'mt-2 p-2 border rounded';
        block.setAttribute('role', 'group');
        title.className = 'fw-semibold mb-1';
        title.textContent = text.removeTitle;
        body.className = 'small mb-2';
        body.textContent = text.removeBody;
        link.href = `${entry.url}/`;
        link.rel = 'noopener noreferrer';
        link.className = 'small d-inline-block mb-2';
        link.textContent = text.openToSignOut;
        actions.className = 'd-flex gap-2';
        actions.append(
            button(text.removeConfirm, 'btn-danger', () => {
                commit(remove(servers, entry.url));
                announce(text.removed);
                listElement.querySelector('button')?.focus();
            }),
            button(text.cancel, 'btn-quiet', () => { block.remove(); item.querySelector('[data-action="remove"]').focus(); }),
        );
        block.append(title, body, link, actions);

        return block;
    }

    function render() {
        listElement.replaceChildren();

        if (servers.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'list-group-item px-0 text-body-secondary';
            empty.textContent = text.empty;
            listElement.append(empty);
        }

        for (const entry of servers) {
            const isCurrent = entry.url === origin;
            const item = document.createElement('li');
            const head = document.createElement('div');
            const name = document.createElement('strong');
            const address = document.createElement('span');
            const actions = document.createElement('div');

            item.className = 'list-group-item px-0';
            head.className = 'd-flex flex-wrap align-items-baseline gap-2';
            name.className = 'text-break';
            name.dir = 'auto';
            name.textContent = entry.name;
            head.append(name);

            if (isCurrent) {
                const badge = document.createElement('span');
                badge.className = 'badge text-bg-primary';
                badge.textContent = `\u2713 ${text.current}`;
                head.append(badge);
            }

            address.className = 'd-block small text-body-secondary text-break';
            address.dir = 'ltr';
            address.textContent = entry.url;

            actions.className = 'd-flex flex-wrap gap-2 mt-2';

            if (!isCurrent) {
                const switchButton = button(text.switch, 'btn-primary', () => {
                    const target = parseServerUrl(entry.url);

                    if (target.ok) {
                        save(storage, select(servers, target.origin));
                        announce(text.switching);
                        window.location.assign(`${target.origin}/`);
                    }
                });
                switchButton.dataset.action = 'switch';
                actions.append(switchButton);
            }

            const renameButton = button(text.rename, 'btn-quiet', () => {
                if (!item.querySelector('form')) {
                    const form = renameForm(entry, item);
                    item.append(form);
                    form.querySelector('input').focus();
                }
            });
            renameButton.dataset.action = 'rename';

            // The public demo changes nothing; Remove stays, to clear a shortcut added earlier.
            if (document.body.dataset.demo === undefined) {
                actions.append(renameButton);
            }

            if (!isCurrent) {
                const removeButton = button(text.remove, 'btn-quiet text-danger', () => {
                    if (!item.querySelector('[role="group"]')) {
                        const block = removeBlock(entry, item);
                        item.append(block);
                        block.querySelector('button').focus();
                    }
                });
                removeButton.dataset.action = 'remove';
                actions.append(removeButton);
            }

            item.append(head, address);

            if (entry.url.startsWith('http:')) {
                const plain = document.createElement('span');
                plain.className = 'd-block small text-warning-emphasis';
                plain.textContent = text.plainHttp;
                item.append(plain);
            }

            if (isCurrent) {
                const note = document.createElement('span');
                note.className = 'd-block small text-body-secondary';
                note.textContent = text.currentIsRemoveBlocked;
                item.append(note);
            }

            item.append(actions);
            listElement.append(item);
        }
    }

    addForm.addEventListener('submit', (event) => {
        event.preventDefault();
        errorElement.textContent = '';
        urlInput.removeAttribute('aria-invalid');

        const result = add(servers, addForm.elements.name.value, urlInput.value);

        if (!result.ok) {
            errorElement.textContent = reasons[result.reason] ?? text.errUrl;

            if (result.reason === 'name') {
                addForm.elements.name.focus();
            } else {
                urlInput.setAttribute('aria-invalid', 'true');
                urlInput.focus();
            }

            return;
        }

        commit(result.list);
        addForm.reset();
        announce(text.added);
        addForm.elements.name.focus();
    });

    render();
}

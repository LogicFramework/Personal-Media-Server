// "Copy" buttons: <button data-copy="#field" data-copied="Copied">. Without the clipboard
// interface the field is selected so the person can copy it by hand.
export function initCopy() {
    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-copy]');

        if (!button) {
            return;
        }

        const field = document.querySelector(button.dataset.copy);

        if (!field) {
            return;
        }

        field.focus();
        field.select();

        let done = false;

        try {
            await navigator.clipboard.writeText(field.value);
            done = true;
        } catch {
            try {
                done = document.execCommand('copy');
            } catch {
                done = false;
            }
        }

        const status = document.querySelector(button.dataset.copyStatus ?? '');
        const message = done ? button.dataset.copied : button.dataset.copyFailed;

        if (status) {
            status.textContent = '';
            window.setTimeout(() => { status.textContent = message; }, 20);
        }
    });

    for (const field of document.querySelectorAll('[data-select-on-focus]')) {
        field.addEventListener('focus', () => field.select());
    }
}

/**
 * TV mode: the player's menus (audio, subtitles, speed) as rows of buttons.
 *
 * Many television browsers cannot open a <select>: its list never appears, above all in
 * fullscreen (seen on a TCL television). In TV mode each menu is shown as buttons that mirror
 * the hidden <select>; a button sets the select's value and fires its `change`, so the player's
 * own code does not change. Left and right (and up and down) move between the buttons.
 */
export function initChoosers(scope) {
    if (!('tv' in document.documentElement.dataset)) {
        return;
    }

    for (const select of scope.querySelectorAll('.pms-menus select')) {
        mirror(select);
    }
}

function mirror(select) {
    const label = select.id ? document.querySelector(`label[for="${select.id}"]`) : null;
    const list = document.createElement('div');
    let drawn = '';

    list.className = 'pms-choices';
    list.setAttribute('role', 'radiogroup');
    list.setAttribute('aria-label', label?.textContent.trim() ?? '');

    if (select.dir) {
        list.dir = select.dir;
    }

    const draw = () => {
        const options = [...select.options];
        const state = `${select.disabled}|${select.value}|${options.map((o) => `${o.value}:${o.text}`).join('|')}`;

        if (state === drawn) {
            return;
        }

        const focused = list.contains(document.activeElement) ? document.activeElement.dataset.value : null;

        drawn = state;
        list.replaceChildren(...options.map((option) => {
            const button = document.createElement('button');

            button.type = 'button';
            button.className = 'btn btn-sm btn-quiet';
            button.setAttribute('role', 'radio');
            button.setAttribute('aria-checked', String(option.value === select.value));
            button.dataset.value = option.value;
            button.disabled = select.disabled || option.disabled;
            button.textContent = option.text;

            return button;
        }));

        if (focused !== null) {
            [...list.children].find((button) => button.dataset.value === focused)?.focus();
        }
    };

    list.addEventListener('click', (event) => {
        const button = event.target.closest('button');

        if (!button || button.disabled || select.value === button.dataset.value) {
            return;
        }

        select.value = button.dataset.value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
        draw();
    });

    list.addEventListener('keydown', (event) => {
        const step = { ArrowLeft: -1, ArrowUp: -1, ArrowRight: 1, ArrowDown: 1 }[event.key];
        const buttons = [...list.querySelectorAll('button:not([disabled])')];
        const index = buttons.indexOf(document.activeElement);

        if (step === undefined || index === -1) {
            return;
        }

        event.preventDefault();
        const ltr = getComputedStyle(list).direction !== 'rtl' || event.key === 'ArrowUp' || event.key === 'ArrowDown';
        buttons[(index + (ltr ? step : -step) + buttons.length) % buttons.length].focus();
    });

    // The player fills and sets the selects itself (also by `select.value = …`, which no event
    // or mutation reports), so the buttons follow them by looking twice a second.
    new MutationObserver(draw).observe(select, { childList: true, subtree: true, attributes: true });
    setInterval(draw, 500);

    select.hidden = true;
    label?.removeAttribute('for');
    select.after(list);
    draw();
}

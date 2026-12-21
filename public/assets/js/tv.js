// TV mode: a television browser is driven by the arrow keys of its remote. Each arrow moves the
// focus to the nearest control in that direction, Enter presses it (the browser does that), and
// Back goes to the previous page. On the player page the arrows keep seeking until Down brings the
// focus to the controls; from there they move between the controls, and Up to the picture gives
// them back to the player.

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])';

const KEYS = { ArrowUp: 'up', ArrowDown: 'down', ArrowLeft: 'left', ArrowRight: 'right' };

// Back on a remote arrives as one of these, depending on the television.
const BACK = new Set(['GoBack', 'BrowserBack', 'Backspace', 'Escape', 'XF86Back']);

/**
 * The candidate nearest to `from` in a direction, or null. Rectangles are { left, top, width, height }.
 * Left and right only reach controls in the same row. Up and down go to the next row (the controls
 * level with the nearest one in that direction), never past it, and there prefer the same column,
 * then the shortest distance across.
 *
 * @template T
 * @param {{left: number, top: number, width: number, height: number}} from
 * @param {Array<{rect: {left: number, top: number, width: number, height: number}, item: T}>} candidates
 * @param {'up'|'down'|'left'|'right'} direction
 * @returns {T|null}
 */
export function nearest(from, candidates, direction) {
    const horizontal = direction === 'left' || direction === 'right';
    const forward = direction === 'right' || direction === 'down';
    const ahead = [];

    for (const { rect, item } of candidates) {
        // Distance along the direction, edge to edge; behind or level with `from` does not count.
        const along = horizontal
            ? (forward ? rect.left - (from.left + from.width) : from.left - (rect.left + rect.width))
            : (forward ? rect.top - (from.top + from.height) : from.top - (rect.top + rect.height));
        const centre = horizontal
            ? (forward ? rect.left + rect.width / 2 > from.left + from.width / 2 : rect.left + rect.width / 2 < from.left + from.width / 2)
            : (forward ? rect.top + rect.height / 2 > from.top + from.height / 2 : rect.top + rect.height / 2 < from.top + from.height / 2);

        if (along < -1 || !centre) {
            continue;
        }

        // Gap across the direction: 0 when the two overlap.
        const across = horizontal
            ? Math.max(0, Math.max(rect.top, from.top) - Math.min(rect.top + rect.height, from.top + from.height))
            : Math.max(0, Math.max(rect.left, from.left) - Math.min(rect.left + rect.width, from.left + from.width));
        // Left and right stay in the row; up and down may go to a control off to the side.
        if (horizontal && across > 0) {
            continue;
        }

        ahead.push({ rect, item, along: Math.max(0, along), across });
    }

    let row = ahead;

    // Up and down: only the next row counts, so a short row (two cards at the start) is not
    // skipped for a longer one farther away that happens to lie in the same column.
    if (!horizontal && ahead.length) {
        const closest = ahead.reduce((a, b) => (b.along < a.along || (b.along === a.along && b.across < a.across) ? b : a));
        row = ahead.filter(({ rect }) => rect.top < closest.rect.top + closest.rect.height && closest.rect.top < rect.top + rect.height);
    }

    let best = null;
    let bestScore = Infinity;

    for (const { item, along, across } of row) {
        const score = (across > 0 ? 1e6 : 0) + along + across * 2;

        if (score < bestScore) {
            bestScore = score;
            best = item;
        }
    }

    return best;
}

function visible(element) {
    if (element.closest('[hidden], [inert], .dropdown-menu:not(.show), .collapse:not(.show)')) {
        return false;
    }

    const rect = element.getBoundingClientRect();

    return rect.width > 0 && rect.height > 0 && getComputedStyle(element).visibility !== 'hidden';
}

function candidates(current) {
    // While a menu is open, only its entries.
    const scope = current?.closest('.dropdown-menu.show, .modal.show') ?? document;

    return [...scope.querySelectorAll(FOCUSABLE)]
        .filter((element) => element !== current && visible(element))
        .map((element) => ({ rect: element.getBoundingClientRect(), item: element }));
}

function typing(element) {
    return element instanceof HTMLTextAreaElement
        || element instanceof HTMLSelectElement
        || (element instanceof HTMLInputElement && !['checkbox', 'radio', 'button', 'submit', 'range'].includes(element.type));
}

function move(element) {
    element.focus({ preventScroll: true });
    element.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'smooth' });
}

export function initTv() {
    const root = document.documentElement;

    for (const button of document.querySelectorAll('[data-tv-toggle]')) {
        button.addEventListener('click', () => {
            document.cookie = `pms_tv=${'tv' in root.dataset ? '0' : '1'}; Path=/; Max-Age=31536000; SameSite=Lax`;
            location.reload();
        });
    }

    if (!('tv' in root.dataset)) {
        return;
    }

    const player = document.querySelector('[data-player]');

    // The focus starts on the page's first control rather than nowhere; on the player, on nothing,
    // so that the arrows seek.
    const first = player ? null : [...document.querySelectorAll(`#content ${FOCUSABLE.split(', ').join(`, #content `)}`)].find(visible);
    if (first && document.activeElement === document.body) {
        first.focus({ preventScroll: true });
    }

    document.addEventListener('keydown', (event) => {
        // A row of choices in the player moves the focus itself.
        if (event.altKey || event.ctrlKey || event.metaKey || event.defaultPrevented) {
            return;
        }

        const current = document.activeElement instanceof HTMLElement && document.activeElement !== document.body ? document.activeElement : null;

        if (player) {
            // Back is the player's own (it ends the session before leaving).
            if (BACK.has(event.key)) {
                return;
            }

            // Nothing chosen, or the picture: the arrows seek; Down brings the focus to the controls.
            if (!current || current.matches('video')) {
                const play = player.querySelector('.pms-control-row [data-play]');

                if (event.key === 'ArrowDown' && play && visible(play)) {
                    event.preventDefault();
                    play.focus({ preventScroll: true });
                }

                return;
            }
        }

        if (BACK.has(event.key)) {
            if (current && typing(current)) {
                return;
            }

            event.preventDefault();
            history.back();

            return;
        }

        const direction = KEYS[event.key];

        // Left and right move the caret while typing and a slider's value, up and down change a list's choice.
        const sideways = direction === 'left' || direction === 'right';
        if (!direction
            || (current && typing(current) && (sideways || current instanceof HTMLSelectElement))
            || (sideways && current?.matches('input[type="range"]'))) {
            return;
        }

        const from = current?.getBoundingClientRect() ?? { left: 0, top: 0, width: innerWidth, height: 0 };
        const next = nearest(from, candidates(current), direction);

        event.preventDefault();

        if (next) {
            move(next);
        } else if (direction === 'up') {
            scrollBy({ top: -innerHeight / 2, behavior: 'smooth' });
        } else if (direction === 'down') {
            scrollBy({ top: innerHeight / 2, behavior: 'smooth' });
        }
    });
}

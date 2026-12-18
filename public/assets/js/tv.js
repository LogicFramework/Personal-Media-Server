// TV mode: a television browser is driven by the arrow keys of its remote. Each arrow moves the
// focus to the nearest control in that direction, Enter presses it (the browser does that), and
// Back goes to the previous page. The player keeps its own keys.

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])';

const KEYS = { ArrowUp: 'up', ArrowDown: 'down', ArrowLeft: 'left', ArrowRight: 'right' };

// Back on a remote arrives as one of these, depending on the television.
const BACK = new Set(['GoBack', 'BrowserBack', 'Backspace', 'Escape', 'XF86Back']);

/**
 * The candidate nearest to `from` in a direction, or null. Rectangles are { left, top, width, height }.
 * Left and right only reach controls in the same row. Up and down prefer the same column, then the
 * shortest distance along the direction, then across it.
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
    let best = null;
    let bestScore = Infinity;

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

        const score = (across > 0 ? 1e6 : 0) + Math.max(0, along) + across * 2;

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

    if (!('tv' in root.dataset) || document.querySelector('[data-player]')) {
        return;
    }

    // The focus starts on the page's first control rather than nowhere.
    const first = [...document.querySelectorAll(`#content ${FOCUSABLE.split(', ').join(`, #content `)}`)].find(visible);
    if (first && document.activeElement === document.body) {
        first.focus({ preventScroll: true });
    }

    document.addEventListener('keydown', (event) => {
        if (event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }

        const current = document.activeElement instanceof HTMLElement && document.activeElement !== document.body ? document.activeElement : null;

        if (BACK.has(event.key)) {
            if (current && typing(current)) {
                return;
            }

            event.preventDefault();
            history.back();

            return;
        }

        const direction = KEYS[event.key];

        // Left and right move the caret while typing, up and down change a list's choice.
        if (!direction || (current && typing(current) && (direction === 'left' || direction === 'right' || current instanceof HTMLSelectElement))) {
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

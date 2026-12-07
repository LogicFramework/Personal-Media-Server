// Arrow keys move between title cards, for televisions and keyboards without a
// mouse. It acts only while a card has focus and another card lies in that
// direction; everywhere else the arrow keys keep their normal behavior.
const DIRECTIONS = {
    ArrowLeft: [-1, 0],
    ArrowRight: [1, 0],
    ArrowUp: [0, -1],
    ArrowDown: [0, 1],
};

function center(element) {
    const box = element.getBoundingClientRect();

    return { x: box.left + box.width / 2, y: box.top + box.height / 2 };
}

export function initSpatialNav() {
    document.addEventListener('keydown', (event) => {
        const direction = DIRECTIONS[event.key];
        const current = document.activeElement;

        if (!direction || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || event.defaultPrevented) {
            return;
        }

        if (!current?.matches('main a.pms-card')) {
            return;
        }

        const from = center(current);
        let best = null;
        let bestScore = Infinity;

        for (const candidate of document.querySelectorAll('main a.pms-card')) {
            if (candidate === current || candidate.offsetParent === null) {
                continue;
            }

            const to = center(candidate);
            const along = (to.x - from.x) * direction[0] + (to.y - from.y) * direction[1];
            const across = Math.abs((to.x - from.x) * direction[1]) + Math.abs((to.y - from.y) * direction[0]);

            // Only what lies ahead; the sideways offset counts double so a row stays a row.
            if (along > 4 && along + across * 2 < bestScore) {
                best = candidate;
                bestScore = along + across * 2;
            }
        }

        if (best) {
            event.preventDefault();
            best.focus();
            best.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        }
    });
}

// Shows the times a page marks with <time data-local> in the viewer's own time zone.
// The server sends them in UTC (app/Helpers/clock_helper.php).

const STYLES = {
    long: { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' },
    short: { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' },
    time: { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' },
};
const NUMERIC = { year: 'numeric', month: '2-digit', day: '2-digit', ...STYLES.time };

// timeZone is left out by the page, so the browser's own applies.
export function formatTime(date, style, locale, timeZone) {
    if (style !== 'numeric') {
        return new Intl.DateTimeFormat(locale, { ...STYLES[style], timeZone }).format(date);
    }

    // 2026-12-24 22:50 in every language, in Latin digits.
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en', { ...NUMERIC, timeZone })
        .formatToParts(date).map((part) => [part.type, part.value]));

    return `${parts.year}-${parts.month}-${parts.day} ${parts.hour}:${parts.minute}`;
}

function show(root) {
    for (const element of root.querySelectorAll('time[data-local]')) {
        const date = new Date(element.dateTime);
        const style = element.dataset.local;

        // Removed first: what is written below is a change of the page too.
        element.removeAttribute('data-local');

        if (!Number.isNaN(date.getTime())) {
            element.textContent = formatTime(date, style, document.documentElement.lang || undefined);
        }
    }
}

export function initLocalTime() {
    show(document);

    // Panels that are fetched again (updates, live search) bring new times.
    new MutationObserver(() => show(document)).observe(document.body, { childList: true, subtree: true });
}

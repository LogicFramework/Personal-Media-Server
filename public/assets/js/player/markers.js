// The intro and credits the server found by comparing the episodes of a season: while the position
// is inside one, the player offers to skip to its end.

/** Seconds before the end of a stretch from which skipping is no longer offered. */
const TAIL_MS = 2000;

/**
 * The stretch the position is in, or null.
 *
 * @param {{intro: ?{start_ms: number, end_ms: number}, credits: ?{start_ms: number, end_ms: number}}|undefined} markers
 * @param {number} positionMs
 * @returns {{kind: 'intro'|'credits', endMs: number}|null}
 */
export function activeMarker(markers, positionMs) {
    for (const kind of ['intro', 'credits']) {
        const stretch = markers?.[kind];

        if (stretch && positionMs >= stretch.start_ms && positionMs < stretch.end_ms - TAIL_MS) {
            return { kind, endMs: stretch.end_ms };
        }
    }

    return null;
}

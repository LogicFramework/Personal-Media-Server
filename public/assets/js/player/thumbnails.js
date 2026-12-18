// The small frames shown above the seek bar while someone looks for a place: the server makes
// them in sheets, and this says which part of which sheet shows a position.

/**
 * The frame that shows a position, or null when the file has none.
 *
 * @param {{urls: string[], interval_ms: number, width: number, height: number, columns: number, rows: number, count: number}|null|undefined} thumbnails
 * @param {number} positionMs in the time of the file
 * @returns {{url: string, x: number, y: number, width: number, height: number, sheetWidth: number, sheetHeight: number}|null}
 *          x and y: where the frame starts in its sheet, in pixels
 */
export function thumbnailAt(thumbnails, positionMs) {
    const t = thumbnails;

    if (!t || !Array.isArray(t.urls) || t.urls.length === 0 || !(t.interval_ms > 0) || !(t.count > 0)
        || !(t.width > 0) || !(t.height > 0) || !(t.columns > 0) || !(t.rows > 0) || !Number.isFinite(positionMs)) {
        return null;
    }

    const index = Math.min(t.count - 1, Math.max(0, Math.floor(positionMs / t.interval_ms)));
    const perSheet = t.columns * t.rows;
    const sheet = Math.floor(index / perSheet);
    const inSheet = index % perSheet;

    if (sheet >= t.urls.length) {
        return null;
    }

    return {
        url: t.urls[sheet],
        x: (inSheet % t.columns) * t.width,
        y: Math.floor(inSheet / t.columns) * t.height,
        width: t.width,
        height: t.height,
        sheetWidth: t.columns * t.width,
        sheetHeight: t.rows * t.height,
    };
}

/**
 * Where along the seek bar a pointer is, from 0 to 1.
 *
 * @param {number} clientX
 * @param {{left: number, width: number}} rect of the seek bar
 * @param {boolean} [rtl] whether the bar runs from right to left
 * @returns {number}
 */
export function pointerFraction(clientX, rect, rtl = false) {
    if (!(rect.width > 0)) {
        return 0;
    }

    const fraction = Math.min(1, Math.max(0, (clientX - rect.left) / rect.width));

    return rtl ? 1 - fraction : fraction;
}

/**
 * Where the preview stands over the bar: centred on the place, but never past either end.
 *
 * @param {number} fraction from pointerFraction()
 * @param {number} barWidth in pixels
 * @param {number} previewWidth in pixels
 * @returns {number} its left edge, in pixels from the left of the bar
 */
export function previewLeft(fraction, barWidth, previewWidth) {
    const centre = fraction * barWidth;

    return Math.round(Math.min(Math.max(0, barWidth - previewWidth), Math.max(0, centre - previewWidth / 2)));
}

// Times and track names as the viewer reads them.

export function clock(milliseconds) {
    const total = Math.max(0, Math.floor(milliseconds / 1000));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor(total / 60) % 60;
    const seconds = String(total % 60).padStart(2, '0');

    return hours ? `${hours}:${String(minutes).padStart(2, '0')}:${seconds}` : `${minutes}:${seconds}`;
}

function languageName(code, locale) {
    if (!code) {
        return null;
    }

    try {
        return new Intl.DisplayNames([locale], { type: 'language' }).of(code);
    } catch {
        // Not a well-formed tag: show it as stored.
        return code;
    }
}

const name = (track, index, strings, locale) =>
    languageName(track.language, locale) ?? strings.track.replace('{value}', String(index + 1));

export function audioLabel(track, index, strings, locale) {
    const layouts = { 1: strings.mono, 2: strings.stereo, 6: '5.1', 8: '7.1' };
    const channels = track.channels ? layouts[track.channels] ?? strings.channels.replace('{value}', track.channels) : null;

    return [name(track, index, strings, locale), track.label, track.codec.toUpperCase(), channels]
        .filter(Boolean)
        .join(' · ');
}

// Stored formats are FFprobe codec names or file types.
const FORMATS = {
    subrip: 'SRT',
    webvtt: 'VTT',
    mov_text: 'TX3G',
    hdmv_pgs_subtitle: 'PGS',
    dvd_subtitle: 'VobSub',
    dvb_subtitle: 'DVB',
};

export function subtitleLabel(track, index, strings, locale) {
    return [
        name(track, index, strings, locale),
        track.forced ? strings.forced : null,
        track.sdh ? strings.sdh : null,
        FORMATS[track.format] ?? track.format.toUpperCase(),
        track.burn_in ? strings.burnIn : null,
        track.url === null && !track.burn_in ? strings.unavailable : null,
    ].filter(Boolean).join(' · ');
}

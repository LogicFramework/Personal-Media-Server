// What this browser says it can play, as the `capabilities` object of
// POST /api/v1/playback (docs/API.md). The server decides the mode.

const CONTAINERS = {
    mp4: ['video/mp4'],
    webm: ['video/webm'],
    mkv: ['video/x-matroska', 'video/matroska'],
    mov: ['video/quicktime'],
};

const AUDIO = {
    aac: ['audio/mp4; codecs="mp4a.40.2"'],
    mp3: ['audio/mpeg'],
    opus: ['audio/webm; codecs="opus"', 'audio/mp4; codecs="opus"'],
    vorbis: ['audio/webm; codecs="vorbis"'],
    flac: ['audio/flac', 'audio/mp4; codecs="flac"'],
    ac3: ['audio/mp4; codecs="ac-3"'],
    eac3: ['audio/mp4; codecs="ec-3"'],
};

// Per codec and profile, highest level first: only the first supported one is declared.
const LEVELLED_VIDEO = {
    'h264:high': [
        ['5.2', 'avc1.640034'], ['5.1', 'avc1.640033'], ['4.2', 'avc1.64002A'],
        ['4.1', 'avc1.640029'], ['3.1', 'avc1.64001F'],
    ],
    'hevc:main': [['6.1', 'hvc1.1.6.L183.B0'], ['5.1', 'hvc1.1.6.L153.B0'], ['4.1', 'hvc1.1.6.L123.B0']],
    'hevc:main10': [['6.1', 'hvc1.2.4.L183.B0'], ['5.1', 'hvc1.2.4.L153.B0'], ['4.1', 'hvc1.2.4.L123.B0']],
};

// Declared without a level: FFprobe often reports none for these.
const VIDEO = {
    vp8: ['video/webm; codecs="vp8"'],
    'vp9:profile0': ['video/webm; codecs="vp09.00.51.08"', 'video/mp4; codecs="vp09.00.51.08"'],
    'vp9:profile2': ['video/webm; codecs="vp09.02.51.10"', 'video/mp4; codecs="vp09.02.51.10"'],
    'av1:main': ['video/mp4; codecs="av01.0.13M.08"', 'video/webm; codecs="av01.0.13M.08"'],
};

export function hasMediaSource() {
    return 'MediaSource' in window || 'ManagedMediaSource' in window;
}

/**
 * @param {HTMLVideoElement} video
 * @param {boolean} compatible After a failed attempt: ask for a converted stream
 *   with the most widely playable audio.
 */
export function detectCapabilities(video, compatible = false) {
    const plays = (types) => types.some((type) => video.canPlayType(type) !== '');
    const names = (table) => Object.keys(table).filter((name) => plays(table[name]));
    const levelled = Object.entries(LEVELLED_VIDEO).flatMap(([name, levels]) => {
        const best = levels.find(([, codec]) => plays([`video/mp4; codecs="${codec}"`]));

        return best ? [`${name}:${best[0]}`] : [];
    });

    return {
        containers: compatible ? [] : names(CONTAINERS),
        video: [...levelled, ...names(VIDEO)],
        audio: compatible ? ['aac'] : names(AUDIO),
        hdr: window.matchMedia('(dynamic-range: high)').matches,
        // Browsers generally cannot switch tracks in a progressive file (docs/STREAMING.md §6).
        audio_track_switching: false,
        native_hls: plays(['application/vnd.apple.mpegurl']),
    };
}

// What a television is told about a cast session (docs/STREAMING.md §9). No DOM
// and no Cast globals: the chrome.cast namespace is passed in.

const HLS_TYPE = 'application/x-mpegurl';
const CONTINUE_KEY = 'pms_cast_continue';

/** The Cast device has its own idea of "this server": every address it gets is complete. */
export const absoluteUrl = (base, url) => new URL(url, base).href;

/** Seconds of media a playlist lists so far, and whether it is complete. */
export function playlist(text) {
    let seconds = 0;

    for (const match of text.matchAll(/^#EXTINF:([\d.]+)/gm)) {
        seconds += Number(match[1]) || 0;
    }

    return { seconds, complete: /^#EXT-X-ENDLIST\s*$/m.test(text) };
}

/** A stream that starts part way through needs its cues moved: the server does it. */
export const subtitleUrl = (url, offsetMs) => (offsetMs > 0 ? `${url}?offset_ms=${offsetMs}` : url);

const SESSION_ID = /^[A-Za-z0-9-]+$/;
const STREAM_URL = /^\/stream\/[A-Za-z0-9_-]+\/(file|hls\/[A-Za-z0-9_-]+\.m3u8)$/;
const SUBTITLE_URL = /^\/stream\/[A-Za-z0-9_-]+\/subtitles\/\d+\.vtt$/;

const matches = (pattern, value) => typeof value === 'string' && pattern.test(value);

/**
 * Whether what a television says it plays is something describeSession could have
 * made. Any sender can put media there, and its values end up in addresses this
 * page calls with the viewer's sign-in.
 */
export function isSessionMedia(media) {
    return media?.version === 1
        && matches(SESSION_ID, media.sessionId)
        && matches(STREAM_URL, media.url)
        && matches(/^https?:\/\/[^/]/, media.base) && URL.canParse(media.base)
        && [media.fileId, media.offsetMs, media.durationMs].every(Number.isFinite)
        && Array.isArray(media.audio)
        && Array.isArray(media.subtitles)
        && media.subtitles.every((track) => track?.url === null || matches(SUBTITLE_URL, track?.url));
}

/**
 * A new session of the API as the sender keeps it. It travels with the media on
 * the television, so that another page of this server can take over.
 */
export function describeSession(session, { fileId, subtitleId = null }) {
    // One without a URL can only be drawn into the picture (burn_in).
    const subtitles = session.subtitles.filter((track) => track.url !== null || track.burn_in).map(
        ({ id, url, language, forced, sdh, format, burn_in: burnIn }) => ({ id, url, language, forced, sdh, format, burn_in: Boolean(burnIn) }),
    );

    return {
        version: 1,
        fileId,
        sessionId: session.id,
        url: session.url,
        contentType: session.content_type,
        mode: session.mode,
        offsetMs: 0,
        durationMs: session.duration_ms ?? 0,
        audio: session.audio_tracks.map(
            ({ index, codec, channels, language, label }) => ({ index, codec, channels, language, label }),
        ),
        audioIndex: session.audio_tracks.find((track) => track.selected)?.index ?? null,
        subtitles,
        subtitleId: subtitles.some((track) => track.id === subtitleId) ? subtitleId : null,
        base: session.cast.base_url,
        title: session.cast.title,
        subtitle: session.cast.subtitle,
        imageUrl: session.cast.image_url,
    };
}

/**
 * The chrome.cast.media.LoadRequest for a session, from a position in the file.
 *
 * @param {object} chromeCast the chrome.cast namespace
 * @param {object} media see describeSession
 * @param {number} positionMs in the time of the file
 * @param {(track: object, index: number) => string} trackName
 */
export function loadRequest(chromeCast, media, positionMs, trackName) {
    const cast = chromeCast.media;
    const streaming = media.mode !== 'direct';
    const url = absoluteUrl(media.base, media.url);
    const info = new cast.MediaInfo(url, streaming ? HLS_TYPE : media.contentType);

    info.streamType = cast.StreamType.BUFFERED;

    if (streaming) {
        // Without these the receiver takes the segments for MPEG-TS.
        info.hlsSegmentFormat = cast.HlsSegmentFormat.FMP4;
        info.hlsVideoSegmentFormat = cast.HlsVideoSegmentFormat.FMP4;
    } else if (media.durationMs) {
        info.duration = media.durationMs / 1000;
    }

    const metadata = new cast.GenericMediaMetadata();
    metadata.title = media.title;

    if (media.subtitle) {
        metadata.subtitle = media.subtitle;
    }

    if (media.imageUrl) {
        metadata.images = [new chromeCast.Image(media.imageUrl)];
    }

    info.metadata = metadata;
    // A picture subtitle is already in the video: the television gets no track for it.
    const side = media.subtitles.filter((subtitle) => subtitle.url !== null);
    info.tracks = side.map((subtitle) => {
        const index = media.subtitles.indexOf(subtitle);
        const track = new cast.Track(subtitle.id, cast.TrackType.TEXT);
        track.trackContentId = absoluteUrl(media.base, subtitleUrl(subtitle.url, media.offsetMs));
        track.trackContentType = 'text/vtt';
        track.subtype = cast.TextTrackType.SUBTITLES;
        track.name = trackName(subtitle, index);
        track.language = subtitle.language || 'und';

        return track;
    });
    info.customData = { pms: media };

    const request = new cast.LoadRequest(info);
    request.autoplay = true;
    request.currentTime = Math.max(0, (positionMs - media.offsetMs) / 1000);
    request.activeTrackIds = side.some((subtitle) => subtitle.id === media.subtitleId) ? [media.subtitleId] : [];

    return request;
}

/** Asks the page of another file to put it on the television too: the viewer moved on while casting. */
export function continueOnTv(storage, fileId) {
    storage?.setItem(CONTINUE_KEY, String(fileId));
}

/** Whether that was asked of this page; asked only once. */
export function takeContinue(storage, fileId) {
    const wanted = storage?.getItem(CONTINUE_KEY) ?? null;

    if (wanted !== null) {
        storage.removeItem(CONTINUE_KEY);
    }

    return wanted === String(fileId);
}

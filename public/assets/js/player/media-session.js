// The system's media controls (lock screen, headset keys, picture-in-picture).
// The position is given in the time of the file: a stream's own clock starts
// wherever the stream did.

const SKIP_S = 10;

/**
 * @param {{title: string, artwork: ?string}} about
 * @param {{play: Function, pause: Function, skip: (seconds: number) => void,
 *          seek: (milliseconds: number) => void, previous: ?Function, next: ?Function}} actions
 */
export function initMediaSession(
    { title, artwork },
    actions,
    session = globalThis.navigator?.mediaSession,
    Metadata = globalThis.MediaMetadata,
) {
    if (!session || !Metadata) {
        return { update() {} };
    }

    session.metadata = new Metadata({ title, artwork: artwork ? [{ src: artwork }] : [] });

    const handlers = {
        play: actions.play,
        pause: actions.pause,
        seekbackward: ({ seekOffset } = {}) => actions.skip(-(seekOffset || SKIP_S)),
        seekforward: ({ seekOffset } = {}) => actions.skip(seekOffset || SKIP_S),
        seekto: ({ seekTime }) => actions.seek(seekTime * 1000),
        previoustrack: actions.previous,
        nexttrack: actions.next,
    };

    for (const [name, handler] of Object.entries(handlers)) {
        try {
            // Null takes the button away.
            session.setActionHandler(name, handler ?? null);
        } catch {
            // This browser does not know the action.
        }
    }

    return {
        update({ playing, positionMs, durationMs, rate }) {
            session.playbackState = playing ? 'playing' : 'paused';

            if (durationMs > 0) {
                try {
                    session.setPositionState?.({
                        duration: durationMs / 1000,
                        position: Math.min(Math.max(0, positionMs), durationMs) / 1000,
                        playbackRate: rate || 1,
                    });
                } catch {
                    // A value the browser refuses only costs the progress bar.
                }
            }
        },
    };
}

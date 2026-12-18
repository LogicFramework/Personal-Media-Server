// Night mode for sound: quiet dialogue comes up and loud moments come down, so that a film can be
// followed at a low volume. It happens in the browser, between the video and the speakers (Web
// Audio); nothing is converted on the server, and a television that casts plays its own sound.

/**
 * The compressor, the make-up gain and the limiter after it.
 *
 * Values: everything louder than -30 dBFS is pressed at 6 to 1, so a stretch 24 dB above that
 * comes out 4 dB above it. The attack is 5 ms, quick enough to catch a gunshot before it is heard
 * at full strength; the release of 250 ms lets speech rise again between words without pumping.
 * The make-up gain brings half of what the compressor took off back to everything, which is what
 * lifts the dialogue. The limiter at -1 dBFS catches what the quick attack still lets through,
 * so that the gain never makes the output clip.
 *
 * @returns {{compressor: {threshold: number, knee: number, ratio: number, attack: number, release: number},
 *            gain: number, limiter: {threshold: number, knee: number, ratio: number, attack: number, release: number}}}
 */
export function nightSettings() {
    const compressor = { threshold: -30, knee: 12, ratio: 6, attack: 0.005, release: 0.25 };
    // What the compressor takes off a full-scale signal, in dB, and half of it given back.
    const reduction = -compressor.threshold * (1 - 1 / compressor.ratio);
    const gainDb = reduction / 2;

    return {
        compressor,
        gain: Math.round(10 ** (gainDb / 20) * 1000) / 1000,
        limiter: { threshold: -1, knee: 0, ratio: 20, attack: 0.001, release: 0.1 },
    };
}

/**
 * Whether night mode can work in this browser for this playback. Safari plays HLS itself, and its
 * Web Audio then hears silence from such a stream; there the switch is not offered.
 *
 * @param {{audioContext: boolean, nativeHls: boolean, hls: boolean, casting: boolean}} env
 * @returns {boolean}
 */
export function nightSupported({ audioContext, nativeHls, hls, casting }) {
    return audioContext && !casting && !(hls && nativeHls);
}

/** Routes a video element's sound through the night chain, or straight on. */
export class NightMode {
    #video;
    #context = null;
    #source = null;
    #chain = null;
    #enabled = false;

    constructor(video) {
        this.#video = video;
    }

    get enabled() {
        return this.#enabled;
    }

    /**
     * Turns it on or off. The graph is built the first time it is turned on, which must happen in a
     * click or a key press: browsers keep an audio context silent until a person did something, and
     * a video routed through a silent context would play without sound.
     */
    set(enabled) {
        this.#enabled = enabled;

        if (!enabled && !this.#context) {
            return;
        }

        this.#ensure();
        this.#context.resume?.();
        this.#source.disconnect();
        this.#source.connect(enabled ? this.#chain.input : this.#context.destination);
    }

    /** Builds the graph within a user gesture, when the person wanted night mode before. */
    prepare() {
        if (this.#enabled && !this.#context) {
            this.set(true);
        }
    }

    #ensure() {
        if (this.#context) {
            return;
        }

        const Context = window.AudioContext ?? window.webkitAudioContext;
        const context = new Context();
        const settings = nightSettings();
        const compressor = context.createDynamicsCompressor();
        const gain = context.createGain();
        const limiter = context.createDynamicsCompressor();

        for (const [node, values] of [[compressor, settings.compressor], [limiter, settings.limiter]]) {
            for (const [name, value] of Object.entries(values)) {
                node[name].value = value;
            }
        }

        gain.gain.value = settings.gain;
        compressor.connect(gain);
        gain.connect(limiter);
        limiter.connect(context.destination);

        this.#context = context;
        this.#source = context.createMediaElementSource(this.#video);
        this.#chain = { input: compressor };
    }
}

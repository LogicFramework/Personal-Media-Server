/**
 * Slider of featured titles on Home: moves on by itself every 8 seconds.
 *
 * It holds still while the mouse is over it, while something in it has the focus, after the
 * pause button, and for people who asked their system for less motion. Bootstrap's own cycle
 * already skips a hidden tab. Arrows, dots and swipes keep working and restart the wait.
 */
const INTERVAL = 8000;

export function initSlider() {
    const element = document.querySelector('[data-pms-slider]');

    if (!element || !window.bootstrap || element.querySelectorAll('.carousel-item').length < 2) {
        return;
    }

    const carousel = window.bootstrap.Carousel.getOrCreateInstance(element, {
        interval: INTERVAL,
        ride: false,
        pause: false,
    });
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    const toggle = element.querySelector('[data-slider-toggle]');
    const state = { hovered: false, focused: false, stopped: reduced.matches };

    if (toggle) {
        toggle.hidden = false;
    }

    const update = () => {
        if (state.hovered || state.focused || state.stopped) {
            carousel.pause();
        } else {
            carousel.cycle();
        }

        if (toggle) {
            toggle.setAttribute('aria-pressed', String(state.stopped));
            toggle.setAttribute('aria-label', state.stopped ? toggle.dataset.labelPlay : toggle.dataset.labelPause);
            toggle.querySelector('use')?.setAttribute('href', `/assets/icons.svg#${state.stopped ? 'play' : 'pause'}`);
        }
    };

    element.addEventListener('pointerenter', (event) => {
        if (event.pointerType === 'mouse') {
            state.hovered = true;
            update();
        }
    });
    element.addEventListener('pointerleave', (event) => {
        if (event.pointerType === 'mouse') {
            state.hovered = false;
            update();
        }
    });
    // Only a keyboard focus holds it: a click on an arrow or a dot should not stop it for good.
    element.addEventListener('focusin', (event) => {
        if (event.target.matches(':focus-visible')) {
            state.focused = true;
            update();
        }
    });
    element.addEventListener('focusout', (event) => {
        if (state.focused && !element.contains(event.relatedTarget)) {
            state.focused = false;
            update();
        }
    });
    toggle?.addEventListener('click', () => {
        state.stopped = !state.stopped;
        update();
    });
    reduced.addEventListener('change', () => {
        state.stopped = reduced.matches;
        update();
    });

    update();
}

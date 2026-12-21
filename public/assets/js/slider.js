/**
 * Slider of featured titles on Home: one title fades into the next every 8 seconds.
 *
 * The wait is the bar that fills under the picture (a CSS animation, `--pms-slide-time`); when it
 * is full the next title comes. It holds where it is while the mouse is over the slider, while a
 * key has put the focus in it and in a hidden tab. After the stop button, and for people who asked
 * their system for less motion, it does not move by itself at all. The names under the picture,
 * the arrows, the arrow keys and a swipe keep working and start the wait again.
 */
const SWIPE = 40;

export function initSlider() {
    const element = document.querySelector('[data-pms-slider]');
    const slides = element ? [...element.querySelectorAll('[data-slide]')] : [];
    const tabs = element ? [...element.querySelectorAll('[data-slide-to]')] : [];

    if (slides.length < 2 || tabs.length !== slides.length) {
        return;
    }

    const stage = element.querySelector('[data-slides]');
    const toggle = element.querySelector('[data-slider-toggle]');
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    const state = { hovered: false, focused: false, hidden: document.hidden, stopped: reduced.matches };
    let current = Math.max(0, slides.findIndex((slide) => slide.classList.contains('is-active')));

    const update = () => {
        element.classList.toggle('is-held', state.hovered || state.focused || state.hidden);
        element.classList.toggle('is-stopped', state.stopped);
        // Read out a change the person asked for, not one that came by itself.
        stage.setAttribute('aria-live', state.stopped || state.focused ? 'polite' : 'off');

        if (toggle) {
            toggle.setAttribute('aria-pressed', String(state.stopped));
            toggle.setAttribute('aria-label', state.stopped ? toggle.dataset.labelPlay : toggle.dataset.labelPause);
            toggle.querySelector('use')?.setAttribute('href', `/assets/icons.svg#${state.stopped ? 'play' : 'pause'}`);
        }
    };

    const show = (index) => {
        const next = (index + slides.length) % slides.length;

        if (next === current) {
            return;
        }

        const hadFocus = slides[current].contains(document.activeElement);

        slides.forEach((slide, at) => {
            slide.classList.toggle('is-active', at === next);
            slide.inert = at !== next;
        });
        tabs.forEach((tab, at) => {
            tab.classList.toggle('is-active', at === next);

            if (at === next) {
                tab.setAttribute('aria-current', 'true');
            } else {
                tab.removeAttribute('aria-current');
            }
        });
        current = next;

        // The slide that had the focus can no longer hold it.
        if (hadFocus) {
            slides[next].querySelector('a, button')?.focus();
        }
    };

    element.querySelectorAll('[hidden]').forEach((control) => {
        control.hidden = false;
    });

    tabs.forEach((tab, at) => tab.addEventListener('click', () => show(at)));
    element.querySelectorAll('[data-slider-step]').forEach((arrow) => {
        arrow.addEventListener('click', () => show(current + Number(arrow.dataset.sliderStep)));
    });

    // The bar of the title on show is full: the next one.
    element.addEventListener('animationend', (event) => {
        if (event.animationName === 'pms-slide-progress') {
            show(current + 1);
        }
    });

    element.addEventListener('keydown', (event) => {
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
            return;
        }

        const forward = (event.key === 'ArrowRight') !== (getComputedStyle(element).direction === 'rtl');

        event.preventDefault();
        show(current + (forward ? 1 : -1));
    });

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
    // Only a keyboard focus holds it: a click on an arrow or a name should not hold it for good.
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

    // A swipe across the picture; an up or down move stays a scroll of the page.
    let start = null;

    stage.addEventListener('pointerdown', (event) => {
        start = event.pointerType === 'mouse' ? null : { x: event.clientX, y: event.clientY };
    });
    stage.addEventListener('pointerup', (event) => {
        if (start === null) {
            return;
        }

        const dx = event.clientX - start.x;
        const dy = event.clientY - start.y;

        start = null;

        if (Math.abs(dx) >= SWIPE && Math.abs(dx) > Math.abs(dy)) {
            show(current + ((dx < 0) !== (getComputedStyle(element).direction === 'rtl') ? 1 : -1));
        }
    });
    stage.addEventListener('pointercancel', () => {
        start = null;
    });

    toggle?.addEventListener('click', () => {
        state.stopped = !state.stopped;
        update();
    });
    reduced.addEventListener('change', () => {
        state.stopped = reduced.matches;
        update();
    });
    document.addEventListener('visibilitychange', () => {
        state.hidden = document.hidden;
        update();
    });

    update();
}

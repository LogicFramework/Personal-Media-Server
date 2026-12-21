/**
 * The slider of featured titles on Home: one title fades into the next every 8 seconds.
 *
 * Home loads this file itself, with the time it last changed in its address, so a browser never
 * runs an older copy against a newer page (app.js and the modules it imports have fixed
 * addresses; an older slider.js kept in a browser left the bar full and the slider still).
 *
 * The wait is the bar that fills under the stage (a CSS animation, `--pms-hs-time`); when it is
 * full the next title comes. It holds where it is while the mouse is over the slider, while a key
 * has put the focus in it and in a hidden tab. After the stop button, and for people who asked
 * their system for less motion, it does not move by itself at all. The names under the stage, the
 * arrows, the arrow keys (Home and End for the first and the last) and a swipe keep working and
 * start the wait again.
 *
 * It also tells each picture its own shape (--ar), so the fade over a picture is the picture's
 * size, whatever its proportions.
 */
const SWIPE = 40;

function initSlider() {
    let element = document.querySelector('[data-pms-slider]');

    if (!element || element.dataset.sliderReady === 'true') {
        return;
    }

    // An older slider.js, kept by the browser and started by an older app.js, has already shown
    // the bar: a copy of the slider without its listeners takes the place of the one it drives.
    if (element.querySelector('[data-slider-bar]')?.hidden === false) {
        const fresh = element.cloneNode(true);

        element.replaceWith(fresh);
        element = fresh;
    }

    element.dataset.sliderReady = 'true';

    element.querySelectorAll('.pms-hs-img').forEach((image) => {
        const measure = () => {
            if (image.naturalWidth > 0 && image.naturalHeight > 0) {
                image.parentElement.style.setProperty('--ar', (image.naturalWidth / image.naturalHeight).toFixed(4));
            }
        };

        if (image.complete) {
            measure();
        } else {
            image.addEventListener('load', measure, { once: true });
        }
    });

    const slides = [...element.querySelectorAll('[data-slide]')];
    const tabs = [...element.querySelectorAll('[data-slide-to]')];
    const bar = element.querySelector('[data-slider-bar]');

    if (slides.length < 2 || tabs.length !== slides.length || !bar) {
        return;
    }

    const stage = element.querySelector('[data-slides]');
    const toggle = element.querySelector('[data-slider-toggle]');
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    const backwards = () => getComputedStyle(element).direction === 'rtl';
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

        // From now on a slide may move its parts in; the first paint of the page stays still.
        element.classList.add('is-moved');
        slides.forEach((slide, at) => {
            slide.classList.toggle('is-active', at === next);
            slide.inert = at !== next;
        });
        tabs.forEach((tab, at) => {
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

    bar.hidden = false;
    tabs.forEach((tab, at) => tab.addEventListener('click', () => show(at)));
    element.querySelectorAll('[data-slider-step]').forEach((arrow) => {
        arrow.addEventListener('click', () => show(current + Number(arrow.dataset.sliderStep)));
    });

    // The bar of the title on show is full: the next one.
    element.addEventListener('animationend', (event) => {
        if (event.animationName === 'pms-hs-progress') {
            show(current + 1);
        }
    });

    element.addEventListener('keydown', (event) => {
        if (event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }

        if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            show(current + ((event.key === 'ArrowRight') !== backwards() ? 1 : -1));
        } else if (event.key === 'Home' || event.key === 'End') {
            event.preventDefault();
            show(event.key === 'Home' ? 0 : slides.length - 1);
        }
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

    // A swipe across the stage; an up or down move stays a scroll of the page.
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
            show(current + ((dx < 0) !== backwards() ? 1 : -1));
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

initSlider();

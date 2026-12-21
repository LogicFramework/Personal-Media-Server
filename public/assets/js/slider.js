/**
 * The slider at the top of Home: one way of moving between slides, whatever a slide looks like.
 *
 * It moves by the arrows and the numbers under the stage, by the arrow keys (Home and End for the
 * first and the last) and by a swipe. It does not move by itself for now: the slides are five
 * designs to be compared, each to be looked at for as long as it takes.
 *
 * It also tells each picture its own shape (--ar), so the box a design draws around a picture is
 * the picture's, whatever its proportions.
 */
const SWIPE = 40;

export function initSlider() {
    const element = document.querySelector('[data-pms-slider]');

    if (!element) {
        return;
    }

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
    const dots = [...element.querySelectorAll('[data-slide-to]')];
    const bar = element.querySelector('[data-slider-bar]');

    if (slides.length < 2 || dots.length !== slides.length || !bar) {
        return;
    }

    const stage = element.querySelector('[data-slides]');
    const name = element.querySelector('[data-slider-name]');
    const backwards = () => getComputedStyle(element).direction === 'rtl';
    let current = Math.max(0, slides.findIndex((slide) => slide.classList.contains('is-active')));

    const show = (index) => {
        const next = (index + slides.length) % slides.length;

        if (next === current) {
            return;
        }

        const hadFocus = slides[current].contains(document.activeElement);

        // From now on a design may move its parts in; the first paint of the page stays still.
        element.classList.add('is-moved');
        slides.forEach((slide, at) => {
            slide.classList.toggle('is-active', at === next);
            slide.inert = at !== next;
        });
        dots.forEach((dot, at) => {
            if (at === next) {
                dot.setAttribute('aria-current', 'true');
            } else {
                dot.removeAttribute('aria-current');
            }
        });

        if (name) {
            name.textContent = slides[next].dataset.name ?? '';
        }

        current = next;

        // The slide that had the focus can no longer hold it.
        if (hadFocus) {
            slides[next].querySelector('a, button')?.focus();
        }
    };

    bar.hidden = false;
    dots.forEach((dot, at) => dot.addEventListener('click', () => show(at)));
    element.querySelectorAll('[data-slider-step]').forEach((arrow) => {
        arrow.addEventListener('click', () => show(current + Number(arrow.dataset.sliderStep)));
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
}

// On-screen digits for touch screens and directional navigation.
// The form works without this module: the input accepts typed digits.
export function initPinPads() {
    for (const pad of document.querySelectorAll('[data-pin-pad]')) {
        const input = document.getElementById(pad.dataset.pinPad);

        if (!input) {
            continue;
        }

        pad.hidden = false;
        pad.addEventListener('click', (event) => {
            const key = event.target.closest('button')?.dataset.key;

            if (key === undefined) {
                return;
            }

            if (key === 'back') {
                input.value = input.value.slice(0, -1);
            } else if (input.value.length < input.maxLength) {
                input.value += key;
            }
        });
    }
}

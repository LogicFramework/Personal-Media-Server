// reCAPTCHA v3: scores the visit when a sign-in form is sent. Nothing is shown to the person; the
// token goes to the server in the same field v2 uses, and the server checks it with Google.
(() => {
    const holder = document.querySelector('[data-recaptcha-v3]');
    const form = holder ? holder.closest('form') : null;

    if (!holder || !form) {
        return;
    }

    const siteKey = holder.dataset.sitekey;
    const action = holder.dataset.action || 'login';
    let ready = false;

    form.addEventListener('submit', (event) => {
        if (ready || typeof grecaptcha === 'undefined') {
            return;
        }

        event.preventDefault();
        const submitter = event.submitter;

        grecaptcha.ready(() => {
            grecaptcha.execute(siteKey, { action }).then((token) => {
                let field = form.querySelector('input[name="g-recaptcha-response"]');

                if (!field) {
                    field = document.createElement('input');
                    field.type = 'hidden';
                    field.name = 'g-recaptcha-response';
                    form.appendChild(field);
                }

                field.value = token;
                ready = true;
                form.requestSubmit(submitter || undefined);
            });
        });
    });
})();

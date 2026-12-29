// The setup link of the installer carries the code after the #, which browsers never send to the
// server. This puts it into the field and takes it out of the address bar.

/**
 * @param {string} hash location.hash
 * @returns {string|null} the code as typed, or null when the fragment is not a setup code
 */
export function codeFromFragment(hash) {
    const match = /^#code=((?:[0-9a-f]{4}-?){3}[0-9a-f]{4})$/i.exec(hash);

    return match === null ? null : match[1];
}

if (typeof document !== 'undefined') {
    const code = codeFromFragment(window.location.hash);
    const field = document.getElementById('code');

    if (code !== null && field !== null) {
        field.value = code;
        window.history.replaceState(null, '', window.location.pathname);
        document.getElementById('username')?.focus();
    }
}

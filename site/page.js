// "Copy link" appears only where the browser can copy.
const copy = document.getElementById('copy-link');

if (copy && navigator.clipboard) {
    copy.hidden = false;
    copy.addEventListener('click', async () => {
        await navigator.clipboard.writeText('https://personal-media.com/');
        copy.textContent = 'Link copied';
    });
}

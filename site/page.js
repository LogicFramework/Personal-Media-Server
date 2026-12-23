// "Copy link" appears only where the browser can copy.
const copy = document.getElementById('copy-link');

if (copy && navigator.clipboard) {
    copy.hidden = false;
    copy.addEventListener('click', async () => {
        await navigator.clipboard.writeText('https://personal-media.com/');
        copy.textContent = 'Link copied';
    });
}

// Google Analytics with Consent Mode: no cookies until the visitor accepts.
window.dataLayer = window.dataLayer || [];
function gtag() {
    window.dataLayer.push(arguments);
}

const KEY = 'analytics-consent';
const read = () => {
    try {
        return localStorage.getItem(KEY);
    } catch {
        return null;
    }
};

gtag('consent', 'default', {
    ad_storage: 'denied',
    ad_user_data: 'denied',
    ad_personalization: 'denied',
    analytics_storage: read() === 'granted' ? 'granted' : 'denied',
});
gtag('js', new Date());
gtag('config', 'G-7P33F9QDSY');

const banner = document.getElementById('consent');
const choose = (value) => {
    gtag('consent', 'update', { analytics_storage: value });
    try {
        localStorage.setItem(KEY, value);
    } catch {
        // Without storage the question comes back on the next visit.
    }
    banner.hidden = true;
};

banner.hidden = read() !== null;
document.getElementById('consent-yes').addEventListener('click', () => choose('granted'));
document.getElementById('consent-no').addEventListener('click', () => choose('denied'));
document.getElementById('consent-change').addEventListener('click', () => {
    banner.hidden = false;
});

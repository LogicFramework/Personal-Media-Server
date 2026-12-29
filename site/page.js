// "Copy link" appears only where the browser can copy.
const copy = document.getElementById('copy-link');

if (copy && navigator.clipboard) {
    copy.hidden = false;
    copy.addEventListener('click', async () => {
        await navigator.clipboard.writeText('https://personal-media.com/');
        copy.textContent = 'Link copied';
    });
}

// Google Analytics, only for visitors who accept: until then its script is not
// even requested, so nothing reaches Google.
const GA_ID = 'G-7P33F9QDSY';
const KEY = 'analytics-consent';
const banner = document.getElementById('consent');

window.dataLayer = window.dataLayer || [];
function gtag() {
    window.dataLayer.push(arguments);
}

const read = () => {
    try {
        return localStorage.getItem(KEY);
    } catch {
        return null;
    }
};

let loaded = false;
const load = () => {
    if (loaded) {
        return;
    }
    loaded = true;
    const tag = document.createElement('script');
    tag.async = true;
    tag.src = `https://www.googletagmanager.com/gtag/js?id=${GA_ID}`;
    document.head.append(tag);
    gtag('js', new Date());
    gtag('config', GA_ID);
};

const consent = (analytics) => ({
    ad_storage: 'denied',
    ad_user_data: 'denied',
    ad_personalization: 'denied',
    analytics_storage: analytics,
});

const choose = (value) => {
    try {
        localStorage.setItem(KEY, value);
    } catch {
        // Without storage the question comes back on the next visit.
    }
    gtag('consent', 'update', consent(value));
    if (value === 'granted') {
        load();
    }
    banner.hidden = true;
};

if (banner) {
    const stored = read();
    gtag('consent', 'default', consent(stored === 'granted' ? 'granted' : 'denied'));
    if (stored === 'granted') {
        load();
    }
    banner.hidden = stored !== null;
    document.getElementById('consent-yes').addEventListener('click', () => choose('granted'));
    document.getElementById('consent-no').addEventListener('click', () => choose('denied'));
    document.getElementById('consent-change').addEventListener('click', () => {
        banner.hidden = false;
    });
}

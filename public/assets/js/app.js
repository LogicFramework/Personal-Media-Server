import { initThemeToggle } from './theme.js';
import { initPinPads } from './pin-pad.js';
import { initLiveSearch } from './live-search.js';
import { initRemote } from './remote.js';
import { initActivity } from './activity.js';
import { initFinders } from './subtitle-finder.js';
import { initCopy } from './copy.js';
import { initInvitationForm } from './invitation-form.js';
import { initServers } from './servers.js';
import { initTv } from './tv.js';
import { initNotifications } from './notifications.js';
import { initUpdatePanel } from './update-panel.js';
import { initPersonLoading } from './person-loading.js';
import { initLocalTime } from './local-time.js';

initThemeToggle();
initPinPads();
initLiveSearch();
initRemote();
initActivity();
initFinders();
initCopy();
initInvitationForm();
initServers();
initTv();
initNotifications();
initUpdatePanel();
initPersonLoading();
initLocalTime();

// "Select all" of a list in selection mode; the results may be replaced by the live search.
document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-select-all]');

    if (button) {
        const boxes = [...button.form.querySelectorAll('input[name="ids[]"]')];
        const all = boxes.every((box) => box.checked);
        boxes.forEach((box) => { box.checked = !all; });
    }
});

// The phone as a remote, on its own page.
if (document.querySelector('[data-phone-remote]')) {
    import('./phone-remote.js').then(({ initPhoneRemote }) => initPhoneRemote());
}

// Only the player page needs the player.
if (document.querySelector('[data-player]')) {
    import('./player/player.js').then(({ initPlayer }) => initPlayer());
}

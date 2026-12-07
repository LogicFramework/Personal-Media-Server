import { initThemeToggle } from './theme.js';
import { initPinPads } from './pin-pad.js';
import { initLiveSearch } from './live-search.js';
import { initRemote } from './remote.js';
import { initActivity } from './activity.js';
import { initFinders } from './subtitle-finder.js';

initThemeToggle();
initPinPads();
initLiveSearch();
initRemote();
initActivity();
initFinders();

// Only the player page needs the player.
if (document.querySelector('[data-player]')) {
    import('./player/player.js').then(({ initPlayer }) => initPlayer());
}

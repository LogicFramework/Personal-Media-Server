import { initThemeToggle } from './theme.js';
import { initPinPads } from './pin-pad.js';
import { initLiveSearch } from './live-search.js';
import { initRemote } from './remote.js';
import { initActivity } from './activity.js';

initThemeToggle();
initPinPads();
initLiveSearch();
initRemote();
initActivity();

// Only the player page needs the player.
if (document.querySelector('[data-player]')) {
    import('./player/player.js').then(({ initPlayer }) => initPlayer());
}

<?php
/**
 * The notifications of the header bell: under the bell ($compact) and on /notifications.
 * Variables: $entries (Activity's feed, each with `at` in the server's time zone), $unread, $compact.
 */
$compact ??= false;
?>
<div class="pms-notes" data-notification-list data-unread="<?= (int) $unread ?>"
     data-bell-label="<?= esc($unread > 0 ? lang('App.nav.notificationsUnread', [$unread]) : lang('App.nav.notifications'), 'attr') ?>">
    <div class="d-flex align-items-center gap-2 <?= $compact ? 'px-3 pt-2 pb-1' : 'mb-2' ?>">
        <?php if ($compact): ?>
            <h2 class="h6 m-0 me-auto"><?= esc(lang('Browse.notifications.title')) ?></h2>
        <?php else: ?>
            <p class="small text-body-secondary m-0 me-auto"><?= esc(lang('Browse.notifications.window', [\Modules\Activity\Services\Notifications::WINDOW_DAYS])) ?></p>
        <?php endif ?>
        <?php if ($unread > 0): ?>
            <form method="post" action="/notifications/read" data-notification-read>
                <?= csrf_field() ?>
                <input type="hidden" name="all" value="1">
                <button type="submit" class="btn btn-sm btn-quiet"><?= esc(lang('Browse.notifications.markAll')) ?></button>
            </form>
        <?php endif ?>
    </div>
    <?php if ($entries === []): ?>
        <p class="<?= $compact ? 'px-3 py-2' : 'pms-panel text-center' ?> m-0 small text-body-secondary"><?= esc(lang('Browse.notifications.empty', [\Modules\Activity\Services\Notifications::WINDOW_DAYS])) ?></p>
    <?php else: ?>
        <ul class="list-unstyled m-0">
            <?php foreach ($entries as $entry): ?>
                <?php
                $title = $entry['title'];

                if ($entry['kind'] === 'update') {
                    $version = (string) $entry['version'];
                    $version = preg_match('/\A[0-9a-f]{40}\z/', $version) === 1 ? substr($version, 0, 7) : $version;
                    $label   = lang('Browse.notifications.update');
                    $main    = lang('Browse.notifications.updateText', [$version]);
                    $detail  = '';
                    $href    = '/admin/update';
                } elseif ($entry['kind'] === 'movie') {
                    $label  = lang('Browse.notifications.movie');
                    $main   = $title['name'] . ($title['year'] !== null ? ' (' . $title['year'] . ')' : '');
                    $detail = '';
                    $href   = '/titles/' . $title['id'];
                } else {
                    $count  = count($entry['episodes']);
                    $codes  = array_map(
                        static fn (array $e): string => trim(lang('Browse.code', [(int) $e['season_number'], (int) $e['episode_number']]) . ($count === 1 ? ' ' . $e['name'] : '')),
                        array_slice($entry['episodes'], 0, 5),
                    );
                    $label  = lang('Browse.notifications.episodes', [$count]);
                    $main   = $title['name'];
                    $detail = implode(', ', $codes) . ($count > 5 ? ' …' : '');
                    $href   = '/titles/' . ($count === 1 ? $entry['episodes'][0]['id'] : $title['id']);
                }
                ?>
                <li class="pms-note<?= $entry['read'] ? '' : ' is-unread' ?>" data-notification data-ids="<?= esc(implode(',', $entry['ids']), 'attr') ?>">
                    <a class="pms-note-link" href="<?= esc($href) ?>" data-notification-link>
                        <span class="pms-note-dot" aria-hidden="true"></span>
                        <span class="min-w-0">
                            <span class="d-block small text-body-secondary">
                                <?php if (! $entry['read']): ?><span class="visually-hidden"><?= esc(lang('Browse.notifications.unreadMark')) ?></span><?php endif ?>
                                <?= esc($label) ?> · <time datetime="<?= esc($entry['created_at'], 'attr') ?>"><?= esc($entry['at']->toLocalizedString('d MMM, HH:mm')) ?></time>
                            </span>
                            <span class="d-block text-break fw-semibold" dir="auto"><?= esc($main) ?></span>
                            <?php if ($detail !== ''): ?>
                                <span class="d-block small text-break" dir="auto"><?= esc($detail) ?></span>
                            <?php endif ?>
                        </span>
                    </a>
                    <?php if (! $entry['read']): ?>
                        <form method="post" action="/notifications/read" class="flex-shrink-0" data-notification-read>
                            <?= csrf_field() ?>
                            <?php foreach ($entry['ids'] as $id): ?>
                                <input type="hidden" name="ids[]" value="<?= (int) $id ?>">
                            <?php endforeach ?>
                            <button type="submit" class="btn btn-sm btn-quiet"
                                    aria-label="<?= esc(lang('Browse.notifications.markOne', [$main]), 'attr') ?>"
                                    title="<?= esc(lang('Browse.notifications.markRead'), 'attr') ?>"><?= icon('check') ?></button>
                        </form>
                    <?php endif ?>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
    <?php if ($compact): ?>
        <a class="d-block px-3 py-2 small border-top" href="/notifications"><?= esc(lang('Browse.notifications.openAll')) ?></a>
    <?php endif ?>
</div>

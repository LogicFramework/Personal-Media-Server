<?php
/**
 * What the server does now. Rendered on the Jobs page and again by
 * /admin/jobs/status?panel=1 while the page is open.
 *
 * @var array $activity
 */
$tags = ['ok' => '', 'warning' => 'pms-tag-warning', 'failed' => 'pms-tag-warning', 'skipped' => ''];
?>
<section class="pms-panel mb-3" aria-labelledby="activity-now">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <h2 class="h5 mb-0 me-auto" id="activity-now"><?= esc(lang('Admin.activity.now')) ?></h2>
        <span class="pms-tag <?= $activity['state'] === 'attention' ? 'pms-tag-warning' : '' ?>" role="status"><?= esc($activity['summary']) ?></span>
    </div>

    <ul class="list-inline small mb-3">
        <?php foreach ($activity['processes'] as $process): ?>
            <li class="list-inline-item me-3">
                <span class="pms-tag <?= $tags[$process['status']] ?? '' ?>"><?= esc($process['name']) ?></span>
                <span class="text-body-secondary"><?= esc($process['detail']) ?></span>
            </li>
        <?php endforeach ?>
    </ul>

    <h3 class="h6"><?= esc(lang('Admin.activity.running')) ?></h3>
    <?php if ($activity['running'] === []): ?>
        <p class="text-body-secondary small"><?= esc(lang('Admin.activity.nothingRunning')) ?></p>
    <?php endif ?>
    <?php foreach ($activity['running'] as $job): ?>
        <div class="mb-2">
            <div class="d-flex flex-wrap gap-2 align-items-baseline">
                <strong class="me-auto text-break" dir="auto"><?= esc($job['label']) ?></strong>
                <span class="small text-body-secondary">
                    <?= esc(lang('Admin.activity.runningFor', [$job['runningFor']])) ?>
                    · <?= esc(lang('Admin.activity.lastSign', [$job['lastSign']])) ?>
                </span>
            </div>
            <?php if ($job['doing'] !== ''): ?>
                <p class="small mb-1"><?= esc($job['doing']) ?></p>
            <?php endif ?>
            <progress class="pms-progress w-100" max="100" value="<?= $job['progress'] ?>"
                      aria-label="<?= esc($job['label'], 'attr') ?>"><?= $job['progress'] ?>%</progress>
            <span class="small"><?= $job['progress'] ?>%</span>
            <?php if ($job['quiet']): ?>
                <p class="small mb-0 mt-1"><?= esc(lang($job['stalled'] ? 'Admin.activity.stalled' : 'Admin.activity.quiet')) ?></p>
            <?php endif ?>
        </div>
    <?php endforeach ?>

    <h3 class="h6 mt-3"><?= esc(lang('Admin.activity.waiting', [(string) $activity['waiting']])) ?></h3>
    <?php if ($activity['waitingBy'] === []): ?>
        <p class="text-body-secondary small"><?= esc(lang('Admin.activity.nothingWaiting')) ?></p>
    <?php else: ?>
        <ul class="small mb-0">
            <?php foreach ($activity['waitingBy'] as $group): ?>
                <li><span dir="auto"><?= esc($group['label']) ?></span> <span class="text-body-secondary">× <?= $group['count'] ?></span></li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
</section>

<section class="pms-panel mb-3" aria-labelledby="activity-libraries">
    <h2 class="h5" id="activity-libraries"><?= esc(lang('Admin.activity.libraries')) ?></h2>
    <?php if ($activity['libraries'] === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('Admin.activity.noLibraries')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col"><?= esc(lang('Admin.activity.library')) ?></th>
                        <th scope="col" class="text-end"><?= esc(lang('Admin.activity.files')) ?></th>
                        <th scope="col" class="text-end"><?= esc(lang('Admin.activity.read')) ?></th>
                        <th scope="col" class="text-end"><?= esc(lang('Admin.activity.matched')) ?></th>
                        <th scope="col" class="text-end"><?= esc(lang('Admin.activity.review')) ?></th>
                        <th scope="col" class="text-end"><?= esc(lang('Admin.activity.errors')) ?></th>
                        <th scope="col" class="text-end"><?= esc(lang('Admin.activity.missing')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($activity['libraries'] as $library): ?>
                        <tr>
                            <th scope="row"><a href="/libraries/<?= $library['id'] ?>" dir="auto"><?= esc($library['name']) ?></a></th>
                            <td class="text-end"><?= $library['files'] ?></td>
                            <td class="text-end"><?= $library['read'] ?></td>
                            <td class="text-end"><?= $library['matched'] ?></td>
                            <td class="text-end"><?= $library['review'] ?></td>
                            <td class="text-end"><?= $library['errors'] ?></td>
                            <td class="text-end"><?= $library['missing'] ?></td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
        <p class="small text-body-secondary mt-2 mb-0"><?= esc(lang('Admin.activity.libraryHelp')) ?></p>
    <?php endif ?>
</section>

<section class="pms-panel mb-3" aria-labelledby="activity-recent">
    <h2 class="h5" id="activity-recent"><?= esc(lang('Admin.activity.recent')) ?></h2>
    <?php if ($activity['recent'] === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('Admin.activity.nothingRecent')) ?></p>
    <?php endif ?>
    <ul class="list-group list-group-flush">
        <?php foreach ($activity['recent'] as $job): ?>
            <li class="list-group-item px-0 py-1">
                <div class="d-flex flex-wrap gap-2 align-items-baseline">
                    <span class="me-auto text-break" dir="auto"><?= esc($job['label']) ?></span>
                    <span class="small text-body-secondary">
                        <?= esc(lang('Admin.activity.ago', [$job['ago']])) ?>
                        <?php if ($job['took'] !== ''): ?>· <?= esc(lang('Admin.activity.took', [$job['took']])) ?><?php endif ?>
                    </span>
                    <span class="pms-tag <?= $job['status'] === 'failed' ? 'pms-tag-warning' : '' ?>"><?= esc(lang('Admin.jobs.statuses.' . $job['status'])) ?></span>
                </div>
                <?php if ($job['error'] !== ''): ?>
                    <span class="small text-break d-block" dir="auto"><?= esc($job['error']) ?></span>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
</section>

<?php /** Featured title. Variables: $item. */ ?>
<section class="pms-hero pms-art pms-art-<?= $item->art ?>" aria-labelledby="featured">
    <div class="pms-hero-text align-self-start">
        <h1 id="featured" dir="auto"><?= esc($item->name) ?></h1>
        <p class="mb-3"><?= esc((string) $item->year) ?> · <?= esc($item->percent > 0 ? lang('Preview.timeLeft', [$item->minutesLeft()]) : lang('Preview.minutes', [$item->minutes])) ?></p>
        <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-primary" data-cast="<?= esc($item->name, 'attr') ?>" data-art="<?= $item->art ?>">
                <?= icon('cast') ?><?= esc(lang($item->percent > 0 ? 'Preview.resumeOnTv' : 'Preview.playOnTv')) ?>
            </button>
            <a class="btn btn-quiet" href="/preview/titles/<?= esc($item->slug, 'attr') ?>"><?= esc(lang('Preview.details')) ?></a>
        </div>
    </div>
</section>

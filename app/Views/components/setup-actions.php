<?php /** The next step for someone who can fill an empty server. */ ?>
<?php
$user    = auth()->user();
$isAdmin = $user->inGroup('admin');
?>
<?php if (service('libraryAccess')->canCreate(new \Modules\Library\Services\Actor((int) $user->id, $user->inGroup('admin')))): ?>
    <p class="d-flex flex-wrap justify-content-center gap-2 mt-3 mb-0">
        <a class="btn btn-primary" href="/libraries/new"><?= esc(lang('Library.web.create')) ?></a>
        <?php if ($isAdmin): ?>
            <a class="btn btn-quiet" href="/admin/setup"><?= esc(lang('Admin.setup.open')) ?></a>
        <?php endif ?>
    </p>
<?php endif ?>

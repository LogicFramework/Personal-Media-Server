<!doctype html>
<html lang="<?= esc(service('request')->getLocale(), 'attr') ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= esc(lang('App.name')) ?></title>
</head>
<body>
    <main>
        <h1><?= esc(lang('App.name')) ?></h1>
        <p><?= esc(lang('App.tagline')) ?></p>
    </main>
</body>
</html>

<?php

/*
 * Run by MediaRootsTest in a PHP of its own, restricted by open_basedir:
 * every warning ends the script, as it would end a request.
 * Arguments: the allowed media root and a directory outside the restriction.
 */

declare(strict_types=1);

use Modules\Library\Support\MediaRoots;

$library = dirname(__DIR__, 2);

foreach (['MediaRoots', 'OpenBasedir', 'ResolvedFolder', 'RootProblem'] as $class) {
    require_once $library . '/Support/' . $class . '.php';
}

set_error_handler(static function (int $severity, string $message): bool {
    if ((error_reporting() & $severity) !== 0) {
        throw new ErrorException($message, 0, $severity);
    }

    return false;
});

[, $allowed, $outside] = $argv;
$roots = new MediaRoots("main:{$allowed},blocked:{$outside},gone:{$outside}/gone");

echo json_encode([
    'blockedFolder' => $roots->resolveFolder('blocked', '') === null,
    'blocked'       => $roots->rootProblem('blocked')?->value,
    'gone'          => $roots->rootProblem('gone')?->value,
    'allowed'       => $roots->rootProblem('main'),
    'link'          => $roots->resolveFolder('main', 'outside') === null,
], JSON_THROW_ON_ERROR);

<?php

declare(strict_types=1);

namespace Modules\Access\Controllers;

use App\Controllers\BaseController;

/**
 * The list of servers this browser knows (shortcuts kept in the browser, never on a server). The
 * page only hands the script the name of this server and the texts; nothing is stored here.
 */
class ServersController extends BaseController
{
    private const STRINGS = [
        'current', 'switch', 'rename', 'remove', 'save', 'cancel', 'nameLabel', 'removeTitle', 'removeBody', 'removeConfirm',
        'openToSignOut', 'empty', 'added', 'renamed', 'removed', 'switching', 'storageOff', 'localOnly',
        'errName', 'errUrl', 'errCredentials', 'errPath', 'errQuery', 'errFragment', 'errScheme', 'errInsecure', 'errDuplicate',
        'plainHttp', 'currentIsRemoveBlocked',
    ];

    public function show(): string
    {
        $strings = [];

        foreach (self::STRINGS as $key) {
            $strings[$key] = lang('AccessAdmin.servers.js.' . $key);
        }

        return view('Modules\Access\Views\servers', [
            'title'      => lang('AccessAdmin.servers.title'),
            'serverName' => service('instanceInfo')->serverName(),
            'strings'    => $strings,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

/**
 * An adapter written and reviewed by a developer for one source's official API,
 * chosen by name by the administrator. The source's API terms apply. None is
 * built in; a module adds one by registering it in `AdapterRegistry`.
 */
interface OfficialApiAdapter extends SourceAdapter
{
    /** The name an administrator selects, for example `example-api`. */
    public function name(): string;
}

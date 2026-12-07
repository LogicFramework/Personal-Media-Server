<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

/**
 * One model service (EXTERNAL-SOURCES §8): reduced input and a JSON schema in, JSON
 * and token usage out. Whatever a service gives back is only data; the module
 * validates it itself whether or not the service supports structured output.
 */
interface AiProvider
{
    /**
     * @throws AiException
     */
    public function complete(AiRequest $request): AiResponse;
}

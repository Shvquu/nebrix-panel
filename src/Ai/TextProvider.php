<?php

declare(strict_types=1);

namespace Nebrix\Ai;

/**
 * A remote service that drafts texts (currently the OpenAI API). Bound in
 * config/container.php.
 */
interface TextProvider
{
    /** Short provider name stored in the usage log, e.g. "openai". */
    public function name(): string;

    /** Whether the credentials are configured. */
    public function configured(): bool;

    /**
     * @throws AiException with a generic message (provider details are only logged)
     */
    public function generate(TextRequest $request): TextResult;
}

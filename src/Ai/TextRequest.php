<?php

declare(strict_types=1);

namespace Nebrix\Ai;

/**
 * One generation request to a text provider: system instructions, the
 * user input and the JSON schema the answer must follow.
 */
final class TextRequest
{
    /**
     * @param array<string, mixed> $schema JSON schema of the answer (root object)
     */
    public function __construct(
        public readonly string $model,
        public readonly string $instructions,
        public readonly string $input,
        public readonly int $maxOutputTokens,
        public readonly string $schemaName,
        public readonly array $schema,
        public readonly ?string $reasoningEffort = null,
    ) {
    }
}

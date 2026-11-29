<?php

declare(strict_types=1);

namespace Nebrix\Ai;

/**
 * Answer of a text provider. Status: completed, incomplete (with the
 * reason, e.g. max_output_tokens or content_filter) or refused.
 */
final class TextResult
{
    public const COMPLETED = 'completed';
    public const INCOMPLETE = 'incomplete';
    public const REFUSED = 'refused';

    public function __construct(
        public readonly string $status,
        public readonly string $text,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly ?string $incompleteReason = null,
        public readonly ?string $requestId = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace Nebrix\Ai;

/**
 * A text could not be generated. The message is a generic, staff-facing
 * English text (translated by the controller, placeholders written as :name);
 * it never contains the API key, the prompt or a provider error message.
 */
final class AiException extends \RuntimeException
{
    /** reason => HTTP status of the JSON endpoint */
    private const STATUS = [
        'disabled' => 404,
        'invalid_input' => 422,
        'rate_limited' => 429,
        'budget' => 429,
        'refused' => 422,
        'incomplete' => 422,
        'invalid_output' => 502,
        'quota' => 503,
        'auth' => 503,
        'model' => 503,
        'bad_request' => 502,
        'unavailable' => 503,
    ];

    /**
     * @param array<string, string|int> $params placeholders of the message
     * @param bool $notProcessed the provider certainly did not process the request (it was never
     *        sent, or every attempt was rejected with an error answer): its token reservation is
     *        released. False (the default) when it may have been processed and billed, e.g. after
     *        a timeout while waiting for the answer – the reservation then keeps counting.
     */
    public function __construct(
        string $message,
        public readonly string $reason,
        public readonly array $params = [],
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        public readonly ?string $requestId = null,
        public readonly bool $notProcessed = false,
    ) {
        parent::__construct($message);
    }

    public function httpStatus(): int
    {
        return self::STATUS[$this->reason] ?? 502;
    }
}

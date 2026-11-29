<?php

declare(strict_types=1);

namespace Nebrix\Ai;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Nebrix\Settings\SettingsRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * OpenAI Responses API (POST https://api.openai.com/v1/responses) over the
 * shared HTTP client. Tested against a mock only.
 *
 * - Fixed host (no configurable URL), no redirects, timeouts; the API key is
 *   an encrypted setting sent only as Bearer token and never logged.
 *   Optional OpenAI-Organization / OpenAI-Project headers from the settings.
 * - "store": false – OpenAI is asked not to keep the response for later
 *   retrieval. Structured Outputs (text.format json_schema, strict).
 * - Up to 2 retries for 429 (not for quota/billing errors) and 5xx answers
 *   and for connection errors that happened before the request was sent
 *   (DNS, TCP connect, TLS handshake), with backoff (Retry-After, capped)
 *   and a deadline. Never after a timeout while waiting for the answer or
 *   another error after sending: OpenAI has then probably processed and
 *   billed the request, so it is not sent again and its token reservation
 *   keeps counting (AiException::$notProcessed false).
 * - Errors are logged with status, type, code and param only – never the
 *   key, the prompt or the provider's error message.
 */
class OpenAiProvider implements TextProvider
{
    public const API_URL = 'https://api.openai.com/v1/responses';

    private const MAX_RETRIES = 2;
    private const TIMEOUT = 60;
    private const CONNECT_TIMEOUT = 10;
    /** No further retry once this many seconds have passed. */
    private const DEADLINE = 80;
    private const MAX_RETRY_AFTER = 8;

    /** Error codes of 429 answers where waiting does not help (billing, quota, spend limits). */
    private const QUOTA_CODES = ['insufficient_quota', 'credit_balance_exhausted', 'organization_spend_limit_exceeded', 'project_spend_limit_exceeded', 'organization_usage_limit_exceeded', 'billing_hard_limit_reached'];

    private bool $pause = true;

    /** @var list<int> seconds waited before each retry (for tests and diagnostics) */
    private array $waits = [];

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly ClientInterface $http,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function name(): string
    {
        return 'openai';
    }

    public function configured(): bool
    {
        return $this->settings->string('ai.api_key') !== '';
    }

    /** Tests: retry without actually waiting. */
    public function withoutPause(): void
    {
        $this->pause = false;
    }

    /**
     * @return list<int>
     */
    public function waits(): array
    {
        return $this->waits;
    }

    public function generate(TextRequest $request): TextResult
    {
        $apiKey = $this->settings->string('ai.api_key');
        if ($apiKey === '') {
            throw new AiException('AI texts are not set up yet: the API key is missing.', 'disabled');
        }

        $body = [
            'model' => $request->model,
            'instructions' => $request->instructions,
            'input' => $request->input,
            'max_output_tokens' => $request->maxOutputTokens,
            'store' => false,
            'text' => ['format' => ['type' => 'json_schema', 'name' => $request->schemaName, 'schema' => $request->schema, 'strict' => true]],
        ];
        if ($request->reasoningEffort !== null) {
            $body['reasoning'] = ['effort' => $request->reasoningEffort];
        }

        $headers = [
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'User-Agent' => 'NebrixPanel/2.0',
            'X-Client-Request-Id' => bin2hex(random_bytes(16)),
        ];
        foreach (['OpenAI-Organization' => 'ai.organization', 'OpenAI-Project' => 'ai.project'] as $header => $key) {
            $value = trim($this->settings->string($key));
            if ($value !== '' && preg_match('/^[A-Za-z0-9_-]{1,80}$/', $value) === 1) {
                $headers[$header] = $value;
            }
        }

        $started = microtime(true);
        // Whether one of the attempts may have been processed (and billed) by OpenAI.
        $maybeProcessed = false;
        for ($attempt = 0; ; $attempt++) {
            $retryAfter = null;
            try {
                $response = $this->http->request('POST', self::API_URL, [
                    'headers' => $headers,
                    'json' => $body,
                    'timeout' => self::TIMEOUT,
                    'connect_timeout' => self::CONNECT_TIMEOUT,
                    'allow_redirects' => false,
                    'http_errors' => false,
                ]);
            } catch (GuzzleException $exception) {
                $notSent = self::notSent($exception);
                $this->logger->warning('AI texts: OpenAI API not reachable', ['error' => $exception::class, 'errno' => self::curlErrno($exception), 'sent' => !$notSent, 'attempt' => $attempt + 1]);
                // Only a request that never left this server is sent again: after a timeout while
                // waiting for the answer OpenAI has probably processed (and billed) it.
                if ($notSent && $this->retry($attempt, $started, null)) {
                    continue;
                }

                throw new AiException('The AI service is not reachable right now. Please try again later.', 'unavailable', [], 0, 0, null, $notSent && !$maybeProcessed);
            }

            $status = $response->getStatusCode();
            if ($status === 200) {
                return $this->parse($response);
            }
            // Error answers (4xx) are rejections without processing; anything else may have been processed.
            $maybeProcessed = $maybeProcessed || $status < 400 || $status >= 500;

            $error = $this->error($response);
            $requestId = $this->requestId($response);
            $this->logger->warning('AI texts: OpenAI API error', ['status' => $status, 'type' => $error['type'], 'code' => $error['code'], 'param' => $error['param'], 'attempt' => $attempt + 1, 'request_id' => $requestId]);

            if ($status === 429 && (in_array($error['code'], self::QUOTA_CODES, true) || $error['type'] === 'insufficient_quota')) {
                throw new AiException('The OpenAI account has no credit left or reached its spending limit. Please inform an administrator.', 'quota', [], 0, 0, $requestId, !$maybeProcessed);
            }
            if ($status === 429 || $status >= 500) {
                $header = $response->getHeaderLine('Retry-After');
                $retryAfter = ctype_digit($header) ? (int) $header : null;
                if ($this->retry($attempt, $started, $retryAfter)) {
                    continue;
                }

                throw new AiException('The AI service is busy or not available right now. Please try again in a few minutes.', 'unavailable', [], 0, 0, $requestId, !$maybeProcessed);
            }
            if ($status === 401 || $status === 403) {
                throw new AiException('The AI service rejected the API key or this server. Please ask an administrator to check the AI settings.', 'auth', [], 0, 0, $requestId, !$maybeProcessed);
            }
            if ($status === 404 || $error['code'] === 'model_not_found') {
                throw new AiException('The configured model is not available for this API key. Please ask an administrator to check the model in the AI settings.', 'model', [], 0, 0, $requestId, !$maybeProcessed);
            }

            throw new AiException('The AI service could not process the request. Please try again or change your input.', 'bad_request', [], 0, 0, $requestId, !$maybeProcessed);
        }
    }

    /**
     * Whether a transport error certainly happened before the request was
     * sent: resolving the host or proxy, the TCP connect or the TLS
     * handshake failed (cURL errors 5, 6, 7, 35, or a timeout while
     * resolving or connecting), and cURL counted no bytes sent. A read
     * timeout ("Operation timed out … bytes received"), an empty or broken
     * answer and errors without these details count as sent.
     */
    private static function notSent(GuzzleException $exception): bool
    {
        if (!$exception instanceof ConnectException) {
            return false;
        }
        $context = $exception->getHandlerContext();
        foreach (['request_size', 'size_upload'] as $key) {
            if (!is_numeric($context[$key] ?? 0) || (float) ($context[$key] ?? 0) > 0) {
                return false;
            }
        }

        return match (self::curlErrno($exception)) {
            5, 6, 7, 35 => true, // could not resolve proxy / host, could not connect, TLS handshake failed
            28 => preg_match('/^cURL error 28: (?:Connection timed out|Resolving timed out|Failed to connect to)\b/i', $exception->getMessage()) === 1,
            default => false,
        };
    }

    /** The cURL error number of a transport error (0 = unknown). */
    private static function curlErrno(GuzzleException $exception): int
    {
        $context = $exception instanceof ConnectException || $exception instanceof RequestException ? $exception->getHandlerContext() : [];
        if (is_int($context['errno'] ?? null)) {
            return $context['errno'];
        }

        return preg_match('/^cURL error (\d{1,4}):/', $exception->getMessage(), $match) === 1 ? (int) $match[1] : 0;
    }

    /** Whether another attempt is made (waits before it). */
    private function retry(int $attempt, float $started, ?int $retryAfter): bool
    {
        $delay = $retryAfter !== null ? max(1, min(self::MAX_RETRY_AFTER, $retryAfter)) : 2 ** $attempt;
        if ($attempt >= self::MAX_RETRIES || microtime(true) - $started + $delay > self::DEADLINE) {
            return false;
        }
        $this->waits[] = $delay;
        if ($this->pause) {
            usleep($delay * 1_000_000);
        }

        return true;
    }

    private function parse(ResponseInterface $response): TextResult
    {
        $requestId = $this->requestId($response);
        $json = json_decode((string) $response->getBody(), true);
        if (!is_array($json)) {
            $this->logger->warning('AI texts: OpenAI API returned no JSON', ['request_id' => $requestId]);

            throw new AiException('The AI service returned an unexpected answer. Please try again.', 'invalid_output', [], 0, 0, $requestId);
        }

        $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];
        $input = is_int($usage['input_tokens'] ?? null) ? max(0, $usage['input_tokens']) : 0;
        $output = is_int($usage['output_tokens'] ?? null) ? max(0, $usage['output_tokens']) : 0;
        $status = is_string($json['status'] ?? null) ? $json['status'] : 'completed';

        $text = '';
        $refusal = '';
        foreach (is_array($json['output'] ?? null) ? $json['output'] : [] as $item) {
            if (!is_array($item) || ($item['type'] ?? null) !== 'message' || !is_array($item['content'] ?? null)) {
                continue; // reasoning items and tool calls carry no answer text
            }
            foreach ($item['content'] as $part) {
                if (!is_array($part)) {
                    continue;
                }
                if (($part['type'] ?? null) === 'output_text' && is_string($part['text'] ?? null)) {
                    $text .= $part['text'];
                } elseif (($part['type'] ?? null) === 'refusal' && is_string($part['refusal'] ?? null)) {
                    $refusal .= $part['refusal'];
                }
            }
        }

        if ($status === 'failed' || !in_array($status, ['completed', 'incomplete'], true)) {
            $error = is_array($json['error'] ?? null) ? $json['error'] : [];
            $this->logger->warning('AI texts: OpenAI response not completed', ['status' => mb_substr($status, 0, 20), 'code' => is_string($error['code'] ?? null) ? mb_substr($error['code'], 0, 60) : null, 'request_id' => $requestId]);

            throw new AiException('The AI service could not finish the text. Please try again.', 'unavailable', [], $input, $output, $requestId);
        }
        if ($refusal !== '' && trim($text) === '') {
            return new TextResult(TextResult::REFUSED, '', $input, $output, null, $requestId);
        }
        if ($status === 'incomplete') {
            $details = is_array($json['incomplete_details'] ?? null) ? $json['incomplete_details'] : [];
            $reason = is_string($details['reason'] ?? null) ? mb_substr($details['reason'], 0, 40) : 'unknown';

            return new TextResult(TextResult::INCOMPLETE, $text, $input, $output, $reason, $requestId);
        }

        return new TextResult(TextResult::COMPLETED, $text, $input, $output, null, $requestId);
    }

    /**
     * @return array{type: ?string, code: ?string, param: ?string}
     */
    private function error(ResponseInterface $response): array
    {
        $json = json_decode((string) $response->getBody(), true);
        $error = is_array($json) && is_array($json['error'] ?? null) ? $json['error'] : [];
        $field = static fn (string $key): ?string => is_string($error[$key] ?? null) && preg_match('/^[A-Za-z0-9_.\[\]-]{1,80}$/', $error[$key]) === 1 ? $error[$key] : null;

        return ['type' => $field('type'), 'code' => $field('code'), 'param' => $field('param')];
    }

    private function requestId(ResponseInterface $response): ?string
    {
        $id = $response->getHeaderLine('x-request-id');

        return preg_match('/^[A-Za-z0-9_-]{1,100}$/', $id) === 1 ? $id : null;
    }
}

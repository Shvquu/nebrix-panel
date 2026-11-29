<?php

declare(strict_types=1);

namespace Nebrix\Controller\Shell;

use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Security\RateLimiter;
use Nebrix\Shell\CommandSearch;
use Nebrix\View\Translator;

/**
 * JSON endpoints of the command palette (Ctrl+K). GET only, at least two
 * characters, rate-limited per user; every group is scoped on the server
 * (see CommandSearch).
 */
final class SearchController extends Controller
{
    /** Searches per user and minute (the palette debounces typing). */
    public const PER_MINUTE = 60;

    public function __construct(
        private readonly CommandSearch $search,
        private readonly RateLimiter $limiter,
        private readonly Translator $translator,
    ) {
    }

    /** GET /search?q=… (customer area); ?pick=servers lists services for the "Restart server" command. */
    public function customer(Request $request): Response
    {
        $user = $this->user($request);
        if (($limited = $this->limited($user->id)) !== null) {
            return $limited;
        }
        $query = $this->queryText($request);
        if ($request->query('pick') === 'servers') {
            return $this->json(['query' => $query, 'groups' => [[
                'key' => 'servers',
                'label' => $this->translator->translate('Choose a server'),
                'items' => $this->search->serversForCustomer($user, $query),
            ]]]);
        }

        return $this->json(['query' => $query, 'groups' => $this->search->forCustomer($user, $query)]);
    }

    /** GET /admin/search?q=… – only the groups the staff member may see. */
    public function admin(Request $request): Response
    {
        $user = $this->user($request);
        if (($limited = $this->limited($user->id)) !== null) {
            return $limited;
        }
        $query = $this->queryText($request);

        return $this->json(['query' => $query, 'groups' => $this->search->forStaff($user, $query)]);
    }

    private function queryText(Request $request): string
    {
        $query = $request->query('q', '');

        return is_string($query) ? mb_substr(trim($query), 0, CommandSearch::MAX_LENGTH) : '';
    }

    private function limited(int $userId): ?Response
    {
        if ($this->limiter->attempt('shell-search:' . $userId, self::PER_MINUTE, 60)) {
            return null;
        }
        $response = $this->json(['error' => $this->translator->translate('Too many searches. Please wait a moment.'), 'groups' => []], 429);
        $response->setHeader('Retry-After', (string) max(1, $this->limiter->availableIn('shell-search:' . $userId)));

        return $response;
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = 200): Response
    {
        $response = Response::json($data, $status);
        $response->setHeader('Cache-Control', 'no-store, private');

        return $response;
    }
}

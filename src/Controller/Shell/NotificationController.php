<?php

declare(strict_types=1);

namespace Nebrix\Controller\Shell;

use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Shell\InAppNotifications;

/**
 * Notification center (bell) of the customer area (/notifications) and the
 * administration (/admin/notifications). Every lookup is scoped to the
 * signed-in user and the area; changes are POST requests (CSRF token).
 */
final class NotificationController extends Controller
{
    private const PER_PAGE = 30;

    public function __construct(private readonly InAppNotifications $notifications)
    {
    }

    // ------------------------------------------------------------ customer area

    public function customerIndex(Request $request): Response
    {
        return $this->listPage($request, InAppNotifications::CUSTOMER);
    }

    public function customerFeed(Request $request): Response
    {
        return $this->feed($request, InAppNotifications::CUSTOMER);
    }

    public function customerRead(Request $request, int $id): Response
    {
        return $this->read($request, InAppNotifications::CUSTOMER, $id);
    }

    public function customerOpen(Request $request, int $id): Response
    {
        return $this->open($request, InAppNotifications::CUSTOMER, $id);
    }

    public function customerReadAll(Request $request): Response
    {
        return $this->readAll($request, InAppNotifications::CUSTOMER);
    }

    // ----------------------------------------------------------- administration

    public function adminIndex(Request $request): Response
    {
        return $this->listPage($request, InAppNotifications::STAFF);
    }

    public function adminFeed(Request $request): Response
    {
        return $this->feed($request, InAppNotifications::STAFF);
    }

    public function adminRead(Request $request, int $id): Response
    {
        return $this->read($request, InAppNotifications::STAFF, $id);
    }

    public function adminOpen(Request $request, int $id): Response
    {
        return $this->open($request, InAppNotifications::STAFF, $id);
    }

    public function adminReadAll(Request $request): Response
    {
        return $this->readAll($request, InAppNotifications::STAFF);
    }

    // ------------------------------------------------------------------ shared

    private function listPage(Request $request, string $audience): Response
    {
        $user = $this->user($request);
        $page = $this->page($request);
        $result = $this->notifications->paginate($user->id, $audience, $page, self::PER_PAGE);

        return $this->render($request, 'shell/notifications.twig', [
            'layout' => $audience === InAppNotifications::STAFF ? 'layouts/admin.twig' : 'layouts/customer.twig',
            'base' => self::base($audience),
            'items' => array_map(fn (array $item): array => $item + ['ago' => $this->notifications->ago($item['created_at'])], $result['items']),
            'unread' => $this->notifications->unreadCount($user->id, $audience),
            'page' => $page,
            'total' => $result['total'],
            'per_page' => self::PER_PAGE,
            'audience' => $audience,
        ]);
    }

    /** JSON for the dropdown of the bell: plain text only. */
    private function feed(Request $request, string $audience): Response
    {
        $user = $this->user($request);
        $items = array_map(fn (array $item): array => [
            'id' => $item['id'],
            'title' => $item['title'],
            'icon' => $item['icon'],
            'href' => $item['href'],
            'read' => $item['read'],
            'time' => $this->notifications->ago($item['created_at']),
        ], $this->notifications->latest($user->id, $audience, 8));

        return $this->json(['unread' => $this->notifications->unreadCount($user->id, $audience), 'items' => $items]);
    }

    private function read(Request $request, string $audience, int $id): Response
    {
        $user = $this->user($request);
        if (!$this->notifications->markRead($user->id, $audience, $id)) {
            throw HttpException::notFound();
        }
        if ($request->expectsJson()) {
            return $this->json(['unread' => $this->notifications->unreadCount($user->id, $audience)]);
        }

        return $this->redirect(self::base($audience));
    }

    /** Marks the notification as read and leads to its target (form button on the list page). */
    private function open(Request $request, string $audience, int $id): Response
    {
        $user = $this->user($request);
        $item = $this->notifications->find($user->id, $audience, $id);
        if ($item === null) {
            throw HttpException::notFound();
        }
        $this->notifications->markRead($user->id, $audience, $id);

        return $this->redirect($item['href'] ?? self::base($audience));
    }

    private function readAll(Request $request, string $audience): Response
    {
        $user = $this->user($request);
        $this->notifications->markAllRead($user->id, $audience);
        if ($request->expectsJson()) {
            return $this->json(['unread' => 0]);
        }
        $this->flash($request, 'success', 'All notifications have been marked as read.');

        return $this->redirect(self::base($audience));
    }

    private static function base(string $audience): string
    {
        return $audience === InAppNotifications::STAFF ? '/admin/notifications' : '/notifications';
    }

    /** @param array<string, mixed> $data */
    private function json(array $data): Response
    {
        $response = Response::json($data);
        $response->setHeader('Cache-Control', 'no-store, private');

        return $response;
    }
}

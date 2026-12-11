<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Community\WhatsAppCommunity;
use Nebrix\Community\WhatsAppPosts;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;

/**
 * Marketing → WhatsApp posts: the prepared texts for the WhatsApp channel
 * or community. Staff copy a text, post it in WhatsApp and mark it as
 * posted or skip it (permission whatsapp.post, audit-logged). Nothing is
 * sent to WhatsApp from here.
 */
final class WhatsAppPostController extends Controller
{
    public function __construct(
        private readonly WhatsAppPosts $posts,
        private readonly WhatsAppCommunity $community,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->authorize($request, Permission::WHATSAPP_POST);
        // Fresh texts without waiting for the scheduler.
        $this->posts->syncSafely();

        return $this->render($request, 'admin/whatsapp/index.twig', [
            'enabled' => $this->posts->enabled(),
            'community' => $this->community->enabled() ? $this->community->view() : null,
            'pending' => $this->posts->pending(),
            'history' => $this->posts->history(),
            'language' => $this->posts->language(),
        ]);
    }

    public function posted(Request $request, int $id): Response
    {
        return $this->mark($request, $id, WhatsAppPosts::POSTED);
    }

    public function skip(Request $request, int $id): Response
    {
        return $this->mark($request, $id, WhatsAppPosts::SKIPPED);
    }

    private function mark(Request $request, int $id, string $status): Response
    {
        $this->authorize($request, Permission::WHATSAPP_POST);
        if ($this->posts->mark($id, $status, $this->user($request)->id)) {
            $this->audit($request, $status === WhatsAppPosts::POSTED ? 'whatsapp.post_posted' : 'whatsapp.post_skipped', 'whatsapp_post', $id);
            $this->flash($request, 'success', $status === WhatsAppPosts::POSTED ? 'Marked as posted.' : 'Skipped.');
        } else {
            $this->flash($request, 'error', 'This text has already been handled.');
        }

        return $this->redirect('/admin/whatsapp');
    }
}

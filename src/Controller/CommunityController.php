<?php

declare(strict_types=1);

namespace Nebrix\Controller;

use Nebrix\Community\WhatsAppCommunity;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;

/**
 * Public join page of the WhatsApp community or channel (/whatsapp): what
 * members get, the button that opens WhatsApp, a QR code for desktop
 * visitors and the privacy notes. Available while an invitation link is set.
 */
final class CommunityController extends Controller
{
    public function __construct(private readonly WhatsAppCommunity $whatsapp)
    {
    }

    public function whatsapp(Request $request): Response
    {
        if (!$this->whatsapp->enabled()) {
            throw HttpException::notFound();
        }

        return $this->render($request, 'community/whatsapp.twig', [
            'whatsapp' => $this->whatsapp->view(),
            'qr' => $this->whatsapp->qrDataUri(),
        ]);
    }
}

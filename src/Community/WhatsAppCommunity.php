<?php

declare(strict_types=1);

namespace Nebrix\Community;

use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Nebrix\Settings\SettingsRepository;

/**
 * The WhatsApp community or channel of the provider (DOCUMENTATION/MARKETING.md):
 * the invitation link from Admin → Configuration → Marketing → WhatsApp,
 * shown on the join page /whatsapp (with QR code for desktop visitors), in
 * the customer dashboard, in the website footer and on the status page.
 *
 * Nothing is sent to WhatsApp: the panel only links to the invitation.
 * WhatsApp offers no API for adding people to a community, and messages
 * are written by the community admins in WhatsApp itself.
 */
final class WhatsAppCommunity
{
    public const TYPE_COMMUNITY = 'community';
    public const TYPE_CHANNEL = 'channel';

    /** Invitation links of groups/communities and of channels. */
    public const URL_PATTERN = '#^https://(chat\.whatsapp\.com/[A-Za-z0-9]{10,40}|(www\.)?whatsapp\.com/channel/[A-Za-z0-9]{10,40})$#';

    public function __construct(private readonly SettingsRepository $settings)
    {
    }

    /** The invitation link, or '' when none is set (or it is not a WhatsApp link). */
    public function url(): string
    {
        $url = trim($this->settings->string('whatsapp.invite_url'));

        return preg_match(self::URL_PATTERN, $url) === 1 ? $url : '';
    }

    public function enabled(): bool
    {
        return $this->url() !== '';
    }

    /** "community" (invitation to a community or group) or "channel". */
    public function type(): string
    {
        return str_contains($this->url(), '/channel/') ? self::TYPE_CHANNEL : self::TYPE_COMMUNITY;
    }

    /** Shown in the given place: dashboard, website or status. */
    public function shownOn(string $place): bool
    {
        return $this->enabled() && $this->settings->bool('whatsapp.show_' . $place);
    }

    /** The provider's own text (empty: the default text of the page). */
    public function text(): string
    {
        return trim($this->settings->string('whatsapp.text'));
    }

    /** QR code of the link as data: URI (SVG) for desktop visitors. */
    public function qrDataUri(): string
    {
        $url = $this->url();
        if ($url === '') {
            return '';
        }
        $svg = (new Writer(new ImageRenderer(new RendererStyle(240, 2), new SvgImageBackEnd())))->writeString($url);

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * Template variables of the join page and the widgets.
     *
     * @return array{url: string, type: string, text: string}
     */
    public function view(): array
    {
        return ['url' => $this->url(), 'type' => $this->type(), 'text' => $this->text()];
    }
}

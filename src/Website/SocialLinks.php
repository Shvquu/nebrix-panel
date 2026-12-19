<?php

declare(strict_types=1);

namespace Nebrix\Website;

use Nebrix\Settings\SettingsRepository;

/**
 * Social media profiles of the company (Admin → Settings → Marketing →
 * Social media): linked with their icons in the footer of the website and
 * the status page, and added to the structured data (schema.org sameAs).
 *
 * Every network only accepts https:// addresses of its own domains, so the
 * footer never links anywhere else.
 */
final class SocialLinks
{
    /** key => [label, allowed hosts (pattern without anchors)] in the order of the footer. */
    public const NETWORKS = [
        'discord' => ['Discord', '(www\.)?(discord\.gg|discord\.com)'],
        'youtube' => ['YouTube', '(www\.|m\.)?(youtube\.com|youtu\.be)'],
        'x' => ['X (Twitter)', '(www\.)?(x\.com|twitter\.com)'],
        'instagram' => ['Instagram', '(www\.)?instagram\.com'],
        'tiktok' => ['TikTok', '(www\.)?tiktok\.com'],
        'twitch' => ['Twitch', '(www\.)?twitch\.tv'],
        'facebook' => ['Facebook', '(www\.|m\.)?(facebook\.com|fb\.com)'],
        'threads' => ['Threads', '(www\.)?threads\.(net|com)'],
        'bluesky' => ['Bluesky', 'bsky\.app'],
        'reddit' => ['Reddit', '(www\.)?reddit\.com'],
        'github' => ['GitHub', '(www\.)?github\.com'],
    ];

    public function __construct(private readonly SettingsRepository $settings)
    {
    }

    /** Validation rule of the setting of a network (also used by config/settings/marketing.php). */
    public static function rule(string $network): string
    {
        return 'nullable|max:300|regex:' . self::pattern($network);
    }

    public static function pattern(string $network): string
    {
        return '#^https://' . self::NETWORKS[$network][1] . '(/[A-Za-z0-9._~%@!$&\'()*+,;=:/?-]*)?$#';
    }

    /**
     * The profiles that are set, in the order of NETWORKS.
     *
     * @return list<array{key: string, label: string, url: string}>
     */
    public function links(): array
    {
        $links = [];
        foreach (self::NETWORKS as $key => [$label]) {
            try {
                $url = trim($this->settings->string('social.' . $key));
            } catch (\Throwable) {
                continue;
            }
            if ($url !== '' && preg_match(self::pattern($key), $url) === 1) {
                $links[] = ['key' => $key, 'label' => $label, 'url' => $url];
            }
        }

        return $links;
    }
}

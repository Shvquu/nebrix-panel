<?php

declare(strict_types=1);

namespace Nebrix\Marketing;

use Nebrix\Settings\SettingsRepository;

/**
 * The SEO blog of Holo AI (tryholo.ai), embedded on the guide page /ratgeber
 * (DOCUMENTATION/MARKETING.md). Holo writes the articles; its embed script
 * renders them into <div id="holo-blog"> and switches between the list and
 * an article with ?post=<slug>.
 *
 * The admin pastes the embed code (or only the script address) under
 * Admin → Configuration → Marketing → Holo AI blog. Only the address of the
 * script is used, and only if it is an embed script of Holo: the pasted HTML
 * itself is never rendered.
 */
final class HoloBlog
{
    /** Address of a Holo embed script (also accepted inside the pasted embed code). */
    public const SCRIPT_PATTERN = '#https://([a-z0-9-]+\.)*(fly\.dev|tryholo\.ai)/public/seo/embed/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.js#';

    /** What the settings field accepts: the embed code from Holo or only the script address. */
    public const SETTING_PATTERN = '#^\s*(<div id="holo-blog"></div>\s*)?(<script src=")?https://([a-z0-9-]+\.)*(fly\.dev|tryholo\.ai)/public/seo/embed/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.js("( defer)?></script>)?\s*$#';

    public const PATH = '/ratgeber';

    public function __construct(private readonly SettingsRepository $settings)
    {
    }

    /** The address of the embed script, or '' when none (or no Holo script) is set. */
    public function scriptUrl(): string
    {
        $value = $this->settings->string('holo.embed_code');
        if (preg_match(self::SETTING_PATTERN, $value) !== 1 || preg_match(self::SCRIPT_PATTERN, $value, $match) !== 1) {
            return '';
        }

        return $match[0];
    }

    /** The guide page exists only on the website with an embed script. */
    public function enabled(): bool
    {
        return $this->settings->bool('website.enabled') && $this->scriptUrl() !== '';
    }

    /** Name of the page set by the admin ('' = the default "Guides"). */
    public function label(): string
    {
        return trim($this->settings->string('holo.nav_label'));
    }

    /** Origin of the embed script (it reports the article addresses back to it). */
    public function origin(): string
    {
        $url = $this->scriptUrl();

        return $url === '' ? '' : 'https://' . (string) parse_url($url, PHP_URL_HOST);
    }
}

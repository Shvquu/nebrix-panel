<?php

declare(strict_types=1);

namespace Nebrix\Dashboard;

/**
 * Operating system of a server for the logo on the service card, derived
 * from the template name or image file name stored with the service
 * ("Debian 12", "local:vztmpl/ubuntu-24.04-standard_…"). Unknown systems
 * get the generic server icon.
 */
final class OsLogo
{
    public const GENERIC = 'generic';

    /** logo key => pattern (checked in this order: "rocky" before "centos" etc.) */
    private const PATTERNS = [
        'windows' => '/\bwin(?:dows)?(?:[\s_-]?(?:server|srv|\d))|\bwindows\b/i',
        'ubuntu' => '/ubuntu/i',
        'debian' => '/debian/i',
        'rocky' => '/rocky/i',
        'alma' => '/alma/i',
        'centos' => '/cent\s?os/i',
        'fedora' => '/fedora/i',
        'opensuse' => '/(?:open)?suse|\bsles\b/i',
        'arch' => '/\barch(?:linux)?\b|archlinux/i',
        'alpine' => '/alpine/i',
        'freebsd' => '/freebsd/i',
    ];

    /** Display names of the logo keys. */
    public const NAMES = [
        'windows' => 'Windows',
        'ubuntu' => 'Ubuntu',
        'debian' => 'Debian',
        'rocky' => 'Rocky Linux',
        'alma' => 'AlmaLinux',
        'centos' => 'CentOS',
        'fedora' => 'Fedora',
        'opensuse' => 'openSUSE',
        'arch' => 'Arch Linux',
        'alpine' => 'Alpine Linux',
        'freebsd' => 'FreeBSD',
    ];

    /**
     * @param list<string|null> $candidates names or file names, most specific first
     */
    public static function detect(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            if ($candidate === null || trim($candidate) === '') {
                continue;
            }
            // Only the file name of an image path ("storage:vztmpl/debian-12-…").
            $text = str_contains($candidate, '/') ? substr($candidate, (int) strrpos($candidate, '/') + 1) : $candidate;
            foreach (self::PATTERNS as $key => $pattern) {
                if (preg_match($pattern, $text) === 1) {
                    return $key;
                }
            }
        }

        return self::GENERIC;
    }
}

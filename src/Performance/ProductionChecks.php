<?php

declare(strict_types=1);

namespace Nebrix\Performance;

use Nebrix\Cache\CacheStore;
use Nebrix\Core\Config;
use Nebrix\Marketing\ImageVariants;

/**
 * Checks of the PHP runtime that matter for speed in production (Admin →
 * Performance, and a notice on the admin dashboard when one fails):
 * OPcache on, without timestamp checks, with enough memory; Twig's
 * template cache; Composer's authoritative class map; the cache driver;
 * AVIF/WebP support for image variants. Outside APP_ENV=production the
 * same checks are shown as information only.
 */
class ProductionChecks
{
    public const OK = 'ok';
    public const WARNING = 'warning';
    public const INFO = 'info';

    public function __construct(
        private readonly Config $config,
        private readonly CacheStore $cache,
    ) {
    }

    public function production(): bool
    {
        return $this->config->string('app.env') === 'production';
    }

    /**
     * @return list<array{key: string, label: string, status: string, message: string, params: array<string, string>}>
     */
    public function run(): array
    {
        $checks = [];
        $add = function (string $key, string $label, bool $ok, string $okMessage, string $problem, array $params = [], bool $important = true) use (&$checks): void {
            $checks[] = [
                'key' => $key,
                'label' => $label,
                'status' => $ok ? self::OK : ($important && $this->production() ? self::WARNING : self::INFO),
                'message' => $ok ? $okMessage : $problem,
                'params' => array_map('strval', $params),
            ];
        };

        $opcache = self::opcacheStatus();
        // opcache_get_status() may be restricted (opcache.restrict_api): then the ini value decides.
        $restricted = (string) ini_get('opcache.restrict_api') !== '';
        $enabled = $opcache !== null
            ? ($opcache['opcache_enabled'] ?? false) === true
            : $restricted && self::iniBool(PHP_SAPI === 'cli' ? 'opcache.enable_cli' : 'opcache.enable');
        $add('opcache', 'OPcache', $enabled, 'OPcache is enabled.', 'OPcache is off: PHP compiles every file on every request. Set opcache.enable=1 (the Docker image does).');
        if ($enabled) {
            $add('opcache_timestamps', 'OPcache timestamp checks', !self::iniBool('opcache.validate_timestamps'), 'opcache.validate_timestamps=0: files are not checked for changes (restart PHP after a deployment).',
                'opcache.validate_timestamps is on: PHP checks every file for changes. Set it to 0 in production and restart PHP after every deployment.');
        }
        if ($enabled && $opcache !== null) {
            $memory = $opcache['memory_usage'] ?? [];
            $used = (float) ($memory['used_memory'] ?? 0);
            $total = $used + (float) ($memory['free_memory'] ?? 0) + (float) ($memory['wasted_memory'] ?? 0);
            $full = ($opcache['cache_full'] ?? false) === true || ($total > 0 && $used / $total > 0.9);
            $add('opcache_memory', 'OPcache memory', !$full, ':used of :total MB used.', 'OPcache memory is (almost) full (:used of :total MB): raise opcache.memory_consumption.',
                ['used' => (string) round($used / 1048576), 'total' => (string) round($total / 1048576)]);
            $files = (int) ($opcache['opcache_statistics']['num_cached_scripts'] ?? 0);
            $max = (int) ini_get('opcache.max_accelerated_files');
            $add('opcache_files', 'OPcache files', $max === 0 || $files < $max * 0.9, ':files of :max files cached.', 'OPcache holds :files of at most :max files: raise opcache.max_accelerated_files.', ['files' => $files, 'max' => $max]);
        }

        $twig = !$this->config->bool('app.debug');
        $directory = $this->config->string('paths.cache') . '/twig';
        $add('twig', 'Template cache', $twig && (is_dir($directory) ? is_writable($directory) : is_writable(dirname($directory))), 'Compiled templates are cached in storage/cache/twig.',
            'Templates are compiled on every request (APP_DEBUG) or storage/cache is not writable.');

        $authoritative = false;
        foreach (spl_autoload_functions() as $loader) {
            if (is_array($loader) && $loader[0] instanceof \Composer\Autoload\ClassLoader) {
                $authoritative = $loader[0]->isClassMapAuthoritative();
            }
        }
        $add('composer', 'Composer class map', $authoritative, 'The autoloader uses an authoritative class map.',
            'The autoloader searches the file system for classes. Run composer dump-autoload --no-dev --optimize --classmap-authoritative after every deployment (the Docker image does).');

        $add('cache', 'Catalog cache', $this->cache->driver() !== 'none', 'Driver: :driver.', 'CACHE_DRIVER=none: the website catalog is prepared on every page view.', ['driver' => $this->cache->driver()]);
        if ($this->cache->driver() === 'database' && !extension_loaded('apcu')) {
            $add('apcu', 'APCu', false, '', 'Optional: with the APCu extension the catalog cache is read from shared memory instead of the database (about 1 ms per page).', [], false);
        }

        $formats = ImageVariants::formats();
        $add('images', 'Image formats', in_array('avif', $formats, true) && in_array('webp', $formats, true), 'GD writes AVIF and WebP.',
            'GD writes :formats: image variants are created only in these formats (the original is shown otherwise). The Docker image builds GD with AVIF and WebP.',
            ['formats' => $formats !== [] ? implode(', ', $formats) : '–'], false);

        if (function_exists('apache_get_modules')) {
            $modules = apache_get_modules();
            $add('compression', 'Compression', in_array('mod_brotli', $modules, true) || in_array('mod_deflate', $modules, true), 'Apache compresses responses (:modules).',
                'Neither mod_brotli nor mod_deflate is loaded: pages and assets are sent uncompressed.', ['modules' => implode(', ', array_values(array_intersect(['mod_brotli', 'mod_deflate'], $modules)))]);
        }

        return $checks;
    }

    /** Number of failed checks that are warnings (production only). */
    public function warnings(): int
    {
        return count(array_filter($this->run(), static fn (array $check): bool => $check['status'] === self::WARNING));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function opcacheStatus(): ?array
    {
        if (!function_exists('opcache_get_status')) {
            return null;
        }
        $status = @opcache_get_status(false);

        return is_array($status) ? $status : null;
    }

    private static function iniBool(string $key): bool
    {
        return in_array(strtolower((string) ini_get($key)), ['1', 'on', 'true', 'yes'], true);
    }
}

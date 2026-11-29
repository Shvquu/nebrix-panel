<?php

declare(strict_types=1);

namespace Nebrix\Live\Mods;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Nebrix\Integration\IntegrationException;
use Nebrix\Security\UnsafeUrlException;
use Nebrix\Security\UrlGuard;
use Nebrix\Settings\SettingsRepository;
use Psr\Log\LoggerInterface;

/**
 * Public Modrinth API (no key) for the mod/plugin installer.
 *
 * Only two fixed hosts are contacted: api.modrinth.com (search, projects,
 * versions) and cdn.modrinth.com (files, when the panel transfers them).
 * Every request goes through the URL guard with the resolved IP pinned, no
 * redirects, short timeouts and a descriptive User-Agent without personal
 * data (setting live.modrinth_user_agent). Identifiers from requests are
 * validated before they are placed into paths.
 */
class ModrinthClient
{
    public const API = 'https://api.modrinth.com';
    public const CDN_HOST = 'cdn.modrinth.com';

    private const ID = '/^[A-Za-z0-9]{8}$/';
    private const TIMEOUT = 10;

    public function __construct(
        private readonly ClientInterface $http,
        private readonly UrlGuard $guard,
        private readonly SettingsRepository $settings,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function isId(string $id): bool
    {
        return preg_match(self::ID, $id) === 1;
    }

    /**
     * Projects for a loader (any of $loaders) and Minecraft version that run on servers.
     *
     * @param list<string> $loaders
     * @return array{hits: list<array{project_id: string, slug: string, title: string, description: string, author: string, downloads: int}>, total: int}
     *
     * @throws IntegrationException
     */
    public function search(string $query, array $loaders, ?string $gameVersion, int $offset = 0): array
    {
        $facets = [array_map(static fn (string $loader): string => 'categories:' . $loader, $loaders), ['server_side:required', 'server_side:optional']];
        if ($gameVersion !== null) {
            $facets[] = ['versions:' . $gameVersion];
        }
        $json = $this->get('/v2/search', [
            'query' => mb_substr($query, 0, 100),
            'facets' => json_encode($facets, JSON_THROW_ON_ERROR),
            'limit' => 20,
            'offset' => max(0, min(1000, $offset)),
            'index' => $query === '' ? 'downloads' : 'relevance',
        ]);
        $hits = [];
        foreach (is_array($json['hits'] ?? null) ? $json['hits'] : [] as $hit) {
            if (!is_array($hit) || !is_string($hit['project_id'] ?? null) || !self::isId($hit['project_id'])) {
                continue;
            }
            $hits[] = [
                'project_id' => $hit['project_id'],
                'slug' => self::slug($hit['slug'] ?? null) ?? $hit['project_id'],
                'title' => mb_substr((string) ($hit['title'] ?? ''), 0, 150),
                'description' => mb_substr((string) ($hit['description'] ?? ''), 0, 300),
                'author' => mb_substr((string) ($hit['author'] ?? ''), 0, 60),
                'downloads' => max(0, (int) ($hit['downloads'] ?? 0)),
            ];
        }

        return ['hits' => $hits, 'total' => max(0, (int) ($json['total_hits'] ?? count($hits)))];
    }

    /**
     * @return array{project_id: string, slug: string, title: string, server_side: string}
     *
     * @throws IntegrationException
     */
    public function project(string $id): array
    {
        if (!self::isId($id)) {
            throw new IntegrationException('Invalid project ID.');
        }
        $json = $this->get('/v2/project/' . $id);
        if (($json['id'] ?? null) !== $id) {
            throw new IntegrationException('Modrinth returned another project.');
        }

        return [
            'project_id' => $id,
            'slug' => self::slug($json['slug'] ?? null) ?? $id,
            'title' => mb_substr((string) ($json['title'] ?? $id), 0, 150),
            'server_side' => (string) ($json['server_side'] ?? 'unknown'),
        ];
    }

    /**
     * Versions of a project for the loaders and game version, newest first.
     *
     * @param list<string> $loaders
     * @return list<array<string, mixed>>
     *
     * @throws IntegrationException
     */
    public function versions(string $projectId, array $loaders, ?string $gameVersion): array
    {
        if (!self::isId($projectId)) {
            throw new IntegrationException('Invalid project ID.');
        }
        $query = ['loaders' => json_encode($loaders, JSON_THROW_ON_ERROR)];
        if ($gameVersion !== null) {
            $query['game_versions'] = json_encode([$gameVersion], JSON_THROW_ON_ERROR);
        }
        $json = $this->get('/v2/project/' . $projectId . '/version', $query);

        return array_values(array_filter($json, static fn (mixed $version): bool => is_array($version) && ($version['project_id'] ?? null) === $projectId));
    }

    /**
     * Downloads a file from the Modrinth CDN and checks its SHA-512.
     *
     * @throws IntegrationException
     */
    public function download(string $url, string $sha512, int $maxBytes): string
    {
        if (!self::isCdnUrl($url)) {
            throw new IntegrationException('Files are only downloaded from the Modrinth CDN.');
        }
        $response = $this->send('GET', $url, [], true);
        $body = $response->getBody();
        $data = '';
        while (!$body->eof() && strlen($data) <= $maxBytes) {
            $data .= $body->read(65536);
        }
        if (strlen($data) > $maxBytes) {
            throw new IntegrationException('The file is larger than allowed.');
        }
        if (!hash_equals(strtolower($sha512), hash('sha512', $data))) {
            throw new IntegrationException('The SHA-512 checksum of the downloaded file does not match.');
        }

        return $data;
    }

    public static function isCdnUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') === self::CDN_HOST
            && !isset($parts['port'], $parts['user'], $parts['pass'], $parts['query'], $parts['fragment'])
            && preg_match('#^/data/[A-Za-z0-9]{8}/versions/[A-Za-z0-9]{8}/[A-Za-z0-9._%+-]{1,200}$#', $parts['path'] ?? '') === 1;
    }

    private static function slug(mixed $slug): ?string
    {
        return is_string($slug) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $slug) === 1 ? $slug : null;
    }

    /**
     * @param array<string, scalar> $query
     * @return array<mixed>
     *
     * @throws IntegrationException
     */
    private function get(string $path, array $query = []): array
    {
        $response = $this->send('GET', self::API . $path . ($query !== [] ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : ''), ['Accept' => 'application/json'], false);
        $json = json_decode((string) $response->getBody(), true);
        if (!is_array($json)) {
            throw new IntegrationException('Unexpected response from Modrinth.');
        }

        return $json;
    }

    /**
     * @param array<string, string> $headers
     *
     * @throws IntegrationException
     */
    private function send(string $method, string $url, array $headers, bool $stream): \Psr\Http\Message\ResponseInterface
    {
        try {
            $target = $this->guard->validateUrl($url);
        } catch (UnsafeUrlException $exception) {
            throw new IntegrationException('Modrinth address rejected: ' . $exception->getMessage());
        }
        if (!in_array($target['host'], ['api.modrinth.com', self::CDN_HOST], true)) {
            throw new IntegrationException('Only Modrinth hosts are contacted.');
        }
        $userAgent = trim($this->settings->string('live.modrinth_user_agent'));
        $options = [
            'headers' => $headers + ['User-Agent' => $userAgent !== '' ? $userAgent : 'NebrixPanel/2.0 (game server mod installer)'],
            'timeout' => self::TIMEOUT * ($stream ? 6 : 1),
            'connect_timeout' => 5,
            'allow_redirects' => false,
            'http_errors' => false,
            'verify' => true,
            'stream' => $stream,
            'curl' => [CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $target['host'], $target['port'], str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'])]],
        ];
        try {
            $response = $this->http->request($method, $url, $options);
        } catch (GuzzleException $exception) {
            $this->logger->warning('Modrinth request failed', ['host' => $target['host'], 'message' => $exception->getMessage()]);

            throw new IntegrationException('Modrinth could not be reached.', null, $exception);
        }
        if ($response->getStatusCode() === 404) {
            throw new IntegrationException('Not found on Modrinth.', 404);
        }
        if ($response->getStatusCode() !== 200) {
            $this->logger->warning('Modrinth answered with an error', ['host' => $target['host'], 'status' => $response->getStatusCode()]);

            throw new IntegrationException(sprintf('Modrinth answered with HTTP %d.', $response->getStatusCode()), $response->getStatusCode());
        }

        return $response;
    }
}

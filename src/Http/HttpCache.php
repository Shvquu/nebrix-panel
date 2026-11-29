<?php

declare(strict_types=1);

namespace Nebrix\Http;

/**
 * Conditional GET for cacheable responses: adds ETag (and Last-Modified)
 * and answers 304 Not Modified when the browser's copy is still current
 * (If-None-Match, or If-Modified-Since without If-None-Match – RFC 9110).
 *
 * Only for responses that are the same for everyone who may see them
 * (public pages for guests, sitemap, feed, public images) – never for
 * pages of signed-in users.
 */
final class HttpCache
{
    /** Headers a 304 response repeats (RFC 9110 § 15.4.5). */
    private const KEEP = ['Cache-Control', 'Content-Location', 'Date', 'ETag', 'Expires', 'Last-Modified', 'Vary', 'Cross-Origin-Resource-Policy'];

    /** A strong ETag for a body (or any other version string). */
    public static function etag(string $version): string
    {
        return '"' . hash('xxh128', $version) . '"';
    }

    public static function conditional(Request $request, Response $response, string $etag, ?int $lastModified = null): Response
    {
        if ($response->status() !== 200) {
            return $response;
        }
        $response->setHeader('ETag', $etag);
        if ($lastModified !== null) {
            $response->setHeader('Last-Modified', gmdate('D, d M Y H:i:s', $lastModified) . ' GMT');
        }
        if (!in_array($request->method(), ['GET', 'HEAD'], true) || !self::notModified($request, $etag, $lastModified)) {
            return $response;
        }
        $notModified = new Response('', 304);
        foreach ($response->headers() as $name => $value) {
            foreach (self::KEEP as $keep) {
                if (strcasecmp($name, $keep) === 0) {
                    $notModified->setHeader($name, $value);
                }
            }
        }

        return $notModified;
    }

    private static function notModified(Request $request, string $etag, ?int $lastModified): bool
    {
        $ifNoneMatch = $request->header('If-None-Match');
        if ($ifNoneMatch !== null && trim($ifNoneMatch) !== '') {
            foreach (explode(',', $ifNoneMatch) as $candidate) {
                $candidate = trim($candidate);
                // Weak comparison: W/"x" matches "x"; Apache's compression adds "-gzip"/"-br" to the tag it sends.
                $candidate = (string) preg_replace('/-(?:gzip|br|deflate)"$/', '"', str_starts_with($candidate, 'W/') ? substr($candidate, 2) : $candidate);
                if ($candidate === '*' || $candidate === $etag) {
                    return true;
                }
            }

            return false;
        }
        $ifModifiedSince = $request->header('If-Modified-Since');
        if ($lastModified === null || $ifModifiedSince === null || strlen($ifModifiedSince) > 64) {
            return false;
        }
        $since = strtotime($ifModifiedSince);

        return $since !== false && $lastModified <= $since;
    }
}

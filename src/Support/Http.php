<?php

declare(strict_types=1);

namespace BetterTinker\Support;

final class Http
{
    /**
     * Weak comparison of an If-None-Match header value against a response ETag,
     * as defined by RFC 9110 §13.1.2: split on commas, trim, compare opaque tags
     * ignoring the W/ weakness prefix.
     */
    public static function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        if (trim($ifNoneMatch) === '') {
            return false;
        }

        $normalizedEtag = self::stripWeak($etag);
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*') {
                return true;
            }
            if (self::stripWeak($candidate) === $normalizedEtag) {
                return true;
            }
        }

        return false;
    }

    private static function stripWeak(string $etag): string
    {
        return (string) preg_replace('/^W\//i', '', trim($etag));
    }
}

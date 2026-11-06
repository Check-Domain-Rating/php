<?php

declare(strict_types=1);

namespace CheckDomainRating;

/**
 * What the X-RateLimit-* headers said on the last ratings call. Only a free key
 * gets these headers. A licensed key has no daily cap, so there is nothing to say.
 */
final class RateLimit
{
    public function __construct(
        /** Requests a free key may make in a UTC day. */
        public readonly int $limit,
        /** How many of those are left today. */
        public readonly int $remaining,
        /** The next midnight UTC, when the count starts again. */
        public readonly \DateTimeImmutable $resetsAt,
    ) {
    }

    /**
     * @param array<string, string[]> $headers PSR-7 style headers.
     */
    public static function fromHeaders(array $headers): ?self
    {
        $normalised = array_change_key_case($headers, CASE_LOWER);
        $limit = $normalised['x-ratelimit-limit'][0] ?? null;
        $remaining = $normalised['x-ratelimit-remaining'][0] ?? null;
        $reset = $normalised['x-ratelimit-reset'][0] ?? null;

        if (!is_numeric($limit) || !is_numeric($remaining) || !is_numeric($reset)) {
            return null;
        }

        return new self(
            (int) $limit,
            (int) $remaining,
            (new \DateTimeImmutable('@' . (int) $reset))->setTimezone(new \DateTimeZone('UTC')),
        );
    }
}

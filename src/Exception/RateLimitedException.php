<?php

declare(strict_types=1);

namespace CheckDomainRating\Exception;

use CheckDomainRating\RatingsResult;

/**
 * Too many requests in a short time (HTTP 429, "rate_limited"), and still so
 * after the retries the client was allowed. Wait retryAfter seconds.
 */
final class RateLimitedException extends ApiException
{
    /**
     * The ratings from batches that finished before this one, if any.
     */
    public ?RatingsResult $partialResult = null;

    /**
     * @param array<string, mixed> $body
     */
    public function __construct(
        string $message,
        int $statusCode,
        string $errorCode,
        array $body,
        public readonly int $retryAfter,
    ) {
        parent::__construct($message, $statusCode, $errorCode, $body);
    }
}

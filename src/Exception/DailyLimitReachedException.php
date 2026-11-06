<?php

declare(strict_types=1);

namespace CheckDomainRating\Exception;

use CheckDomainRating\RateLimit;
use CheckDomainRating\RatingsResult;

/**
 * A free key has used today's requests (HTTP 429, "daily_limit_reached").
 * The count starts again at midnight UTC: see $rateLimit->resetsAt.
 */
final class DailyLimitReachedException extends ApiException
{
    /**
     * The ratings from batches that finished before the limit was reached, if any.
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
        public readonly ?RateLimit $rateLimit,
        public readonly int $retryAfter,
    ) {
        parent::__construct($message, $statusCode, $errorCode, $body);
    }
}

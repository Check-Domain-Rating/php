<?php

declare(strict_types=1);

namespace CheckDomainRating\Exception;

/**
 * The API sent back an error. The code is the short machine-readable
 * reason the API gave, such as "bad_request" or "too_many_domains".
 */
class ApiException extends \RuntimeException implements CheckDomainRatingException
{
    /**
     * @param array<string, mixed> $body
     */
    public function __construct(
        string $message,
        public readonly int $statusCode,
        public readonly string $errorCode,
        public readonly array $body = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}

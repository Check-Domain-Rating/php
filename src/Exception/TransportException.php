<?php

declare(strict_types=1);

namespace CheckDomainRating\Exception;

/**
 * The request never got a response: DNS, TLS, a timeout or a dropped connection.
 */
final class TransportException extends \RuntimeException implements CheckDomainRatingException
{
}

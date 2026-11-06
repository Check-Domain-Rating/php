<?php

declare(strict_types=1);

namespace CheckDomainRating\Exception;

/**
 * The API key was missing or wrong (HTTP 401).
 */
final class AuthenticationException extends ApiException
{
}

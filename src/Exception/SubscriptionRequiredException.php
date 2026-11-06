<?php

declare(strict_types=1);

namespace CheckDomainRating\Exception;

/**
 * The key is fine, but the downloads list needs a data licence (HTTP 403).
 */
final class SubscriptionRequiredException extends ApiException
{
}

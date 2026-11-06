<?php

declare(strict_types=1);

namespace CheckDomainRating\Exception;

/**
 * A data file could not be fetched or saved, or arrived the wrong size.
 */
final class DownloadException extends \RuntimeException implements CheckDomainRatingException
{
}

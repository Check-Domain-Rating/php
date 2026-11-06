<?php

declare(strict_types=1);

namespace CheckDomainRating\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \CheckDomainRating\RatingsResult rate(iterable<string>|string $domains)
 * @method static ?int rating(string $domain)
 * @method static ?\CheckDomainRating\RateLimit lastRateLimit()
 * @method static \CheckDomainRating\Catalogue downloads(int $expiresIn = 3600)
 * @method static ?\CheckDomainRating\Download latestDownload(int $expiresIn = 3600)
 * @method static string downloadTo(\CheckDomainRating\Download $download, string $path, ?callable $onProgress = null)
 *
 * @see \CheckDomainRating\Client
 */
final class CheckDomainRating extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \CheckDomainRating\Client::class;
    }
}

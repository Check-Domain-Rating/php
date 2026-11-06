<?php

declare(strict_types=1);

namespace CheckDomainRating\Tests\Laravel;

use CheckDomainRating\Client;
use CheckDomainRating\Laravel\CheckDomainRatingServiceProvider;
use CheckDomainRating\Laravel\Facades\CheckDomainRating;
use Orchestra\Testbench\TestCase;

final class ServiceProviderTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [CheckDomainRatingServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['CheckDomainRating' => CheckDomainRating::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('checkdomainrating.api_key', 'cdr_from_config');
    }

    public function testRegistersOneSharedClient(): void
    {
        $client = $this->app->make(Client::class);

        self::assertInstanceOf(Client::class, $client);
        self::assertSame($client, $this->app->make('checkdomainrating'));
        self::assertSame($client, CheckDomainRating::getFacadeRoot());
    }

    public function testMergesTheDefaultConfig(): void
    {
        self::assertSame('https://checkdomainrating.com/api/v1', config('checkdomainrating.base_url'));
        self::assertSame(2, config('checkdomainrating.max_retries'));
    }
}

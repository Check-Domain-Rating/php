<?php

declare(strict_types=1);

namespace CheckDomainRating\Laravel;

use CheckDomainRating\Client;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the client as a singleton, built from config/checkdomainrating.php.
 * Laravel finds this provider by itself through package discovery.
 */
final class CheckDomainRatingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/checkdomainrating.php', 'checkdomainrating');

        $this->app->singleton(Client::class, static function (Application $app): Client {
            /** @var array{api_key?: ?string, base_url?: ?string, max_retries?: int, max_retry_wait?: int} $config */
            $config = $app['config']->get('checkdomainrating', []);

            return new Client(
                apiKey: (string) ($config['api_key'] ?? ''),
                baseUrl: (string) ($config['base_url'] ?? Client::DEFAULT_BASE_URL),
                maxRetries: (int) ($config['max_retries'] ?? 2),
                maxRetryWait: (int) ($config['max_retry_wait'] ?? 60),
            );
        });

        $this->app->alias(Client::class, 'checkdomainrating');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../../config/checkdomainrating.php' => $this->app->configPath('checkdomainrating.php'),
            ], 'checkdomainrating-config');
        }
    }

    /**
     * @return list<string>
     */
    public function provides(): array
    {
        return [Client::class, 'checkdomainrating'];
    }
}

<?php

declare(strict_types=1);

namespace CheckDomainRating\Tests\Unit;

use CheckDomainRating\Client;
use CheckDomainRating\Exception\ApiException;
use CheckDomainRating\Exception\AuthenticationException;
use CheckDomainRating\Exception\CheckDomainRatingException;
use CheckDomainRating\Exception\DailyLimitReachedException;
use CheckDomainRating\Exception\DownloadException;
use CheckDomainRating\Exception\RateLimitedException;
use CheckDomainRating\Exception\SubscriptionRequiredException;
use CheckDomainRating\Exception\TransportException;
use CheckDomainRating\Tests\FakeHttpClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;

final class ClientTest extends TestCase
{
    private FakeHttpClient $http;
    /** @var list<int> */
    private array $slept = [];

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->slept = [];
    }

    private function client(int $maxRetries = 2, int $maxRetryWait = 60): Client
    {
        $factory = new Psr17Factory();

        return new Client(
            'cdr_test',
            $this->http,
            $factory,
            $factory,
            'https://api.test/api/v1/',
            $maxRetries,
            $maxRetryWait,
            function (int $seconds): void {
                $this->slept[] = $seconds;
            },
        );
    }

    /**
     * Replies to a ratings request by echoing its domains back with rating 50.
     */
    private static function echoRatings(array $headers = []): callable
    {
        return static function (RequestInterface $request) use ($headers) {
            $domains = json_decode((string) $request->getBody(), true)['domains'];

            return FakeHttpClient::json(200, [
                'generated_at' => '2026-11-06T10:00:00Z',
                'month' => '2026-10',
                'count' => count($domains),
                'ratings' => array_map(static fn ($d) => ['input' => $d, 'domain' => strtolower($d), 'rating' => 50], $domains),
            ], $headers);
        };
    }

    public function testRatesAListAndSendsTheKeyAsABearerToken(): void
    {
        $this->http->queue(FakeHttpClient::json(200, [
            'generated_at' => '2026-11-06T10:00:00Z',
            'month' => '2026-10',
            'count' => 2,
            'ratings' => [
                ['input' => 'https://www.Example.com/page', 'domain' => 'example.com', 'rating' => 62],
                ['input' => 'not a domain', 'domain' => null, 'rating' => null],
            ],
        ]));

        $result = $this->client()->rate(['https://www.Example.com/page', 'not a domain']);

        $request = $this->http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.test/api/v1/ratings', (string) $request->getUri());
        self::assertSame('Bearer cdr_test', $request->getHeaderLine('Authorization'));
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertStringStartsWith('checkdomainrating-php/1.0.0', $request->getHeaderLine('User-Agent'));
        self::assertSame(['domains' => ['https://www.Example.com/page', 'not a domain']], $this->http->body(0));

        self::assertCount(2, $result);
        self::assertSame('2026-10', $result->month);
        self::assertSame('2026-11-06T10:00:00+00:00', $result->generatedAt?->format(DATE_ATOM));
        self::assertSame(62, $result->get('example.com'));
        self::assertSame(62, $result->get('https://www.Example.com/page'));
        self::assertNull($result->ratings[1]->rating);
        self::assertSame(['example.com' => 62], $result->toMap());
    }

    public function testSplitsLongListsIntoBatchesOfOneHundredInOrder(): void
    {
        $domains = array_map(static fn ($i) => "site{$i}.com", range(1, 250));
        $this->http->queue(self::echoRatings(), self::echoRatings(), self::echoRatings());

        $result = $this->client()->rate($domains);

        self::assertCount(3, $this->http->requests);
        self::assertCount(100, $this->http->body(0)['domains']);
        self::assertCount(100, $this->http->body(1)['domains']);
        self::assertCount(50, $this->http->body(2)['domains']);
        self::assertSame('site101.com', $this->http->body(1)['domains'][0]);
        self::assertCount(250, $result);
        self::assertSame('site250.com', $result->ratings[249]->input);
    }

    public function testAcceptsOneStringWithAnySeparatorAndAGenerator(): void
    {
        $this->http->queue(self::echoRatings(), self::echoRatings());
        $client = $this->client();

        $client->rate("a.com, b.com;c.com\nd.com\t e.com");
        self::assertSame(['a.com', 'b.com', 'c.com', 'd.com', 'e.com'], $this->http->body(0)['domains']);

        $client->rate((static function () {
            yield ' x.com ';
            yield '';
            yield 'y.com';
        })());
        self::assertSame(['x.com', 'y.com'], $this->http->body(1)['domains']);
    }

    public function testRatingReturnsOneNumber(): void
    {
        $this->http->queue(self::echoRatings());

        self::assertSame(50, $this->client()->rating('example.com'));
    }

    public function testRejectsAnEmptyListWithoutCallingTheApi(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->client()->rate([' ', '']);
        } finally {
            self::assertCount(0, $this->http->requests);
        }
    }

    public function testRejectsAnEmptyKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Client(' ', $this->http, new Psr17Factory(), new Psr17Factory());
    }

    public function testReadsTheFreeKeyAllowanceHeaders(): void
    {
        $this->http->queue(self::echoRatings([
            'X-RateLimit-Limit' => '25',
            'X-RateLimit-Remaining' => '24',
            'X-RateLimit-Reset' => '1762473600',
        ]));
        $client = $this->client();
        $client->rate(['example.com']);

        $limit = $client->lastRateLimit();
        self::assertNotNull($limit);
        self::assertSame(25, $limit->limit);
        self::assertSame(24, $limit->remaining);
        self::assertSame(1762473600, $limit->resetsAt->getTimestamp());
    }

    public function testALicensedKeyHasNoAllowanceHeaders(): void
    {
        $this->http->queue(self::echoRatings());
        $client = $this->client();
        $client->rate(['example.com']);

        self::assertNull($client->lastRateLimit());
    }

    public function testDailyLimitIsNotRetriedAndKeepsFinishedBatches(): void
    {
        $domains = array_map(static fn ($i) => "site{$i}.com", range(1, 150));
        $this->http->queue(
            self::echoRatings(['X-RateLimit-Limit' => '25', 'X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '1762473600']),
            FakeHttpClient::json(429, [
                'error' => 'daily_limit_reached',
                'message' => 'A free key makes 25 requests a day and this one has used them.',
            ], [
                'Retry-After' => '3600',
                'X-RateLimit-Limit' => '25',
                'X-RateLimit-Remaining' => '0',
                'X-RateLimit-Reset' => '1762473600',
            ]),
        );

        try {
            $this->client()->rate($domains);
            self::fail('Expected the daily limit exception.');
        } catch (DailyLimitReachedException $e) {
            self::assertSame(429, $e->statusCode);
            self::assertSame('daily_limit_reached', $e->errorCode);
            self::assertSame(3600, $e->retryAfter);
            self::assertSame(0, $e->rateLimit?->remaining);
            self::assertStringContainsString('25 requests a day', $e->getMessage());
            self::assertCount(100, $e->partialResult);
            self::assertInstanceOf(CheckDomainRatingException::class, $e);
        }

        self::assertCount(2, $this->http->requests);
        self::assertSame([], $this->slept);
    }

    public function testShortRateLimitIsRetriedAfterTheWaitItAsksFor(): void
    {
        $this->http->queue(
            FakeHttpClient::json(429, ['error' => 'rate_limited', 'retry_after' => 3], ['Retry-After' => '3']),
            self::echoRatings(),
        );

        $result = $this->client()->rate(['example.com']);

        self::assertCount(1, $result);
        self::assertSame([3], $this->slept);
        self::assertCount(2, $this->http->requests);
    }

    public function testShortRateLimitGivesUpAfterTheRetriesAllowed(): void
    {
        $limited = FakeHttpClient::json(429, ['error' => 'rate_limited', 'retry_after' => 2], ['Retry-After' => '2']);
        $this->http->queue($limited, $limited, $limited);

        try {
            $this->client(maxRetries: 2)->rate(['example.com']);
            self::fail('Expected the rate limited exception.');
        } catch (RateLimitedException $e) {
            self::assertSame(2, $e->retryAfter);
            self::assertNull($e->partialResult);
        }
        self::assertSame([2, 2], $this->slept);
        self::assertCount(3, $this->http->requests);
    }

    public function testDoesNotSleepLongerThanAllowed(): void
    {
        $this->http->queue(FakeHttpClient::json(429, ['error' => 'rate_limited'], ['Retry-After' => '600']));

        $this->expectException(RateLimitedException::class);
        try {
            $this->client(maxRetryWait: 60)->rate(['example.com']);
        } finally {
            self::assertSame([], $this->slept);
        }
    }

    public function testRetriesAGatewayError(): void
    {
        $this->http->queue(FakeHttpClient::json(503, []), self::echoRatings());

        self::assertSame(50, $this->client()->rating('example.com'));
        self::assertSame([2], $this->slept);
    }

    public function testMapsErrorsToExceptions(): void
    {
        $this->http->queue(FakeHttpClient::json(401, ['error' => 'unauthenticated', 'message' => 'Send your API key as: Authorization: Bearer cdr_...']));
        try {
            $this->client()->rate(['example.com']);
            self::fail('Expected an authentication exception.');
        } catch (AuthenticationException $e) {
            self::assertSame(401, $e->statusCode);
            self::assertStringContainsString('Bearer', $e->getMessage());
        }

        $this->http->queue(FakeHttpClient::json(422, ['error' => 'too_many_domains', 'message' => '101 domains were sent.']));
        try {
            $this->client()->rate(['example.com']);
            self::fail('Expected an API exception.');
        } catch (ApiException $e) {
            self::assertSame('too_many_domains', $e->errorCode);
        }

        $this->http->queue(new \Nyholm\Psr7\Response(500, [], '<html>oops</html>'));
        try {
            $this->client()->rate(['example.com']);
            self::fail('Expected an API exception.');
        } catch (ApiException $e) {
            self::assertSame('http_500', $e->errorCode);
        }
    }

    public function testWrapsNetworkFailures(): void
    {
        $this->http->queue(new class('connection refused') extends \RuntimeException implements NetworkExceptionInterface {
            public function getRequest(): RequestInterface
            {
                return (new Psr17Factory())->createRequest('GET', 'https://api.test');
            }
        });

        $this->expectException(TransportException::class);
        $this->client()->rate(['example.com']);
    }

    public function testListsDownloadsNewestFirst(): void
    {
        $this->http->queue(FakeHttpClient::json(200, self::catalogue('https://files.test/2026-10.parquet')));

        $catalogue = $this->client()->downloads(600);

        $request = $this->http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://api.test/api/v1/downloads?expires_in=600', (string) $request->getUri());
        self::assertSame('Bearer cdr_test', $request->getHeaderLine('Authorization'));
        self::assertCount(2, $catalogue);
        self::assertSame('2026-10', $catalogue->currentMonth);
        self::assertSame('2026-10', $catalogue->latest()?->month);
        self::assertSame(24696061952, $catalogue->latest()?->sizeBytes);
        self::assertSame('2026-09.parquet', $catalogue->forMonth('2026-09')?->filename);
        self::assertNull($catalogue->forMonth('2020-01'));
    }

    public function testLatestDownload(): void
    {
        $this->http->queue(FakeHttpClient::json(200, self::catalogue('https://files.test/a')));

        self::assertSame('2026-10.parquet', $this->client()->latestDownload()?->filename);
    }

    public function testDownloadsNeedALicence(): void
    {
        $this->http->queue(FakeHttpClient::json(403, ['error' => 'subscription_inactive', 'message' => 'This needs an active bulk data subscription.']));

        $this->expectException(SubscriptionRequiredException::class);
        $this->client()->downloads();
    }

    public function testRejectsAnExpiryOutOfRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->client()->downloads(30);
    }

    public function testSavesAFileAndChecksItsSize(): void
    {
        $dir = sys_get_temp_dir() . '/cdr-test-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $source = $dir . '/source.bin';
        $data = random_bytes(3 * (1 << 20) + 17);
        file_put_contents($source, $data);

        $this->http->queue(FakeHttpClient::json(200, self::catalogue('file://' . $source, strlen($data))));
        $client = $this->client();
        $download = $client->latestDownload();
        self::assertNotNull($download);

        $progress = [];
        $saved = $client->downloadTo($download, $dir, static function (int $soFar, int $total) use (&$progress): void {
            $progress[] = [$soFar, $total];
        });

        self::assertSame($dir . '/2026-10.parquet', $saved);
        self::assertSame($data, file_get_contents($saved));
        self::assertFileDoesNotExist($saved . '.part');
        self::assertSame([strlen($data), strlen($data)], end($progress));

        $wrongSize = new \CheckDomainRating\Download('2026-10', '2026-10.parquet', strlen($data) + 1, null, null, null, 'file://' . $source, new \DateTimeImmutable('+1 hour'));
        try {
            $client->downloadTo($wrongSize, $dir . '/other.parquet');
            self::fail('Expected a size mismatch.');
        } catch (DownloadException $e) {
            self::assertStringContainsString('should be', $e->getMessage());
        }
        self::assertFileDoesNotExist($dir . '/other.parquet');
        self::assertFileDoesNotExist($dir . '/other.parquet.part');

        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }

    public function testRefusesAnExpiredLink(): void
    {
        $expired = new \CheckDomainRating\Download('2026-10', '2026-10.parquet', 1, null, null, null, 'https://files.test/a', new \DateTimeImmutable('-1 minute'));

        $this->expectException(DownloadException::class);
        $this->client()->downloadTo($expired, sys_get_temp_dir());
    }

    private static function catalogue(string $url, int $size = 24696061952): array
    {
        $file = static fn (string $month) => [
            'month' => $month,
            'filename' => "{$month}.parquet",
            'size_bytes' => $size,
            'domain_count' => 248113004,
            'etag' => '"9f86d081884c7d65"',
            'computed_at' => '2026-11-02T09:30:00Z',
            'url' => $url,
            'url_expires_at' => (new \DateTimeImmutable('+1 hour'))->format(DATE_ATOM),
        ];

        return [
            'generated_at' => '2026-11-06T10:00:00Z',
            'current_month' => '2026-10',
            'subscription_ends_at' => '2027-11-01T00:00:00Z',
            'count' => 2,
            'downloads' => [$file('2026-10'), $file('2026-09')],
        ];
    }
}

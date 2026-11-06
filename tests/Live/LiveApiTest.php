<?php

declare(strict_types=1);

namespace CheckDomainRating\Tests\Live;

use CheckDomainRating\Client;
use CheckDomainRating\Exception\AuthenticationException;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real server only when CDR_LIVE_BASE_URL and CDR_LIVE_API_KEY
 * are set. Point it at a development server, never spend a production key.
 */
final class LiveApiTest extends TestCase
{
    private function client(?string $key = null): Client
    {
        $base = getenv('CDR_LIVE_BASE_URL');
        $apiKey = $key ?? getenv('CDR_LIVE_API_KEY');
        if (!$base || !$apiKey) {
            self::markTestSkipped('Set CDR_LIVE_BASE_URL and CDR_LIVE_API_KEY to run the live tests.');
        }

        return new Client($apiKey, baseUrl: $base);
    }

    public function testRatesRealDomainsInBatches(): void
    {
        $domains = ['example.com', 'https://www.wikipedia.org/wiki/Main_Page', 'not a domain'];
        for ($i = 0; $i < 120; $i++) {
            $domains[] = "example{$i}.com";
        }

        $result = $this->client()->rate($domains);

        self::assertCount(count($domains), $result);
        self::assertSame('example.com', $result->ratings[0]->domain);
        self::assertSame('wikipedia.org', $result->ratings[1]->domain);
        self::assertNull($result->ratings[2]->domain);
        foreach ($result as $rating) {
            if ($rating->rating !== null) {
                self::assertGreaterThanOrEqual(0, $rating->rating);
                self::assertLessThanOrEqual(100, $rating->rating);
            }
        }
    }

    public function testListsDownloads(): void
    {
        $catalogue = $this->client()->downloads(120);

        self::assertGreaterThanOrEqual(0, count($catalogue));
        foreach ($catalogue as $download) {
            self::assertStringEndsWith('.parquet', $download->filename);
            self::assertFalse($download->isExpired());
        }
    }

    public function testAWrongKeyIsRefused(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->client('cdr_wrong_key_for_test')->rating('example.com');
    }
}

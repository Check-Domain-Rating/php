<?php

declare(strict_types=1);

namespace CheckDomainRating;

use CheckDomainRating\Exception\ApiException;
use CheckDomainRating\Exception\AuthenticationException;
use CheckDomainRating\Exception\DailyLimitReachedException;
use CheckDomainRating\Exception\DownloadException;
use CheckDomainRating\Exception\RateLimitedException;
use CheckDomainRating\Exception\SubscriptionRequiredException;
use CheckDomainRating\Exception\TransportException;
use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * The CheckDomainRating.com API client.
 *
 *     $client = new CheckDomainRating\Client('cdr_...');
 *     $client->rate(['example.com', 'https://www.example.org/page'])->toMap();
 *
 * Any PSR-18 HTTP client works. Pass your own, or leave it out and one already
 * installed in your project is found for you.
 */
final class Client
{
    public const VERSION = '1.0.0';
    public const DEFAULT_BASE_URL = 'https://checkdomainrating.com/api/v1';
    /** The most domains one request takes. Longer lists are split for you. */
    public const BATCH_SIZE = 100;
    public const MIN_EXPIRES_IN = 60;
    public const MAX_EXPIRES_IN = 86400;

    private readonly ClientInterface $http;
    private readonly RequestFactoryInterface $requestFactory;
    private readonly StreamFactoryInterface $streamFactory;
    private readonly string $baseUrl;
    /** @var callable(int): void */
    private $sleep;
    private ?RateLimit $lastRateLimit = null;

    /**
     * @param string $apiKey Your key from https://checkdomainrating.com/account (it starts with "cdr_").
     * @param int $maxRetries How many times to try again after a short "rate_limited" 429 or a 502, 503 or 504.
     * @param int $maxRetryWait The longest single wait, in seconds, the client will sleep before trying again.
     * @param null|callable(int): void $sleep How to wait. Defaults to sleep(). Tests pass a fake.
     */
    public function __construct(
        private readonly string $apiKey,
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly int $maxRetries = 2,
        private readonly int $maxRetryWait = 60,
        ?callable $sleep = null,
    ) {
        if (trim($apiKey) === '') {
            throw new \InvalidArgumentException('An API key is needed. Create a free one at https://checkdomainrating.com/account');
        }

        $this->http = $httpClient ?? Psr18ClientDiscovery::find();
        $this->requestFactory = $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory();
        $this->streamFactory = $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory();
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * Ratings for any number of domains, URLs or hostnames, in the order sent.
     *
     * Lists longer than 100 are sent 100 at a time. If a limit stops the run
     * part way, the exception's $partialResult holds the batches that finished.
     *
     * @param iterable<string>|string $domains A list, or one string separated by
     *        newlines, commas, spaces, tabs or semicolons.
     *
     * @throws DailyLimitReachedException A free key has used today's requests.
     * @throws RateLimitedException Too many requests at once, even after retrying.
     * @throws AuthenticationException The key is wrong.
     * @throws ApiException Any other error from the API.
     * @throws TransportException No response at all.
     */
    public function rate(iterable|string $domains): RatingsResult
    {
        $entries = is_string($domains) ? self::split($domains) : self::clean($domains);
        if ($entries === []) {
            throw new \InvalidArgumentException('No domains were given.');
        }

        $result = RatingsResult::empty();
        foreach (array_chunk($entries, self::BATCH_SIZE) as $batch) {
            try {
                $body = $this->send('POST', '/ratings', ['domains' => $batch]);
            } catch (DailyLimitReachedException|RateLimitedException $e) {
                $e->partialResult = count($result) > 0 ? $result : null;
                throw $e;
            }
            $result = $result->merge(RatingsResult::fromArray($body));
        }

        return $result;
    }

    /**
     * The rating for one domain: 0 to 100, or null if the entry named no domain.
     */
    public function rating(string $domain): ?int
    {
        $result = $this->rate([$domain]);

        return $result->ratings[0]->rating ?? null;
    }

    /**
     * What the X-RateLimit-* headers said on the last ratings call. Null for a
     * licensed key, which has no daily cap.
     */
    public function lastRateLimit(): ?RateLimit
    {
        return $this->lastRateLimit;
    }

    /**
     * Every monthly data file your licence covers, newest first, each with a
     * fresh signed link. Call this each time rather than storing the links.
     *
     * @param int $expiresIn How long the links work, in seconds (60 to 86400).
     *
     * @throws SubscriptionRequiredException The key has no data licence behind it.
     */
    public function downloads(int $expiresIn = 3600): Catalogue
    {
        if ($expiresIn < self::MIN_EXPIRES_IN || $expiresIn > self::MAX_EXPIRES_IN) {
            throw new \InvalidArgumentException(sprintf(
                'expiresIn must be between %d and %d seconds.',
                self::MIN_EXPIRES_IN,
                self::MAX_EXPIRES_IN,
            ));
        }

        return Catalogue::fromArray($this->send('GET', '/downloads?expires_in=' . $expiresIn));
    }

    /**
     * The newest monthly data file, or null if there is none yet.
     */
    public function latestDownload(int $expiresIn = 3600): ?Download
    {
        return $this->downloads($expiresIn)->latest();
    }

    /**
     * Save a data file to disk. The file is streamed, never held in memory,
     * written next to the target as ".part" and renamed once its size checks out.
     *
     * A monthly file is about 24 GB, so make sure the disk has room.
     *
     * @param string $path A file path, or a directory to save into under the file's own name.
     * @param null|callable(int $bytesSoFar, int $totalBytes): void $onProgress
     *
     * @return string The path the file was saved to.
     *
     * @throws DownloadException
     */
    public function downloadTo(Download $download, string $path, ?callable $onProgress = null): string
    {
        if ($download->isExpired()) {
            throw new DownloadException('The signed link has expired. Call downloads() again for a fresh one.');
        }

        $target = is_dir($path)
            ? rtrim($path, '/\\') . DIRECTORY_SEPARATOR . basename($download->filename)
            : $path;
        $partial = $target . '.part';

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'follow_location' => 1,
                'timeout' => 60,
                'header' => 'User-Agent: ' . $this->userAgent() . "\r\n",
                'ignore_errors' => false,
            ],
        ]);

        $source = @fopen($download->url, 'rb', false, $context);
        if ($source === false) {
            throw new DownloadException('Could not open the download link for ' . $download->filename . '.');
        }

        $sink = @fopen($partial, 'wb');
        if ($sink === false) {
            fclose($source);
            throw new DownloadException('Could not write to ' . $partial . '.');
        }

        $written = 0;
        try {
            while (!feof($source)) {
                $chunk = fread($source, 1 << 20);
                if ($chunk === false) {
                    throw new DownloadException('The download of ' . $download->filename . ' stopped part way.');
                }
                if ($chunk === '') {
                    continue;
                }
                if (fwrite($sink, $chunk) !== strlen($chunk)) {
                    throw new DownloadException('Could not write to ' . $partial . '. Is the disk full?');
                }
                $written += strlen($chunk);
                if ($onProgress !== null) {
                    $onProgress($written, $download->sizeBytes);
                }
            }
        } finally {
            fclose($source);
            fclose($sink);
        }

        if ($download->sizeBytes > 0 && $written !== $download->sizeBytes) {
            @unlink($partial);
            throw new DownloadException(sprintf(
                '%s arrived as %d bytes but should be %d. Try again.',
                $download->filename,
                $written,
                $download->sizeBytes,
            ));
        }

        if (!@rename($partial, $target)) {
            throw new DownloadException('Could not move the finished file to ' . $target . '.');
        }

        return $target;
    }

    /**
     * @param array<string, mixed>|null $json
     *
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, ?array $json = null): array
    {
        $attempt = 0;

        while (true) {
            $response = $this->dispatch($this->buildRequest($method, $path, $json));
            $status = $response->getStatusCode();

            if ($path === '/ratings') {
                $this->lastRateLimit = RateLimit::fromHeaders($response->getHeaders());
            }

            if ($status >= 200 && $status < 300) {
                return $this->decode($response);
            }

            $body = $this->decodeQuietly($response);
            $code = is_string($body['error'] ?? null) ? $body['error'] : 'http_' . $status;
            $retryAfter = $this->retryAfter($response, $body);

            $retryable = ($status === 429 && $code !== 'daily_limit_reached') || in_array($status, [502, 503, 504], true);
            if ($retryable && $attempt < $this->maxRetries && $retryAfter <= $this->maxRetryWait) {
                $attempt++;
                ($this->sleep)($status === 429 ? max(1, $retryAfter) : min($this->maxRetryWait, 2 ** $attempt));
                continue;
            }

            throw $this->error($status, $code, $body, $retryAfter);
        }
    }

    /**
     * @param array<string, mixed>|null $json
     */
    private function buildRequest(string $method, string $path, ?array $json): RequestInterface
    {
        $request = $this->requestFactory->createRequest($method, $this->baseUrl . $path)
            ->withHeader('Authorization', 'Bearer ' . $this->apiKey)
            ->withHeader('Accept', 'application/json')
            ->withHeader('User-Agent', $this->userAgent());

        if ($json !== null) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streamFactory->createStream(json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));
        }

        return $request;
    }

    private function dispatch(RequestInterface $request): ResponseInterface
    {
        try {
            return $this->http->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            throw new TransportException('Could not reach the CheckDomainRating.com API: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(ResponseInterface $response): array
    {
        try {
            $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ApiException('The API sent a response that is not JSON.', $response->getStatusCode(), 'invalid_response', [], $e);
        }

        if (!is_array($body)) {
            throw new ApiException('The API sent an unexpected response.', $response->getStatusCode(), 'invalid_response');
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeQuietly(ResponseInterface $response): array
    {
        $body = json_decode((string) $response->getBody(), true);

        return is_array($body) ? $body : [];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function retryAfter(ResponseInterface $response, array $body): int
    {
        $header = $response->getHeaderLine('Retry-After');
        if (is_numeric($header)) {
            return max(0, (int) $header);
        }
        if (is_numeric($body['retry_after'] ?? null)) {
            return max(0, (int) $body['retry_after']);
        }

        return 1;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function error(int $status, string $code, array $body, int $retryAfter): ApiException
    {
        $message = is_string($body['message'] ?? null)
            ? $body['message']
            : sprintf('The API sent back HTTP %d (%s).', $status, $code);

        return match (true) {
            $status === 401 => new AuthenticationException($message, $status, $code, $body),
            $status === 403 && $code === 'subscription_inactive' => new SubscriptionRequiredException($message, $status, $code, $body),
            $status === 429 && $code === 'daily_limit_reached' => new DailyLimitReachedException($message, $status, $code, $body, $this->lastRateLimit, $retryAfter),
            $status === 429 => new RateLimitedException($message, $status, $code, $body, $retryAfter),
            default => new ApiException($message, $status, $code, $body),
        };
    }

    private function userAgent(): string
    {
        return 'checkdomainrating-php/' . self::VERSION . ' PHP/' . PHP_VERSION;
    }

    /**
     * @return list<string>
     */
    private static function split(string $text): array
    {
        return self::clean(preg_split('/[\s,;]+/', $text) ?: []);
    }

    /**
     * @param iterable<mixed> $entries
     *
     * @return list<string>
     */
    private static function clean(iterable $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $entry = trim((string) $entry);
            if ($entry !== '') {
                $out[] = $entry;
            }
        }

        return $out;
    }
}

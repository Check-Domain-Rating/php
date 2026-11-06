# CheckDomainRating.com PHP client

You have a list of domains and need to know which ones matter. Checking them one by one takes hours.

This package gives every domain on your list a rating from 0 to 100 in a few lines of PHP. Long lists are sent 100 at a time for you, limits are handled for you, and licence holders can fetch the monthly data files.

The rating is an independent 0 to 100 logarithmic rating based on the number and authority of unique linking domains, computed from our own web-scale link index, refreshed monthly.

- PHP 8.1 or later
- Works with any PSR-18 HTTP client (Guzzle, Symfony HttpClient and others)
- A Laravel service provider and facade are included

## Install

```bash
composer require checkdomainrating/client
```

If your project has no HTTP client yet, add one too:

```bash
composer require guzzlehttp/guzzle
```

## Get a key

Create a free API key on your account page at https://checkdomainrating.com/account. It starts with `cdr_`.

A free key makes 25 requests a UTC day, with up to 100 domains in each. The monthly plan lifts the daily limit. See https://checkdomainrating.com/data for plans.

## Rate some domains

```php
use CheckDomainRating\Client;

$client = new Client(getenv('CHECKDOMAINRATING_API_KEY'));

$result = $client->rate([
    'example.com',
    'https://www.example.org/some/page',
    'shop.example.net:8080',
]);

foreach ($result as $row) {
    echo $row->input, ' => ', $row->domain, ' rating: ', $row->rating ?? 'none', PHP_EOL;
}

$result->toMap();          // ['example.com' => 62, 'example.org' => 48, ...]
$result->get('example.com'); // 62
$result->month;            // "2026-10", the monthly release used

$client->rating('example.com'); // 62
```

Each entry is cut down to its main domain first, so URLs, hostnames with ports and bare domains all work. A domain nothing links to gets 0. Only an entry that names no domain gets `null`.

You can also pass one string, with domains split by new lines, commas, spaces, tabs or semicolons:

```php
$client->rate(file_get_contents('domains.txt'));
```

### Long lists

Send as many as you like. The client splits the list into requests of 100 and puts the results back together in the order you sent them.

Each request of up to 100 domains counts as one of your daily requests.

## Limits

A free key gets these headers on every ratings call. The client reads them for you:

```php
$client->rate($domains);

$limit = $client->lastRateLimit(); // null for a paid key, which has no daily limit
$limit->remaining;                 // 24
$limit->resetsAt;                  // next midnight UTC
```

When a free key has used today's requests, you get a `DailyLimitReachedException`. The client does not wait and try again, because the count only starts again at midnight UTC. Any batches that finished first are kept:

```php
use CheckDomainRating\Exception\DailyLimitReachedException;

try {
    $result = $client->rate($bigList);
} catch (DailyLimitReachedException $e) {
    $done = $e->partialResult;          // the ratings you did get, or null
    $when = $e->rateLimit?->resetsAt;   // when you can start again
}
```

If you send too many requests in a short time, the API asks you to wait a few seconds. The client waits and tries again, twice by default. You can change that:

```php
$client = new Client($key, maxRetries: 3, maxRetryWait: 30);
```

If it still cannot get through, you get a `RateLimitedException` with `retryAfter` in seconds.

## Monthly data files (licence holders)

The monthly plan and the yearly licence include the data as Parquet files: about 248 million domains, about 24 GB each, with the columns `domain`, `rating`, `score`, `inbound_count` and `outbound_count`.

```php
$catalogue = $client->downloads();        // signed links valid for an hour
$catalogue = $client->downloads(86400);   // or up to a day

foreach ($catalogue as $file) {
    echo $file->month, ' ', $file->filename, ' ', $file->sizeBytes, PHP_EOL;
}

$latest = $client->latestDownload();
$path = $client->downloadTo($latest, '/data/ratings/', function (int $done, int $total) {
    printf("\r%.1f%%", $done / $total * 100);
});
```

`downloadTo()` streams the file to disk in small pieces, so it never fills your memory. It saves to a `.part` file first, checks the size and only then gives it the real name. It needs `allow_url_fopen` turned on.

The links expire. Call `downloads()` each time you need them instead of storing them.

A key without a licence gets a `SubscriptionRequiredException` from `downloads()`.

## Laravel

The service provider and facade are found by Laravel on their own. Add your key to `.env`:

```dotenv
CHECKDOMAINRATING_API_KEY=cdr_...
```

Then use the facade, or ask for the client in a constructor:

```php
use CheckDomainRating\Laravel\Facades\CheckDomainRating;

$rating = CheckDomainRating::rating('example.com');

public function __construct(private \CheckDomainRating\Client $ratings) {}
```

To change the retry settings, publish the config file:

```bash
php artisan vendor:publish --tag=checkdomainrating-config
```

## Your own HTTP client

Pass any PSR-18 client and PSR-17 factories, for example to set timeouts or a proxy:

```php
$http = new GuzzleHttp\Client(['timeout' => 20]);
$factory = new GuzzleHttp\Psr7\HttpFactory();

$client = new Client($key, $http, $factory, $factory);
```

## Errors

Every exception implements `CheckDomainRating\Exception\CheckDomainRatingException`.

| Exception | When |
|---|---|
| `AuthenticationException` | The key is missing or wrong (401) |
| `SubscriptionRequiredException` | `downloads()` without a licence (403) |
| `DailyLimitReachedException` | A free key has used today's requests (429) |
| `RateLimitedException` | Too many requests at once, even after waiting (429) |
| `ApiException` | Any other error. `errorCode` holds the reason, such as `too_many_domains` |
| `TransportException` | No response at all: network, DNS or TLS trouble |
| `DownloadException` | A data file could not be saved, or arrived the wrong size |

## Tests

The tests run in Docker, on PHP 8.1 and 8.4:

```bash
bin/test
```

## Links

- API documentation: https://checkdomainrating.com/en/domain-rating-api
- OpenAPI description: https://checkdomainrating.com/api/v1/openapi.json
- Help: hello@checkdomainrating.com

## Licence

MIT. Copyright (c) 2026 Two Phase, LLC. CheckDomainRating.com is operated by Two Phase, LLC.

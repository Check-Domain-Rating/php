<?php

declare(strict_types=1);

namespace CheckDomainRating\Tests;

use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Hands back queued responses (or a callback's) and keeps every request sent.
 */
final class FakeHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<ResponseInterface|\Throwable|callable(RequestInterface): ResponseInterface> */
    private array $queue = [];

    public function queue(ResponseInterface|\Throwable|callable ...$responses): self
    {
        array_push($this->queue, ...$responses);

        return $this;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    public static function json(int $status, array $body, array $headers = []): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'] + $headers, json_encode($body));
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue);
        if ($next === null) {
            throw new \LogicException('No response queued for ' . $request->getMethod() . ' ' . $request->getUri());
        }
        if ($next instanceof \Throwable) {
            throw $next;
        }
        if ($next instanceof ResponseInterface) {
            return $next;
        }

        return $next($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function body(int $index): array
    {
        return json_decode((string) $this->requests[$index]->getBody(), true);
    }
}

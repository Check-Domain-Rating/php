<?php

declare(strict_types=1);

namespace CheckDomainRating;

/**
 * Every data file a licence covers, newest first.
 *
 * @implements \IteratorAggregate<int, Download>
 */
final class Catalogue implements \IteratorAggregate, \Countable
{
    /**
     * @param list<Download> $downloads
     */
    public function __construct(
        public readonly ?\DateTimeImmutable $generatedAt,
        /** The monthly release the free checker is using now. */
        public readonly ?string $currentMonth,
        /** When the licence ends. */
        public readonly ?\DateTimeImmutable $subscriptionEndsAt,
        public readonly array $downloads,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function fromArray(array $body): self
    {
        $rows = is_array($body['downloads'] ?? null) ? $body['downloads'] : [];

        return new self(
            isset($body['generated_at']) ? new \DateTimeImmutable((string) $body['generated_at']) : null,
            isset($body['current_month']) ? (string) $body['current_month'] : null,
            isset($body['subscription_ends_at']) ? new \DateTimeImmutable((string) $body['subscription_ends_at']) : null,
            array_values(array_map(static fn (array $row): Download => Download::fromArray($row), $rows)),
        );
    }

    /**
     * The newest file, or null if there is none yet.
     */
    public function latest(): ?Download
    {
        return $this->downloads[0] ?? null;
    }

    /**
     * The file for one month ("2026-10"), or null.
     */
    public function forMonth(string $month): ?Download
    {
        foreach ($this->downloads as $download) {
            if ($download->month === $month) {
                return $download;
            }
        }

        return null;
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->downloads);
    }

    public function count(): int
    {
        return count($this->downloads);
    }
}

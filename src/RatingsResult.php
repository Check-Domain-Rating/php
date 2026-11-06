<?php

declare(strict_types=1);

namespace CheckDomainRating;

/**
 * Ratings for a list of domains, in the order they were sent.
 *
 * @implements \IteratorAggregate<int, Rating>
 */
final class RatingsResult implements \IteratorAggregate, \Countable
{
    /**
     * @param list<Rating> $ratings
     */
    public function __construct(
        /** When the (first) response was built. */
        public readonly ?\DateTimeImmutable $generatedAt,
        /** The monthly release the ratings come from, such as "2026-10". */
        public readonly ?string $month,
        public readonly array $ratings,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function fromArray(array $body): self
    {
        $rows = is_array($body['ratings'] ?? null) ? $body['ratings'] : [];

        return new self(
            self::date($body['generated_at'] ?? null),
            isset($body['month']) ? (string) $body['month'] : null,
            array_values(array_map(static fn (array $row): Rating => Rating::fromArray($row), $rows)),
        );
    }

    /**
     * An empty result, used before the first batch has come back.
     */
    public static function empty(): self
    {
        return new self(null, null, []);
    }

    /**
     * This result with another batch's ratings added on the end.
     */
    public function merge(self $next): self
    {
        return new self(
            $this->generatedAt ?? $next->generatedAt,
            $this->month ?? $next->month,
            [...$this->ratings, ...$next->ratings],
        );
    }

    /**
     * The rating for one domain or entry, or null if it is not in this result.
     */
    public function get(string $domainOrInput): ?int
    {
        $wanted = strtolower(trim($domainOrInput));
        foreach ($this->ratings as $rating) {
            if ($rating->input === $domainOrInput || ($rating->domain !== null && $rating->domain === $wanted)) {
                return $rating->rating;
            }
        }

        return null;
    }

    /**
     * Domain => rating. Entries that named no domain are left out.
     *
     * @return array<string, ?int>
     */
    public function toMap(): array
    {
        $map = [];
        foreach ($this->ratings as $rating) {
            if ($rating->domain !== null) {
                $map[$rating->domain] = $rating->rating;
            }
        }

        return $map;
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->ratings);
    }

    public function count(): int
    {
        return count($this->ratings);
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}

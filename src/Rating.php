<?php

declare(strict_types=1);

namespace CheckDomainRating;

/**
 * One line of a result: what you sent, the domain it named and its rating.
 */
final class Rating
{
    public function __construct(
        /** The entry you sent, exactly as sent. */
        public readonly string $input,
        /** The domain that entry named, or null if it named none. */
        public readonly ?string $domain,
        /** 0 to 100. A domain nothing links to is 0. Only an unreadable entry is null. */
        public readonly ?int $rating,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            (string) ($row['input'] ?? ''),
            isset($row['domain']) ? (string) $row['domain'] : null,
            isset($row['rating']) ? (int) $row['rating'] : null,
        );
    }

    /**
     * @return array{input: string, domain: ?string, rating: ?int}
     */
    public function toArray(): array
    {
        return ['input' => $this->input, 'domain' => $this->domain, 'rating' => $this->rating];
    }
}

<?php

declare(strict_types=1);

namespace CheckDomainRating;

/**
 * One monthly data file, with a signed link that stops working at urlExpiresAt.
 */
final class Download
{
    public function __construct(
        /** The month the file is named after, such as "2026-10". */
        public readonly string $month,
        /** What to save it as, such as "2026-10.parquet". */
        public readonly string $filename,
        /** The exact size, so you can check a download finished. */
        public readonly int $sizeBytes,
        /** How many domains (rows) the file has. */
        public readonly ?int $domainCount,
        /** The file's entity tag, for checking a copy you already hold. */
        public readonly ?string $etag,
        public readonly ?\DateTimeImmutable $computedAt,
        /** The signed link. Fetch it soon: it expires. */
        public readonly string $url,
        public readonly \DateTimeImmutable $urlExpiresAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            (string) ($row['month'] ?? ''),
            (string) ($row['filename'] ?? ''),
            (int) ($row['size_bytes'] ?? 0),
            isset($row['domain_count']) ? (int) $row['domain_count'] : null,
            isset($row['etag']) ? (string) $row['etag'] : null,
            isset($row['computed_at']) ? new \DateTimeImmutable((string) $row['computed_at']) : null,
            (string) ($row['url'] ?? ''),
            new \DateTimeImmutable((string) ($row['url_expires_at'] ?? 'now')),
        );
    }

    public function isExpired(?\DateTimeImmutable $now = null): bool
    {
        return ($now ?? new \DateTimeImmutable()) >= $this->urlExpiresAt;
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Types;

use Packman\Attributes\Api;
use Vaulter\Documents\Contracts\DocumentContent;
use Vaulter\Pdf\Support\CanonicalJson;

#[Api(since: '1.0')]
final readonly class PdfDocumentContent implements DocumentContent
{
    private string $serialized;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        private array $payload,
    ) {
        $this->serialized = CanonicalJson::encode($payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->payload;
    }

    public function contentHash(): string
    {
        return hash('sha256', $this->serialized);
    }

    public function sizeInBytes(): int
    {
        return strlen($this->serialized);
    }
}

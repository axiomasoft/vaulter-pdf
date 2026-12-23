<?php

declare(strict_types=1);

namespace Vaulter\Pdf;

final class PdfModule
{
    public const string KEY = 'vaulter/pdf';
    public const string FALLBACK_KEY = 'vaulter/pdf-preview';

    public function __construct(
        private readonly bool $enabled = true,
        private readonly bool $hostCompatible = true,
    ) {}

    public function isEnabled(): bool
    {
        return $this->enabled && $this->hostCompatible;
    }

    public function key(): string
    {
        return $this->isEnabled() ? self::KEY : self::FALLBACK_KEY;
    }

    /**
     * @return list<string>
     */
    public function handlerKeys(): array
    {
        return $this->isEnabled() ? [self::KEY] : [];
    }
}

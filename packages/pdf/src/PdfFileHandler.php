<?php

declare(strict_types=1);

namespace Vaulter\Pdf;

final class PdfFileHandler
{
    public const int PRIORITY = 100;

    public function key(): string
    {
        return PdfModule::KEY;
    }

    /**
     * Only route on canonical application/pdf MIME — never on extension alone.
     *
     * @return list<string>
     */
    public function mimeTypes(): array
    {
        return ['application/pdf'];
    }

    /**
     * @return list<string>
     */
    public function extensions(): array
    {
        return [];
    }

    public function priority(): int
    {
        return self::PRIORITY;
    }

    /**
     * @return array<string, mixed>
     */
    public function viewerProps(string $revision): array
    {
        return [
            'mode' => 'pdf',
            'revision' => $revision,
            'inline_safe' => true,
            'scripts' => false,
            'embedded_files' => false,
            'auto_actions' => false,
            'text_layer' => true,
            'search' => true,
            'outline' => true,
        ];
    }

    public function supportsMime(?string $canonicalMime): bool
    {
        return $canonicalMime !== null && strtolower($canonicalMime) === 'application/pdf';
    }
}

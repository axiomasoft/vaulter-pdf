<?php

declare(strict_types=1);

namespace Vaulter\Pdf;

use Packman\Attributes\Api;
use Vaulter\Drive\Contracts\Handlers\FileHandler;
use Vaulter\Drive\ValueObjects\Handlers\ContentCapabilities;
use Vaulter\Drive\ValueObjects\Handlers\FileDescriptor;
use Vaulter\Drive\ValueObjects\Handlers\ViewerDescriptor;

/**
 * Canonical Drive FileHandler for PDF documents (`vaulter/pdf`).
 * Routes strictly on canonical (server-sniffed) `application/pdf` MIME — never extension alone.
 */
#[Api(since: '1.0')]
final class PdfFileHandler implements FileHandler
{
    public const string KEY = 'vaulter/pdf';

    public const int PRIORITY = 100;

    public function key(): string
    {
        return self::KEY;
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
     * Deliberately empty to prevent extension-only routing of spoofed `.pdf` payloads.
     *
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

    public function capabilities(FileDescriptor $file): ContentCapabilities
    {
        if (!$this->supportsMime($file->canonicalMime())) {
            return ContentCapabilities::downloadOnly();
        }

        return new ContentCapabilities(
            editable: false,
            previewable: true,
            downloadable: true,
            thumbnailable: true,
            collaborative: false,
        );
    }

    public function viewer(FileDescriptor $file): ViewerDescriptor
    {
        return new ViewerDescriptor(
            key: self::KEY,
            props: $this->viewerProps($file->objectHash ?? '', (string) $file->nodeId),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function viewerProps(string $revision, ?string $nodeId = null): array
    {
        $props = [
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

        if ($nodeId !== null && $nodeId !== '') {
            $props['node_id'] = $nodeId;
        }

        return $props;
    }

    public function supportsMime(?string $canonicalMime): bool
    {
        return $canonicalMime !== null && strtolower($canonicalMime) === 'application/pdf';
    }
}

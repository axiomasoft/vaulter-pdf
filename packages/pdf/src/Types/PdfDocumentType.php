<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Types;

use Packman\Attributes\Api;
use Vaulter\Documents\Contracts\DocumentCodec;
use Vaulter\Documents\Contracts\DocumentContent;
use Vaulter\Documents\Contracts\DocumentType;
use Vaulter\Documents\Data\Types\DocumentFeatures;
use Vaulter\Documents\Data\Types\DocumentViewer;

#[Api(since: '1.0')]
final readonly class PdfDocumentType implements DocumentType
{
    public const string KEY = 'vaulter/pdf';

    public function __construct(
        private PdfDocumentCodec $pdfCodec,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'PDF Document';
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function codec(): DocumentCodec
    {
        return $this->pdfCodec;
    }

    public function defaultContent(): DocumentContent
    {
        return PdfDocumentCodec::blank();
    }

    public function viewer(): DocumentViewer
    {
        return new DocumentViewer(
            key: self::KEY,
            props: [
                'mode' => 'pdf',
                'inline_safe' => true,
                'scripts' => false,
                'embedded_files' => false,
                'auto_actions' => false,
                'text_layer' => true,
                'search' => true,
                'outline' => true,
            ],
        );
    }

    public function features(): DocumentFeatures
    {
        return new DocumentFeatures(
            editable: false,
            previewable: true,
            thumbnailable: true,
            downloadable: true,
        );
    }
}

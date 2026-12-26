<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Http;

use Packman\Attributes\Internal;
use Vaulter\Contracts\Routing\RouteLabelSource;

#[Internal]
final class PdfRouteLabelSource implements RouteLabelSource
{
    public function operations(): array
    {
        return [
            'vaulter.pdf.v1.documents.show' => 'pdf_document_show',
            'vaulter.pdf.v1.documents.stream' => 'pdf_document_stream',
            'vaulter.pdf.v1.layers.show' => 'pdf_layers_show',
            'vaulter.pdf.v1.layers.store' => 'pdf_layers_save',
            'vaulter.pdf.v1.layers.merge' => 'pdf_layers_merge',
            'vaulter.pdf.v1.exports.store' => 'pdf_exports_create',
            'vaulter.pdf.v1.exports.show' => 'pdf_exports_show',
        ];
    }

    public function operationPaths(): array
    {
        return [
            ['methods' => ['GET'], 'pattern' => 'documents/{id}', 'operation' => 'pdf_document_show'],
            ['methods' => ['GET'], 'pattern' => 'documents/{id}/stream', 'operation' => 'pdf_document_stream'],
            ['methods' => ['GET'], 'pattern' => 'documents/{id}/layers', 'operation' => 'pdf_layers_show'],
            ['methods' => ['POST'], 'pattern' => 'documents/{id}/layers', 'operation' => 'pdf_layers_save'],
            ['methods' => ['POST'], 'pattern' => 'documents/{id}/layers/merge', 'operation' => 'pdf_layers_merge'],
            ['methods' => ['POST'], 'pattern' => 'documents/{id}/exports', 'operation' => 'pdf_exports_create'],
            ['methods' => ['GET'], 'pattern' => 'documents/{id}/exports/{id}', 'operation' => 'pdf_exports_show'],
        ];
    }

    public function throttled(): array
    {
        return [
            'vaulter.pdf.v1.documents.stream' => 'pdf.stream',
            'vaulter.pdf.v1.layers.store' => 'pdf.layers.save',
            'vaulter.pdf.v1.layers.merge' => 'pdf.layers.merge',
            'vaulter.pdf.v1.exports.store' => 'pdf.exports.create',
        ];
    }
}

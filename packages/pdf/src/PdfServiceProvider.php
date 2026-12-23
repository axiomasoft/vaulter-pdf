<?php

declare(strict_types=1);

namespace Vaulter\Pdf;

final class PdfServiceProvider
{
    public function __construct(
        private readonly PdfModule $module = new PdfModule(),
    ) {}

    /**
     * @return list<class-string<PdfFileHandler>>
     */
    public function handlers(): array
    {
        return $this->module->isEnabled() ? [PdfFileHandler::class] : [];
    }

    /**
     * @return list<class-string>
     */
    public function operations(): array
    {
        return $this->module->isEnabled()
            ? [Operations\SavePdfLayer::class, Operations\ExportPdfCopy::class]
            : [];
    }
}

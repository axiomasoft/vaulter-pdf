<?php

declare(strict_types=1);

namespace Vaulter\Pdf;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Vaulter\Modules\ModuleBindings;
use Vaulter\Pdf\Operations\ApplyLayerMerge;
use Vaulter\Pdf\Operations\ExportPdfCopy;
use Vaulter\Pdf\Operations\SavePdfLayer;
use Vaulter\Pdf\Schema\PdfSchema;
use Vaulter\Pdf\Security\PdfAccessPolicy;
use Vaulter\Pdf\Services\PdfDocumentService;
use Vaulter\Pdf\Services\PdfPageSourceProvider;
use Vaulter\Pdf\Types\PdfDocumentCodec;
use Vaulter\Pdf\Types\PdfDocumentType;

final class PdfBindings implements ModuleBindings
{
    public function register(Application $app): void
    {
        self::bindScopedDefault($app, PdfSchema::class, PdfSchema::class);
        self::bindScopedDefault($app, PdfDocumentCodec::class, PdfDocumentCodec::class);
        self::bindScopedDefault($app, PdfDocumentType::class, PdfDocumentType::class);
        self::bindScopedDefault($app, PdfFileHandler::class, PdfFileHandler::class);
        self::bindScopedDefault($app, PdfAccessPolicy::class, PdfAccessPolicy::class);
        self::bindScopedDefault($app, SavePdfLayer::class, SavePdfLayer::class);
        self::bindScopedDefault($app, ApplyLayerMerge::class, ApplyLayerMerge::class);
        self::bindScopedDefault($app, ExportPdfCopy::class, ExportPdfCopy::class);
        self::bindScopedDefault($app, PdfDocumentService::class, PdfDocumentService::class);
        self::bindScopedDefault($app, PdfPageSourceProvider::class, PdfPageSourceProvider::class);

        $app->tag([PdfFileHandler::class], 'vaulter-drive.handlers');
        $app->tag([PdfFileHandler::class], 'vaulter.file_handlers');
    }

    public function boot(Application $app): void {}

    /**
     * @param class-string                              $contract
     * @param class-string|Closure(Application): object $concrete
     */
    private static function bindScopedDefault(Application $app, string $contract, string|Closure $concrete): void
    {
        if (!$app->bound($contract)) {
            $app->scoped($contract, $concrete);
        }
    }
}

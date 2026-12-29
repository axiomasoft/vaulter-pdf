<?php

declare(strict_types=1);

namespace Vaulter\Pdf;

use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Api;
use Vaulter\Modules\OffersModules;

/**
 * Vaulter PDF — registers the PDF document type, file handler, schema, and HTTP module with Vaulter's kernel.
 */
#[Api(since: '1.0')]
final class VaulterPdfServiceProvider extends ServiceProvider
{
    use OffersModules;

    #[Override]
    public function register(): void
    {
        if ($this->moduleProviderRegistered()) {
            return;
        }

        $this->mergeConfigFrom(dirname(__DIR__).'/config/vaulter-pdf.php', 'vaulter-pdf');
        $this->offerModule(PdfModule::class);
    }

    public function boot(): void
    {
        if ($this->moduleProviderBooted()) {
            return;
        }

        $this->markModuleProviderBooted();
    }
}

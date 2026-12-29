<?php

declare(strict_types=1);

namespace Vaulter\Pdf;

use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Api;
use Vaulter\Modules\OffersModules;

/**
 * Backwards-compatible alias provider extending Illuminate\Support\ServiceProvider.
 * Prefer {@see VaulterPdfServiceProvider} for new registrations.
 */
#[Api(since: '1.0')]
final class PdfServiceProvider extends ServiceProvider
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

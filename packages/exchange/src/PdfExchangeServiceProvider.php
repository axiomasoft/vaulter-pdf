<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Exchange;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Api;
use Vaulter\EditorPro\Contracts\DocumentPdfExporter;

/**
 * Registers QualifiedDocxPdfExporter for Vaulter Editor Pro only when explicitly enabled
 * by host configuration and the qualification manifest matches the runtime environment.
 *
 * Disabled by default (PF02).
 */
#[Api(since: '1.0')]
final class PdfExchangeServiceProvider extends ServiceProvider
{
    public const string CONFIG_KEY = 'vaulter-pdf-exchange';

    public const string CONTRACT_CLASS = DocumentPdfExporter::class;

    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/vaulter-pdf-exchange.php', self::CONFIG_KEY);
    }

    public function boot(): void
    {
        $rawConfig = $this->app->make(Repository::class)->get(self::CONFIG_KEY);
        if (!is_array($rawConfig)) {
            return;
        }

        /** @var array<string, mixed> $config */
        $config = $rawConfig;
        ExchangeQualificationLoader::bindIfQualified($this->app, $config);
    }

    /**
     * @param array<string, mixed>  $config
     * @param array<string, string> $fonts
     */
    public function shouldBind(
        array $config,
        ?RendererQualification $qualification,
        string $engineBuildSha256,
        string $templateSha256,
        array $fonts,
        ?string $locale = null,
    ): bool {
        return ExchangeQualificationLoader::shouldBind($config, $qualification, $engineBuildSha256, $templateSha256, $fonts, $locale);
    }
}

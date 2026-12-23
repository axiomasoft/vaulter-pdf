<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Exchange;

/**
 * Registers QualifiedDocxPdfExporter only when explicitly enabled by the host
 * and the qualification manifest matches the runtime environment.
 *
 * Disabled by default (PF02).
 */
final class PdfExchangeServiceProvider
{
    public const CONFIG_KEY = 'vaulter-pdf-exchange';

    public const CONTRACT_CLASS = 'Vaulter\\EditorPro\\Contracts\\DocumentPdfExporter';

    /**
     * @param  array<string, mixed>  $config
     */
    public function shouldBind(array $config, ?RendererQualification $qualification, string $engineBuildSha256, string $templateSha256, array $fonts): bool
    {
        if (($config['enabled'] ?? false) !== true || $qualification === null) {
            return false;
        }

        return $qualification->verify($engineBuildSha256, $templateSha256, $fonts) === [];
    }
}

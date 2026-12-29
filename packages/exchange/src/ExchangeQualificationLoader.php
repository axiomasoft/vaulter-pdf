<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Exchange;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use JsonException;
use Vaulter\EditorPro\Contracts\DocumentPdfExporter;
use Vaulter\EditorPro\Contracts\VerifiedDocumentPdfExporter;

/**
 * Loads and validates qualification config and binds QualifiedDocxPdfExporter when explicitly qualified.
 */
final class ExchangeQualificationLoader
{
    /**
     * @param array<string, mixed> $config
     */
    public static function bindIfQualified(Application $app, array $config): void
    {
        $qualification = self::qualification($config);
        $engineSha = is_string($config['engine_build_sha256'] ?? null) ? $config['engine_build_sha256'] : '';
        $templateSha = is_string($config['template_sha256'] ?? null) ? $config['template_sha256'] : '';
        $fonts = self::fonts($config['fonts'] ?? []);
        $locale = is_string($config['locale'] ?? null) && $config['locale'] !== '' ? $config['locale'] : null;

        if (!self::shouldBind($config, $qualification, $engineSha, $templateSha, $fonts, $locale) || $qualification === null) {
            return;
        }

        $converter = $config['converter'] ?? null;
        if (!$converter instanceof Closure) {
            return;
        }

        $reader = $config['reader'] ?? null;
        $readerClosure = $reader instanceof Closure ? $reader : null;

        $app->scoped(QualifiedDocxPdfExporter::class, static fn (): QualifiedDocxPdfExporter => new QualifiedDocxPdfExporter(
            qualification: $qualification,
            environmentEngineBuildSha256: $engineSha,
            environmentTemplateSha256: $templateSha,
            environmentFonts: $fonts,
            converter: $converter,
            reader: $readerClosure,
            environmentLocale: $locale,
        ));
        $app->scoped(DocumentPdfExporter::class, static fn (Application $app): DocumentPdfExporter => $app->make(QualifiedDocxPdfExporter::class));
        $app->scoped(VerifiedDocumentPdfExporter::class, static fn (Application $app): VerifiedDocumentPdfExporter => $app->make(QualifiedDocxPdfExporter::class));
    }

    /**
     * @param array<string, mixed>  $config
     * @param array<string, string> $fonts
     */
    public static function shouldBind(
        array $config,
        ?RendererQualification $qualification,
        string $engineBuildSha256,
        string $templateSha256,
        array $fonts,
        ?string $locale = null,
    ): bool {
        if (($config['enabled'] ?? false) !== true || $qualification === null) {
            return false;
        }

        return $qualification->verify($engineBuildSha256, $templateSha256, $fonts, $locale) === [];
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function qualification(array $config): ?RendererQualification
    {
        $configured = $config['qualification'] ?? null;
        if ($configured instanceof RendererQualification) {
            return $configured;
        }

        $profileId = is_string($config['profile_id'] ?? null) ? $config['profile_id'] : '';
        $manifestPath = is_string($config['manifest_path'] ?? null) ? $config['manifest_path'] : '';
        if ($profileId === '' || $manifestPath === '' || !is_file($manifestPath)) {
            return null;
        }

        $raw = file_get_contents($manifestPath);
        if ($raw === false) {
            return null;
        }

        try {
            /** @var mixed $manifest */
            $manifest = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($manifest)) {
            return null;
        }

        /** @var array<string, mixed> $manifest */
        return RendererQualification::fromManifest($manifest, $profileId);
    }

    /**
     * @return array<string, string>
     */
    public static function fonts(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $fonts = [];
        foreach ($raw as $family => $sha) {
            if (is_string($family) && is_string($sha)) {
                $fonts[$family] = $sha;
            }
        }

        return $fonts;
    }
}

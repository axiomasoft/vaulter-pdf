<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Exchange\Tests\Feature;

use RuntimeException;
use Vaulter\Pdf\Exchange\PdfExchangeServiceProvider;
use Vaulter\Pdf\Exchange\QualifiedDocxPdfExporter;
use Vaulter\Pdf\Exchange\RendererQualification;
use ZipArchive;

final class QualifiedDocxPdfExporterTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @return array<string, mixed>
     */
    public static function sampleManifest(): array
    {
        return [
            'schemaVersion' => '1.0',
            'engine' => [
                'name' => 'libreoffice-headless',
                'version' => '24.8.3',
                'buildSha256' => str_repeat('a', 64),
            ],
            'profiles' => [
                [
                    'id' => 'act-ru-v1',
                    'locale' => 'ru_RU',
                    'templateVersion' => 'act-template/1',
                    'templateSha256' => str_repeat('b', 64),
                    'fonts' => [
                        ['family' => 'DejaVu Sans', 'sha256' => str_repeat('c', 64)],
                    ],
                    'status' => 'qualified',
                    'corpusReference' => 'synthetic-act-pf02',
                ],
                [
                    'id' => 'real-template-e08',
                    'locale' => 'ru_RU',
                    'templateVersion' => 'e08-template/1',
                    'templateSha256' => str_repeat('d', 64),
                    'fonts' => [
                        ['family' => 'PT Serif', 'sha256' => str_repeat('e', 64)],
                    ],
                    'status' => 'pending_reference',
                ],
            ],
        ];
    }

    public static function makeMinimalDocx(string $text = 'Итого 12 345,67 ₽'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pf02-docx-');
        if ($path === false) {
            throw new RuntimeException('tempnam_failed');
        }

        try {
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            $zip->addFromString('word/document.xml', '<w:document><w:body><w:p><w:r><w:t>'.$text.'</w:t></w:r></w:p></w:body></w:document>');
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    public static function makeMinimalPdf(string $text = 'Итого 12 345,67 ₽'): string
    {
        return "%PDF-1.4\n1 0 obj<< /Type /Page >>endobj\n% {$text}\n%%EOF\n";
    }

    public static function verifyProviderDisabledByDefault(): bool
    {
        $provider = new PdfExchangeServiceProvider;
        $qualification = RendererQualification::fromManifest(self::sampleManifest(), 'act-ru-v1');

        return ! $provider->shouldBind(
            ['enabled' => false],
            $qualification,
            str_repeat('a', 64),
            str_repeat('b', 64),
            ['DejaVu Sans' => str_repeat('c', 64)],
        );
    }

    public static function verifySingleFontInvalidation(): bool
    {
        $qualification = RendererQualification::fromManifest(self::sampleManifest(), 'act-ru-v1');
        if ($qualification === null) {
            return false;
        }

        $exporter = new QualifiedDocxPdfExporter(
            qualification: $qualification,
            environmentEngineBuildSha256: str_repeat('a', 64),
            environmentTemplateSha256: str_repeat('b', 64),
            environmentFonts: ['DejaVu Sans' => str_repeat('f', 64)],
            converter: static fn (): string => self::makeMinimalPdf(),
        );

        return $exporter->converterVersion() === '' && $exporter->templateVersion() === '';
    }

    public function test_qualification_is_invalidated_by_a_font_change(): void
    {
        self::assertTrue(self::verifySingleFontInvalidation());
    }

    public function test_provider_requires_explicit_enablement(): void
    {
        self::assertTrue(self::verifyProviderDisabledByDefault());
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Exchange\Tests\Feature;

use Orchestra\Testbench\TestCase;
use RuntimeException;
use Vaulter\EditorPro\Contracts\DocumentPdfExporter;
use Vaulter\EditorPro\Contracts\PdfExportRequest;
use Vaulter\EditorPro\Contracts\PdfExportResult;
use Vaulter\EditorPro\Contracts\VerifiedDocumentPdfExporter;
use Vaulter\Pdf\Exchange\PdfExchangeServiceProvider;
use Vaulter\Pdf\Exchange\QualifiedDocxPdfExporter;
use Vaulter\Pdf\Exchange\RendererQualification;
use ZipArchive;

final class QualifiedDocxPdfExporterTest extends TestCase
{
    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [PdfExchangeServiceProvider::class];
    }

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

    /**
     * @param array<string, string> $entries
     */
    public static function makeZip(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pf02-docx-');
        if ($path === false) {
            throw new RuntimeException('tempnam_failed');
        }

        try {
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            foreach ($entries as $name => $content) {
                $zip->addFromString($name, $content);
            }
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    public static function makeMinimalDocx(string $text = 'Итого 12 345,67 ₽'): string
    {
        return self::makeZip([
            'word/document.xml' => '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'.$text.'</w:t></w:r></w:p></w:body></w:document>',
        ]);
    }

    public static function makeCompressedPdf(string $text = 'Итого 12 345,67 ₽'): string
    {
        $compressed = gzcompress("BT /F1 12 Tf 40 720 Td ({$text}) Tj ET");
        if (!is_string($compressed)) {
            throw new RuntimeException('gzcompress_failed');
        }
        $len = strlen($compressed);

        return "%PDF-1.7\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
            ."2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n"
            ."3 0 obj << /Type /Page /Parent 2 0 R /Contents 4 0 R >> endobj\n"
            ."4 0 obj << /Filter /FlateDecode /Length {$len} >>\nstream\n{$compressed}\nendstream\nendobj\n%%EOF\n";
    }

    public function test_provider_is_disabled_by_default_and_boots_cleanly_in_laravel(): void
    {
        self::assertFalse($this->app->bound(DocumentPdfExporter::class));

        $provider = new PdfExchangeServiceProvider($this->app);
        $qualification = RendererQualification::fromManifest(self::sampleManifest(), 'act-ru-v1');

        self::assertFalse($provider->shouldBind(
            ['enabled' => false],
            $qualification,
            str_repeat('a', 64),
            str_repeat('b', 64),
            ['DejaVu Sans' => str_repeat('c', 64)],
        ));
    }

    public function test_qualification_is_invalidated_by_a_font_change(): void
    {
        $qualification = RendererQualification::fromManifest(self::sampleManifest(), 'act-ru-v1');
        self::assertNotNull($qualification);

        $exporter = new QualifiedDocxPdfExporter(
            qualification: $qualification,
            environmentEngineBuildSha256: str_repeat('a', 64),
            environmentTemplateSha256: str_repeat('b', 64),
            environmentFonts: ['DejaVu Sans' => str_repeat('f', 64)],
            converter: static fn (): string => self::makeCompressedPdf(),
        );

        self::assertSame('', $exporter->converterVersion());
        self::assertSame('', $exporter->templateVersion());
    }

    public function test_implements_editor_pro_contract_and_verifies_flate_decode_pdf_streams(): void
    {
        $qualification = RendererQualification::fromManifest(self::sampleManifest(), 'act-ru-v1');
        self::assertNotNull($qualification);

        $exporter = new QualifiedDocxPdfExporter(
            qualification: $qualification,
            environmentEngineBuildSha256: str_repeat('a', 64),
            environmentTemplateSha256: str_repeat('b', 64),
            environmentFonts: ['DejaVu Sans' => str_repeat('c', 64)],
            converter: static fn (): string => self::makeCompressedPdf('Contract Total 12 345,67 RUB'),
            environmentLocale: 'ru_RU',
        );

        self::assertInstanceOf(DocumentPdfExporter::class, $exporter);
        self::assertInstanceOf(VerifiedDocumentPdfExporter::class, $exporter);

        $docx = self::makeMinimalDocx('Contract Total 12 345,67 RUB');
        $result = $exporter->export(new PdfExportRequest(
            sourceBytes: $docx,
            sourceFormat: 'docx',
            sourceSha256: hash('sha256', $docx),
            options: [
                'required_text' => 'Contract Total',
                'required_amount' => '12 345,67 RUB',
            ],
        ));

        self::assertInstanceOf(PdfExportResult::class, $result);
        self::assertSame(1, $result->pageCount);
        self::assertSame('act-ru-v1', $result->diagnostics['profile_id']);
        self::assertStringStartsWith('%PDF-', $result->bytes);
    }

    public function test_rejects_xxe_path_traversal_and_zip_bomb_containers_before_conversion(): void
    {
        $qualification = RendererQualification::fromManifest(self::sampleManifest(), 'act-ru-v1');
        self::assertNotNull($qualification);

        $converterCalled = false;
        $exporter = new QualifiedDocxPdfExporter(
            qualification: $qualification,
            environmentEngineBuildSha256: str_repeat('a', 64),
            environmentTemplateSha256: str_repeat('b', 64),
            environmentFonts: ['DejaVu Sans' => str_repeat('c', 64)],
            converter: static function () use (&$converterCalled): string {
                $converterCalled = true;

                return self::makeCompressedPdf();
            },
        );

        // XXE payload
        $xxeDocx = self::makeZip([
            'word/document.xml' => '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><w:document>&xxe;</w:document>',
        ]);
        try {
            $exporter->export(new PdfExportRequest($xxeDocx, 'docx', hash('sha256', $xxeDocx)));
            self::fail('Expected XXE container rejection.');
        } catch (RuntimeException $e) {
            self::assertSame('unsafe_docx_xxe_detected', $e->getMessage());
        }

        // Path traversal payload
        $traversalDocx = self::makeZip([
            'word/document.xml' => '<w:document/>',
            '../evil.txt' => 'escape',
        ]);
        try {
            $exporter->export(new PdfExportRequest($traversalDocx, 'docx', hash('sha256', $traversalDocx)));
            self::fail('Expected path traversal rejection.');
        } catch (RuntimeException $e) {
            self::assertSame('unsafe_docx_entry_path', $e->getMessage());
        }

        // Zip bomb high-compression ratio (> 100x)
        $bombDocx = self::makeZip([
            'word/document.xml' => '<w:document/>',
            'word/padding.bin' => str_repeat('0', 2 * 1024 * 1024),
        ]);
        try {
            $exporter->export(new PdfExportRequest($bombDocx, 'docx', hash('sha256', $bombDocx)));
            self::fail('Expected zip bomb rejection.');
        } catch (RuntimeException $e) {
            self::assertSame('docx_compression_ratio_limit_exceeded', $e->getMessage());
        }

        self::assertFalse($converterCalled);
    }
}

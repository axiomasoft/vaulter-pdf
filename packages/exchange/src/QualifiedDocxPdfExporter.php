<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Exchange;

use Closure;
use RuntimeException;
use ZipArchive;

/**
 * Qualified DOCX-to-PDF exporter enforcing qualification manifests,
 * container/digest checks, isolated temp directories, and independent PDF verification.
 *
 * Disabled by default; bind to DocumentPdfExporter::class only after host qualification.
 */
final class QualifiedDocxPdfExporter
{
    public const MAX_INPUT_BYTES = 50 * 1024 * 1024;

    public const MAX_OUTPUT_BYTES = 50 * 1024 * 1024;

    /** @var list<string> */
    private const ALLOWED_OPTIONS = [
        'title',
        'projection',
        'resolved_sources',
        'locale',
        'required_text',
        'required_amount',
        'timeout_seconds',
    ];

    /**
     * @param  array<string, string>  $environmentFonts
     * @param  Closure(string $workDir, string $docxPath, string $profileId, array<string, mixed> $options): string  $converter
     * @param  (Closure(string $pdfBytes): array{pageCount: int, text: string, openable: bool})|null  $reader
     */
    public function __construct(
        private readonly RendererQualification $qualification,
        private readonly string $environmentEngineBuildSha256,
        private readonly string $environmentTemplateSha256,
        private readonly array $environmentFonts,
        private readonly Closure $converter,
        private readonly ?Closure $reader = null,
        private readonly ?string $environmentLocale = null,
        private readonly int $maxInputBytes = self::MAX_INPUT_BYTES,
        private readonly int $maxOutputBytes = self::MAX_OUTPUT_BYTES,
    ) {}

    public function converterVersion(): string
    {
        return $this->qualification->converterVersionFor(
            $this->environmentEngineBuildSha256,
            $this->environmentTemplateSha256,
            $this->environmentFonts,
            $this->environmentLocale,
        );
    }

    public function templateVersion(): string
    {
        return $this->qualification->templateVersionFor(
            $this->environmentEngineBuildSha256,
            $this->environmentTemplateSha256,
            $this->environmentFonts,
            $this->environmentLocale,
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{bytes: string, sha256: string, pageCount: int, diagnostics: array<string, mixed>}
     */
    public function exportBytes(
        string $sourceBytes,
        string $sourceFormat,
        string $sourceSha256,
        array $options = [],
    ): array {
        if ($this->converterVersion() === '' || $this->templateVersion() === '') {
            throw new RuntimeException('renderer_qualification_suspended');
        }

        if ($sourceFormat !== 'docx') {
            throw new RuntimeException('unsupported_source_format');
        }

        $inputSize = strlen($sourceBytes);
        if ($inputSize === 0 || $inputSize > $this->maxInputBytes) {
            throw new RuntimeException('invalid_source_size');
        }

        if (! hash_equals(hash('sha256', $sourceBytes), strtolower($sourceSha256))) {
            throw new RuntimeException('source_digest_mismatch');
        }

        foreach (array_keys($options) as $key) {
            if (! in_array($key, self::ALLOWED_OPTIONS, true)) {
                throw new RuntimeException('disallowed_export_option:'.$key);
            }
        }

        $workDir = sys_get_temp_dir().'/vaulter-pdf-'.bin2hex(random_bytes(8));
        if (! mkdir($workDir, 0700, true) && ! is_dir($workDir)) {
            throw new RuntimeException('temp_dir_create_failed');
        }

        $docxPath = $workDir.'/input.docx';
        try {
            file_put_contents($docxPath, $sourceBytes);
            $this->assertValidDocxContainer($docxPath);

            $pdfBytes = ($this->converter)($workDir, $docxPath, $this->qualification->profileId, $options);

            return $this->verifyPdfOutput($pdfBytes, $sourceSha256, $options);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    private function assertValidDocxContainer(string $docxPath): void
    {
        if (! class_exists(ZipArchive::class)) {
            return;
        }

        $zip = new ZipArchive;
        if ($zip->open($docxPath) !== true) {
            throw new RuntimeException('invalid_docx_container');
        }

        try {
            if ($zip->locateName('word/document.xml') === false) {
                throw new RuntimeException('missing_word_document_xml');
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{bytes: string, sha256: string, pageCount: int, diagnostics: array<string, mixed>}
     */
    private function verifyPdfOutput(string $pdfBytes, string $sourceSha256, array $options): array
    {
        if (strlen($pdfBytes) === 0 || strlen($pdfBytes) > $this->maxOutputBytes) {
            throw new RuntimeException('invalid_pdf_size');
        }

        if (! str_starts_with($pdfBytes, '%PDF-') || ! str_ends_with(rtrim($pdfBytes), '%%EOF')) {
            throw new RuntimeException('invalid_pdf_markers');
        }

        $pageCount = 0;
        $text = '';
        $openable = true;

        if ($this->reader !== null) {
            $parsed = ($this->reader)($pdfBytes);
            $openable = (bool) ($parsed['openable'] ?? false);
            $pageCount = (int) ($parsed['pageCount'] ?? 0);
            $text = (string) ($parsed['text'] ?? '');
        } else {
            $pageCount = preg_match_all('/\/Type\s*\/Page\b(?!s)/', $pdfBytes);
            $text = $pdfBytes;
        }

        if (! $openable) {
            throw new RuntimeException('pdf_unopenable');
        }

        if ($pageCount <= 0) {
            throw new RuntimeException('pdf_zero_pages');
        }

        $requiredText = is_string($options['required_text'] ?? null) ? $options['required_text'] : null;
        if ($requiredText !== null && $requiredText !== '' && ! str_contains($text, $requiredText)) {
            throw new RuntimeException('pdf_missing_required_text');
        }

        $requiredAmount = is_string($options['required_amount'] ?? null) ? $options['required_amount'] : null;
        if ($requiredAmount !== null && $requiredAmount !== '' && ! str_contains($text, $requiredAmount)) {
            throw new RuntimeException('pdf_missing_required_amount');
        }

        return [
            'bytes' => $pdfBytes,
            'sha256' => hash('sha256', $pdfBytes),
            'pageCount' => $pageCount,
            'diagnostics' => [
                'profile_id' => $this->qualification->profileId,
                'converter_version' => $this->converterVersion(),
                'template_version' => $this->templateVersion(),
                'source_docx_sha256' => $sourceSha256,
                'page_count' => $pageCount,
            ],
        ];
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $dir.'/'.$item;
                if (is_dir($path)) {
                    $this->removeDirectory($path);
                } else {
                    @unlink($path);
                }
            }
        }

        @rmdir($dir);
    }
}

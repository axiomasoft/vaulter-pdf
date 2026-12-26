<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Exchange;

use Closure;
use Packman\Attributes\Api;
use RuntimeException;
use Vaulter\EditorPro\Contracts\PdfExportRequest;
use Vaulter\EditorPro\Contracts\PdfExportResult;
use Vaulter\EditorPro\Contracts\VerifiedDocumentPdfExporter;

/**
 * Qualified DOCX-to-PDF exporter implementing Vaulter Editor Pro's VerifiedDocumentPdfExporter / DocumentPdfExporter.
 * Enforces qualification manifests, strict ZIP/OOXML container guards, isolated 0700/0600 temp files,
 * and FlateDecode-aware independent PDF verification.
 *
 * Disabled by default; bind to DocumentPdfExporter::class only after host qualification.
 */
#[Api(since: '1.0')]
final class QualifiedDocxPdfExporter implements VerifiedDocumentPdfExporter
{
    public const int MAX_INPUT_BYTES = 50 * 1024 * 1024;

    public const int MAX_OUTPUT_BYTES = 50 * 1024 * 1024;

    public const int MAX_INFLATED_STREAM_BYTES = 8 * 1024 * 1024;

    public const int MAX_TOTAL_INFLATED_BYTES = 32 * 1024 * 1024;

    /** @var list<string> */
    private const array ALLOWED_OPTIONS = [
        'title',
        'projection',
        'resolved_sources',
        'locale',
        'required_text',
        'required_amount',
        'timeout_seconds',
    ];

    /**
     * @param array<string, string>                                                       $environmentFonts
     * @param Closure(string, string, string, array<string, mixed>): string               $converter
     * @param (Closure(string): array{pageCount: int, text: string, openable: bool})|null $reader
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
        private readonly DocxContainerGuard $containerGuard = new DocxContainerGuard,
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

    public function export(PdfExportRequest $request): PdfExportResult
    {
        $exported = $this->exportBytes(
            sourceBytes: $request->sourceBytes,
            sourceFormat: $request->sourceFormat,
            sourceSha256: $request->sourceSha256,
            options: $request->options,
        );

        return new PdfExportResult(
            bytes: $exported['bytes'],
            sha256: $exported['sha256'],
            pageCount: $exported['pageCount'],
            diagnostics: $exported['diagnostics'],
        );
    }

    /**
     * @param  array<string, mixed>                                                                    $options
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

        if (!hash_equals(hash('sha256', $sourceBytes), strtolower($sourceSha256))) {
            throw new RuntimeException('source_digest_mismatch');
        }

        foreach (array_keys($options) as $key) {
            if (!in_array($key, self::ALLOWED_OPTIONS, true)) {
                throw new RuntimeException('disallowed_export_option:'.$key);
            }
        }

        $workDir = sys_get_temp_dir().'/vaulter-pdf-'.bin2hex(random_bytes(8));
        if (!mkdir($workDir, 0700, true) && !is_dir($workDir)) {
            throw new RuntimeException('temp_dir_create_failed');
        }

        $docxPath = $workDir.'/input.docx';

        try {
            $written = file_put_contents($docxPath, $sourceBytes);
            if ($written === false || $written !== $inputSize) {
                throw new RuntimeException('temp_docx_write_failed');
            }
            @chmod($docxPath, 0600);

            $this->containerGuard->assertSafePath($docxPath);

            $pdfBytes = ($this->converter)($workDir, $docxPath, $this->qualification->profileId, $options);

            return $this->verifyPdfOutput($pdfBytes, $sourceSha256, $options);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    /**
     * @param  array<string, mixed>                                                                    $options
     * @return array{bytes: string, sha256: string, pageCount: int, diagnostics: array<string, mixed>}
     */
    private function verifyPdfOutput(string $pdfBytes, string $sourceSha256, array $options): array
    {
        if ($pdfBytes === '' || strlen($pdfBytes) > $this->maxOutputBytes) {
            throw new RuntimeException('invalid_pdf_size');
        }

        if (!str_starts_with($pdfBytes, '%PDF-') || !str_ends_with(rtrim($pdfBytes), '%%EOF')) {
            throw new RuntimeException('invalid_pdf_markers');
        }

        $pageCount = 0;
        $text = '';
        $openable = true;

        if ($this->reader !== null) {
            $parsed = ($this->reader)($pdfBytes);
            $openable = $parsed['openable'];
            $pageCount = $parsed['pageCount'];
            $text = $parsed['text'];
        } else {
            $matched = preg_match_all('/\/Type\s*\/Page\b(?!s)/', $pdfBytes);
            $pageCount = is_int($matched) ? $matched : 0;
            $text = $this->extractSearchableText($pdfBytes);
        }

        if (!$openable) {
            throw new RuntimeException('pdf_unopenable');
        }

        if ($pageCount <= 0) {
            throw new RuntimeException('pdf_zero_pages');
        }

        $requiredText = is_string($options['required_text'] ?? null) ? $options['required_text'] : null;
        if ($requiredText !== null && $requiredText !== '' && !str_contains($text, $requiredText)) {
            throw new RuntimeException('pdf_missing_required_text');
        }

        $requiredAmount = is_string($options['required_amount'] ?? null) ? $options['required_amount'] : null;
        if ($requiredAmount !== null && $requiredAmount !== '' && !str_contains($text, $requiredAmount)) {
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

    /**
     * Extract text from both FlateDecode-compressed and uncompressed PDF streams under strict budgets.
     */
    private function extractSearchableText(string $pdfBytes): string
    {
        $chunks = [];
        $totalInflated = 0;

        $matched = preg_match_all('/<<(.*?)>>\s*stream\r?\n(.*?)\r?\nendstream/s', $pdfBytes, $matches, PREG_SET_ORDER);
        if (is_int($matched) && $matched > 0) {
            foreach ($matches as $match) {
                $dict = $match[1];
                $rawStream = $match[2];

                if (preg_match('/\/Filter\s*(?:\[\s*)?\/FlateDecode\b/', $dict) === 1) {
                    $inflated = $this->safeInflate($rawStream);
                    if ($inflated === null) {
                        continue;
                    }
                    $streamBody = $inflated;
                } else {
                    if (strlen($rawStream) > self::MAX_INFLATED_STREAM_BYTES) {
                        continue;
                    }
                    $streamBody = $rawStream;
                }

                $totalInflated += strlen($streamBody);
                if ($totalInflated > self::MAX_TOTAL_INFLATED_BYTES) {
                    break;
                }

                $decoded = $this->extractPdfStringTokens($streamBody);
                $chunks[] = $decoded !== '' ? $decoded : $streamBody;
            }
        }

        // Also include uncompressed literal strings or comments for minimal synthetic PDFs without streams.
        $chunks[] = $this->extractPdfStringTokens($pdfBytes);
        $chunks[] = $pdfBytes;

        return implode("\n", array_filter($chunks, static fn (string $s): bool => $s !== ''));
    }

    private function safeInflate(string $compressed): ?string
    {
        if ($compressed === '') {
            return '';
        }

        $inflated = @gzuncompress($compressed, self::MAX_INFLATED_STREAM_BYTES);
        if (is_string($inflated)) {
            return $inflated;
        }

        $inflated = @gzinflate($compressed, self::MAX_INFLATED_STREAM_BYTES);

        return is_string($inflated) ? $inflated : null;
    }

    private function extractPdfStringTokens(string $stream): string
    {
        $parts = [];
        if (preg_match_all('/\(([^()\\\\]*(?:\\\\.[^()\\\\]*)*)\)\s*(?:Tj|\'|\")/', $stream, $tj) > 0) {
            foreach ($tj[1] as $literal) {
                $parts[] = str_replace(
                    ['\\n', '\\r', '\\t', '\\(', '\\)', '\\\\'],
                    ["\n", "\r", "\t", '(', ')', '\\'],
                    $literal,
                );
            }
        }
        if (preg_match_all('/\[(.*?)\]\s*TJ/s', $stream, $tjArr) > 0) {
            foreach ($tjArr[1] as $body) {
                if (preg_match_all('/\(([^()\\\\]*(?:\\\\.[^()\\\\]*)*)\)/', $body, $items) > 0) {
                    $joined = '';
                    foreach ($items[1] as $item) {
                        $joined .= str_replace(
                            ['\\n', '\\r', '\\t', '\\(', '\\)', '\\\\'],
                            ["\n", "\r", "\t", '(', ')', '\\'],
                            $item,
                        );
                    }
                    if ($joined !== '') {
                        $parts[] = $joined;
                    }
                }
            }
        }

        return implode("\n", $parts);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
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

<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Support;

final class PdfBinaryInspector
{
    public const int MAX_DECOMPRESSED_STREAM_BYTES = 8 * 1024 * 1024;

    public const int MAX_TOTAL_DECOMPRESSED_BYTES = 32 * 1024 * 1024;

    public static function isPdf(string $bytes): bool
    {
        return str_starts_with($bytes, '%PDF-') && str_contains($bytes, '%%EOF');
    }

    public static function countPages(string $bytes): int
    {
        if (!self::isPdf($bytes)) {
            return 0;
        }

        $count = preg_match_all('/\/Type\s*\/Page\b(?!s)/', $bytes);

        return is_int($count) ? $count : 0;
    }

    public static function hasDigitalSignature(string $bytes): bool
    {
        if (!self::isPdf($bytes)) {
            return false;
        }

        return preg_match('/\/Type\s*\/Sig\b/', $bytes) === 1
            || preg_match('/\/ByteRange\s*\[/', $bytes) === 1
            || preg_match('/\/FT\s*\/Sig\b/', $bytes) === 1;
    }

    /**
     * Extract readable text chunks per page from a PDF binary, decompressing FlateDecode streams
     * under strict memory budgets. Never invokes external OCR.
     *
     * @return array<int, string> 1-indexed page number => extracted text
     */
    public static function extractPageTexts(string $bytes): array
    {
        if (!self::isPdf($bytes)) {
            return [];
        }

        $pageCount = max(1, self::countPages($bytes));
        $streams = self::decodeContentStreams($bytes);
        $pages = [];

        foreach ($streams as $idx => $content) {
            $pageNumber = min($idx + 1, $pageCount);
            $text = self::extractTextOperators($content);
            if ($text === '') {
                continue;
            }
            $pages[$pageNumber] = isset($pages[$pageNumber])
                ? $pages[$pageNumber]."\n".$text
                : $text;
        }

        if ($pages === []) {
            $fallback = self::extractTextOperators($bytes);
            if ($fallback !== '') {
                $pages[1] = $fallback;
            }
        }

        for ($p = 1; $p <= $pageCount; $p++) {
            $pages[$p] ??= '';
        }
        ksort($pages);

        return $pages;
    }

    /**
     * Decompress all FlateDecode streams and collect uncompressed streams up to bounded budgets.
     *
     * @return list<string>
     */
    public static function decodeContentStreams(string $bytes): array
    {
        $matched = preg_match_all('/<<(.*?)>>\s*stream\r?\n(.*?)\r?\nendstream/s', $bytes, $matches, PREG_SET_ORDER);
        if (!is_int($matched) || $matched === 0) {
            return [];
        }

        $decoded = [];
        $totalBytes = 0;

        foreach ($matches as $match) {
            $dict = $match[1];
            $rawStream = $match[2];

            if (preg_match('/\/Filter\s*(?:\[\s*)?\/FlateDecode\b/', $dict) === 1) {
                $inflated = self::safeInflate($rawStream);
                if ($inflated === null) {
                    continue;
                }
                $streamText = $inflated;
            } else {
                if (strlen($rawStream) > self::MAX_DECOMPRESSED_STREAM_BYTES) {
                    continue;
                }
                $streamText = $rawStream;
            }

            $totalBytes += strlen($streamText);
            if ($totalBytes > self::MAX_TOTAL_DECOMPRESSED_BYTES) {
                break;
            }

            $decoded[] = $streamText;
        }

        return $decoded;
    }

    /**
     * Build a clean, standards-compliant derived PDF-1.7 document from extracted or annotated content,
     * stripping prior digital signatures so the original signed PDF remains untouched.
     *
     * @param list<string> $pageLines
     */
    public static function buildDerivedPdf(array $pageLines, string $title = 'Vaulter PDF Copy'): string
    {
        $pages = $pageLines !== [] ? $pageLines : [''];
        $objects = [];

        // Object 1: Catalog, Object 2: Pages, Object 3: Font
        $objects[1] = '';
        $objects[2] = '';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';

        $pageObjectIds = [];
        $nextId = 4;

        foreach ($pages as $line) {
            $contentId = $nextId++;
            $pageId = $nextId++;

            $escaped = self::escapePdfLiteral($line);
            $stream = "BT\n/F1 11 Tf\n50 760 Td\n({$escaped}) Tj\nET\n";
            $len = strlen($stream);
            $objects[$contentId] = "<< /Length {$len} >>\nstream\n{$stream}endstream";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents {$contentId} 0 R >>";
            $pageObjectIds[] = $pageId;
        }

        $infoId = $nextId++;
        $escapedTitle = self::escapePdfLiteral($title);
        $objects[$infoId] = "<< /Title ({$escapedTitle}) /Producer (Vaulter PDF 1.0) >>";

        $kids = implode(' ', array_map(static fn (int $id): string => $id.' 0 R', $pageObjectIds));
        $count = count($pageObjectIds);
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = "<< /Type /Pages /Kids [{$kids}] /Count {$count} >>";

        ksort($objects);

        $pdf = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $totalObjects = count($objects) + 1;
        $pdf .= "xref\n0 {$totalObjects}\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i < $totalObjects; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size {$totalObjects} /Root 1 0 R /Info {$infoId} 0 R >>\n";
        $pdf .= "startxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    private static function safeInflate(string $compressed): ?string
    {
        if ($compressed === '') {
            return '';
        }

        $inflated = @gzuncompress($compressed, self::MAX_DECOMPRESSED_STREAM_BYTES);
        if (is_string($inflated)) {
            return $inflated;
        }

        $inflated = @gzinflate($compressed, self::MAX_DECOMPRESSED_STREAM_BYTES);

        return is_string($inflated) ? $inflated : null;
    }

    private static function extractTextOperators(string $stream): string
    {
        $parts = [];

        if (preg_match_all('/\(([^()\\\\]*(?:\\\\.[^()\\\\]*)*)\)\s*Tj/', $stream, $tjMatches) > 0) {
            foreach ($tjMatches[1] as $literal) {
                $parts[] = self::unescapePdfLiteral($literal);
            }
        }

        if (preg_match_all('/\[(.*?)\]\s*TJ/s', $stream, $tjArrayMatches) > 0) {
            foreach ($tjArrayMatches[1] as $arrayBody) {
                if (preg_match_all('/\(([^()\\\\]*(?:\\\\.[^()\\\\]*)*)\)/', $arrayBody, $items) > 0) {
                    $line = '';
                    foreach ($items[1] as $item) {
                        $line .= self::unescapePdfLiteral($item);
                    }
                    if ($line !== '') {
                        $parts[] = $line;
                    }
                }
            }
        }

        return trim(implode("\n", $parts));
    }

    private static function unescapePdfLiteral(string $literal): string
    {
        return str_replace(
            ['\\n', '\\r', '\\t', '\\(', '\\)', '\\\\'],
            ["\n", "\r", "\t", '(', ')', '\\'],
            $literal,
        );
    }

    private static function escapePdfLiteral(string $value): string
    {
        $sanitized = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', ' ', $value);
        $clean = is_string($sanitized) ? $sanitized : '';

        return str_replace(
            ['\\', '(', ')', "\r", "\n"],
            ['\\\\', '\\(', '\\)', ' ', ' '],
            $clean,
        );
    }
}

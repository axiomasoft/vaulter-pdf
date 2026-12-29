<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Exchange;

use LibXMLError;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Bounded ZIP/OOXML security guard for DOCX containers prior to PDF conversion.
 * Fails closed when ext-zip is absent; rejects ZIP bombs, high compression ratios,
 * path traversal, symlinks, duplicate entries, XXE/DTD/ENTITY/XInclude, and disallowed external rels.
 */
final class DocxContainerGuard
{
    public const int MAX_ENTRIES = 2_000;

    public const int MAX_ENTRY_BYTES = 50 * 1024 * 1024;

    public const int MAX_TOTAL_BYTES = 150 * 1024 * 1024;

    public const int MAX_RATIO = 100;

    public const int MAX_RELS_BYTES = 256 * 1024;

    private const int S_IFMT = 0170000;

    private const int S_IFREG = 0100000;

    private const int S_IFDIR = 0040000;

    private const int S_IFLNK = 0120000;

    private const string XINCLUDE_NS = 'http://www.w3.org/2001/XInclude';

    /** @var list<string> */
    private const array HYPERLINK_REL_TYPES = [
        'http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink',
        'http://purl.oclc.org/ooxml/officeDocument/relationships/hyperlink',
    ];

    public function __construct(
        private readonly int $maxEntries = self::MAX_ENTRIES,
        private readonly int $maxEntryBytes = self::MAX_ENTRY_BYTES,
        private readonly int $maxTotalBytes = self::MAX_TOTAL_BYTES,
        private readonly int $maxRatio = self::MAX_RATIO,
    ) {}

    public function assertSafePath(string $docxPath): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('zip_extension_missing');
        }

        $zip = new ZipArchive;
        if ($zip->open($docxPath, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('invalid_docx_container');
        }

        try {
            $this->inspectArchive($zip);
        } finally {
            $zip->close();
        }
    }

    private function inspectArchive(ZipArchive $zip): void
    {
        $count = $zip->numFiles;
        if ($count <= 0) {
            throw new RuntimeException('invalid_docx_container');
        }
        if ($count > $this->maxEntries) {
            throw new RuntimeException('docx_too_many_entries');
        }

        $seen = [];
        $entries = [];
        $declaredTotal = 0;
        $hasDocumentXml = false;

        for ($i = 0; $i < $count; $i++) {
            $stat = $zip->statIndex($i, ZipArchive::FL_ENC_RAW);
            if (!is_array($stat)) {
                throw new RuntimeException('invalid_docx_entry_header');
            }

            $rawName = $stat['name'];
            $this->assertSafeName($rawName, $seen);
            $this->assertSafeExternalAttrs($zip, $i);

            $size = $stat['size'];
            $compSize = $stat['comp_size'];
            if ($size < 0 || $compSize < 0 || $size > $this->maxEntryBytes) {
                throw new RuntimeException('docx_entry_size_limit_exceeded');
            }

            $declaredTotal += $size;
            if ($declaredTotal > $this->maxTotalBytes) {
                throw new RuntimeException('docx_total_size_limit_exceeded');
            }

            if ($size > 0 && ($compSize === 0 || ($size / $compSize) > $this->maxRatio)) {
                throw new RuntimeException('docx_compression_ratio_limit_exceeded');
            }

            if (str_ends_with($rawName, '/')) {
                continue;
            }

            $lower = strtolower($rawName);
            if ($lower === 'word/document.xml') {
                $hasDocumentXml = true;
            }

            $isRels = str_ends_with($lower, '.rels');
            $isXml = str_ends_with($lower, '.xml');
            if ($isRels && $size > self::MAX_RELS_BYTES) {
                throw new RuntimeException('docx_oversized_rels');
            }

            $entries[$i] = [$rawName, $size, $isRels, $isXml];
        }

        if (!$hasDocumentXml) {
            throw new RuntimeException('missing_word_document_xml');
        }

        $actualTotal = 0;
        foreach ($entries as $i => [$rawName, $size, $isRels, $isXml]) {
            $remaining = $this->maxTotalBytes - $actualTotal;
            $content = $this->readBoundedEntry($zip, $i, $size, $remaining);
            $actualTotal += strlen($content);

            if ($isXml || $isRels) {
                $this->inspectXml($content, $isRels);
            }
        }
    }

    /**
     * @param array<string, true> $seen
     */
    private function assertSafeName(string $name, array &$seen): void
    {
        if ($name === '' || str_contains($name, "\0") || !mb_check_encoding($name, 'UTF-8')) {
            throw new RuntimeException('invalid_docx_entry_name');
        }

        if (str_starts_with($name, '/')
            || str_contains($name, '\\')
            || preg_match('/^[A-Za-z]:/', $name) === 1
            || preg_match('#(?:^|/)\.\.(?:/|$)#', $name) === 1) {
            throw new RuntimeException('unsafe_docx_entry_path');
        }

        $key = strtolower(rtrim($name, '/'));
        if ($key === '' || isset($seen[$key])) {
            throw new RuntimeException('duplicate_docx_entry_name');
        }
        $seen[$key] = true;
    }

    private function assertSafeExternalAttrs(ZipArchive $zip, int $index): void
    {
        $opsys = 0;
        $attr = 0;
        if (!$zip->getExternalAttributesIndex($index, $opsys, $attr) || !is_int($attr)) {
            return;
        }

        $mode = ($attr >> 16) & self::S_IFMT;
        if ($mode === self::S_IFLNK) {
            throw new RuntimeException('unsafe_docx_symlink_entry');
        }
        if (!in_array($mode, [0, self::S_IFREG, self::S_IFDIR], true)) {
            throw new RuntimeException('unsafe_docx_special_entry');
        }
    }

    private function readBoundedEntry(ZipArchive $zip, int $index, int $expectedSize, int $remainingTotal): string
    {
        $stream = $zip->getStreamIndex($index);
        if (!is_resource($stream)) {
            throw new RuntimeException('unreadable_docx_entry');
        }

        $buf = '';
        $received = 0;

        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65_536);
                if ($chunk === false) {
                    throw new RuntimeException('corrupt_docx_stream');
                }
                if ($chunk === '') {
                    continue;
                }
                $received += strlen($chunk);
                if ($received > $expectedSize || $received > $this->maxEntryBytes || $received > $remainingTotal) {
                    throw new RuntimeException('docx_zip_bomb_overflow');
                }
                $buf .= $chunk;
            }
        } finally {
            fclose($stream);
        }

        if ($received !== $expectedSize) {
            throw new RuntimeException('docx_entry_size_mismatch');
        }

        return $buf;
    }

    private function inspectXml(string $xml, bool $relationships): void
    {
        if ($xml === '' || str_contains($xml, "\0") || !mb_check_encoding($xml, 'UTF-8')) {
            throw new RuntimeException('invalid_docx_xml');
        }

        $prevInternal = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = null;

        try {
            $reader = XMLReader::fromString($xml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            while ($reader->read()) {
                if (in_array($reader->nodeType, [XMLReader::DOC_TYPE, XMLReader::ENTITY, XMLReader::ENTITY_REF], true)) {
                    throw new RuntimeException('unsafe_docx_xxe_detected');
                }
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->namespaceURI === self::XINCLUDE_NS) {
                    throw new RuntimeException('unsafe_docx_xinclude_detected');
                }
                if ($reader->moveToFirstAttribute()) {
                    do {
                        if ($reader->namespaceURI === 'http://www.w3.org/2000/xmlns/' && $reader->value === self::XINCLUDE_NS) {
                            throw new RuntimeException('unsafe_docx_xinclude_detected');
                        }
                    } while ($reader->moveToNextAttribute());
                    $reader->moveToElement();
                }

                if (!$relationships || $reader->localName !== 'Relationship') {
                    continue;
                }
                $targetMode = $reader->getAttribute('TargetMode') ?? '';
                if (strtolower($targetMode) !== 'external') {
                    continue;
                }
                $relType = $reader->getAttribute('Type') ?? '';
                $target = $reader->getAttribute('Target') ?? '';
                if (!in_array($relType, self::HYPERLINK_REL_TYPES, true)
                    || preg_match('#^(?:https?://|mailto:)#i', $target) !== 1) {
                    throw new RuntimeException('disallowed_external_relationship');
                }
            }

            if (array_any(libxml_get_errors(), static fn (LibXMLError $error): bool => $error->level >= LIBXML_ERR_ERROR)) {
                throw new RuntimeException('malformed_docx_xml');
            }
        } finally {
            $reader?->close();
            libxml_clear_errors();
            libxml_use_internal_errors($prevInternal);
        }
    }
}

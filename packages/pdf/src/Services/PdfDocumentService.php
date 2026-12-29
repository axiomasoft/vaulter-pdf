<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Services;

use Packman\Attributes\Api;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Pdf\Data\PdfProblem;
use Vaulter\Pdf\Operations\SavePdfLayer;
use Vaulter\Pdf\Security\PdfAccessPolicy;
use Vaulter\Pdf\Support\PdfBinaryInspector;
use Vaulter\Pdf\Support\PdfContextKey;

/**
 * Coordinates authorized PDF node metadata reads, canonical MIME validation,
 * and bounded byte-range streaming from vaulter-drive / vaulter-media.
 */
#[Api(since: '1.0')]
final readonly class PdfDocumentService
{
    public function __construct(
        private PdfAccessPolicy $policy,
        private SavePdfLayer $layers,
    ) {}

    /**
     * Load PDF metadata, page count, signature status, and layer head with pre- and post-read ACL checks.
     *
     * @return array{
     *   node_id: string,
     *   filename: string,
     *   mime_type: string,
     *   size_bytes: int,
     *   original_revision_id: string,
     *   original_sha256: string,
     *   page_count: int,
     *   has_signature: bool,
     *   abilities: array{view: bool, download: bool, print: bool, search: bool, outline: bool, comment: bool, fill_form: bool},
     *   layer: array{head_version: int, generation: int, last_event_seq: int, layer_id: string},
     *   etag: string
     * }
     */
    public function metadata(DriveContext $context, string $nodeId): array
    {
        $this->policy->assertCanView($context, $nodeId);

        $file = $this->readValidatedPdf($context, $nodeId);
        $tenantId = PdfContextKey::tenantId($context);
        $workspaceId = PdfContextKey::workspaceId($context);
        $head = $this->layers->headFor($tenantId, $workspaceId, $nodeId, $file['revision_id']);

        $headVersion = $head !== null ? $head['head_version'] : 0;
        $generation = $head !== null ? $head['generation'] : 0;
        $lastEventSeq = $head !== null ? $head['last_event_seq'] : 0;
        $layerId = $head !== null ? $head['layer_id'] : 'layer-'.$file['revision_id'];

        $abilities = $this->policy->abilitiesFor($context, $nodeId);

        // Post-read ACL re-check (TOCTOU guard) before emitting metadata.
        $this->policy->assertCanView($context, $nodeId);

        return [
            'node_id' => $nodeId,
            'filename' => $file['filename'],
            'mime_type' => 'application/pdf',
            'size_bytes' => $file['size_bytes'],
            'original_revision_id' => $file['revision_id'],
            'original_sha256' => $file['sha256'],
            'page_count' => PdfBinaryInspector::countPages($file['bytes']),
            'has_signature' => PdfBinaryInspector::hasDigitalSignature($file['bytes']),
            'abilities' => $abilities,
            'layer' => [
                'head_version' => $headVersion,
                'generation' => $generation,
                'last_event_seq' => $lastEventSeq,
                'layer_id' => $layerId,
            ],
            'etag' => PdfContextKey::etag($nodeId, $generation, $headVersion),
        ];
    }

    /**
     * Read a bounded byte slice (or full PDF when within limits) for HTTP Range streaming.
     *
     * @return array{
     *   status: 200|206,
     *   bytes: string,
     *   start: int,
     *   end: int,
     *   total: int,
     *   revision_id: string,
     *   sha256: string,
     *   filename: string
     * }
     */
    public function readRange(DriveContext $context, string $nodeId, ?string $rangeHeader): array
    {
        $this->policy->assertCanView($context, $nodeId);

        $file = $this->readValidatedPdf($context, $nodeId);
        $total = strlen($file['bytes']);

        $maxChunkRaw = config('vaulter-pdf.max_range_bytes', 4 * 1024 * 1024);
        $maxChunk = is_int($maxChunkRaw) && $maxChunkRaw > 0 ? $maxChunkRaw : 4 * 1024 * 1024;

        $status = 200;
        $start = 0;
        $end = $total > 0 ? $total - 1 : 0;

        if ($rangeHeader !== null && trim($rangeHeader) !== '') {
            if ($total === 0) {
                throw new PdfProblem('range_not_satisfiable', 416, 'Empty PDF cannot satisfy a byte range.', meta: ['total' => 0]);
            }

            $parsed = $this->parseSingleByteRange($rangeHeader, $total);
            if ($parsed === null) {
                throw new PdfProblem('range_not_satisfiable', 416, 'Requested byte range is invalid or out of bounds.', meta: ['total' => $total]);
            }

            $start = $parsed['start'];
            $end = min($parsed['end'], $start + $maxChunk - 1, $total - 1);
            $status = 206;
        } elseif ($total > $maxChunk) {
            // Bound non-range reads to maxChunk as a partial response to prevent unbounded memory emission.
            $end = $maxChunk - 1;
            $status = 206;
        }

        // Post-read ACL re-check before emitting bytes.
        $this->policy->assertCanView($context, $nodeId);

        $slice = $total === 0 ? '' : substr($file['bytes'], $start, $end - $start + 1);

        return [
            'status' => $status,
            'bytes' => $slice,
            'start' => $start,
            'end' => $end,
            'total' => $total,
            'revision_id' => $file['revision_id'],
            'sha256' => $file['sha256'],
            'filename' => $file['filename'],
        ];
    }

    /**
     * @return array{
     *   bytes: string,
     *   size_bytes: int,
     *   revision_id: string,
     *   sha256: string,
     *   filename: string
     * }
     */
    public function readValidatedPdf(DriveContext $context, string $nodeId): array
    {
        $this->policy->assertCanView($context, $nodeId);

        try {
            $handle = $this->policy->previewDriveHandle($context);
            $fileStream = $handle->files()->read($nodeId);
        } catch (NodeNotFoundException) {
            throw new PdfProblem('resource_unavailable', 404, 'PDF resource is unavailable.');
        }

        try {
            $bytes = stream_get_contents($fileStream->stream);
            if (!is_string($bytes)) {
                throw new PdfProblem('resource_unavailable', 404, 'Unable to read PDF bytes.');
            }
        } finally {
            if (is_resource($fileStream->stream)) {
                fclose($fileStream->stream);
            }
        }

        $mime = strtolower(trim(explode(';', $fileStream->mimeType)[0]));
        if ($mime !== 'application/pdf' || !PdfBinaryInspector::isPdf($bytes)) {
            throw new PdfProblem('unsupported_media_type', 415, 'Target node is not a valid application/pdf file.');
        }

        return [
            'bytes' => $bytes,
            'size_bytes' => strlen($bytes),
            'revision_id' => $fileStream->revision->id,
            'sha256' => $fileStream->sha256 !== '' ? strtolower($fileStream->sha256) : hash('sha256', $bytes),
            'filename' => $fileStream->filename,
        ];
    }

    /**
     * Parse RFC 9110 single byte-range specifier (`bytes=start-end`, `bytes=start-`, `bytes=-suffix`).
     * Rejects multi-range headers to prevent range amplification attacks.
     *
     * @return array{start: int, end: int}|null
     */
    private function parseSingleByteRange(string $header, int $total): ?array
    {
        $trimmed = trim($header);
        if (!str_starts_with(strtolower($trimmed), 'bytes=')) {
            return null;
        }

        $spec = trim(substr($trimmed, 6));
        if ($spec === '' || str_contains($spec, ',')) {
            return null;
        }

        if (preg_match('/^([0-9]*)-([0-9]*)$/', $spec, $matches) !== 1) {
            return null;
        }

        $startRaw = $matches[1];
        $endRaw = $matches[2];
        if ($startRaw === '' && $endRaw === '') {
            return null;
        }

        if ($startRaw === '') {
            $suffix = (int) $endRaw;
            if ($suffix <= 0) {
                return null;
            }
            $start = max(0, $total - $suffix);
            $end = $total - 1;

            return ['start' => $start, 'end' => $end];
        }

        $start = (int) $startRaw;
        if ($start >= $total) {
            return null;
        }

        $end = $endRaw === '' ? $total - 1 : min((int) $endRaw, $total - 1);
        if ($end < $start) {
            return null;
        }

        return ['start' => $start, 'end' => $end];
    }
}

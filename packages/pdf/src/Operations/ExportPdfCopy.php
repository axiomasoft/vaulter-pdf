<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Operations;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use JsonException;
use Packman\Attributes\Api;
use RuntimeException;
use stdClass;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Contracts\Cas\StagedObject;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\Pdf\Data\PdfProblem;
use Vaulter\Pdf\Security\PdfAccessPolicy;
use Vaulter\Pdf\Support\CanonicalJson;
use Vaulter\Pdf\Support\DbRow;
use Vaulter\Pdf\Support\PdfBinaryInspector;
use Vaulter\Pdf\Support\PdfContextKey;
use Vaulter\Schema\SchemaHelpers;

/**
 * Exports a derived PDF copy (annotated or redacted) without mutating the original PDF revision.
 * Generates unique UUIDv7 job IDs, persists export jobs in `v_pdf_export_jobs`, stores output bytes
 * via vaulter-media BlobStore + BlobPins, and reports digital signature invalidation warnings cleanly.
 */
#[Api(since: '1.0')]
final readonly class ExportPdfCopy
{
    public const string EXPORT_PIN_OWNER = 'pdf.export_output';

    public function __construct(
        private VaulterDatabase $database,
        private SchemaHelpers $schema,
        private PdfAccessPolicy $policy,
        private BlobStore $blobs,
        private ContentStore $contentStore,
        private BlobPins $pins,
        private SavePdfLayer $layers,
    ) {}

    /**
     * @param array{
     *   workspace_id?: string,
     *   resource_id: string,
     *   original_revision_id?: string,
     *   original_sha256?: string,
     *   operation_id?: string,
     *   include_comments?: bool,
     *   include_internal_threads?: bool,
     *   redaction_masks?: list<array{page: int, x: float|int, y: float|int, width: float|int, height: float|int}>,
     *   derived_pdf_bytes?: string
     * } $options
     * @return array<string, mixed>
     */
    public function handle(DriveContext $context, array $options): array
    {
        $resourceId = trim($options['resource_id']);
        if ($resourceId === '') {
            throw new PdfProblem('invalid_export_input', 422, 'resource_id is required.');
        }

        // Pre-read server-side authorization — never trust caller-supplied `can_export_copy`.
        $this->policy->assertCanExportCopy($context, $resourceId);

        $tenantId = PdfContextKey::tenantId($context);
        $workspaceId = isset($options['workspace_id']) && trim($options['workspace_id']) !== ''
            ? trim($options['workspace_id'])
            : PdfContextKey::workspaceId($context);
        $subjectId = PdfContextKey::subjectId($context);

        $includeComments = ($options['include_comments'] ?? false) === true;
        $includeInternalRequested = ($options['include_internal_threads'] ?? false) === true;
        // Internal threads require Edit ability in addition to Download.
        $includeInternal = $includeInternalRequested && $this->policy->canFillForm($context, $resourceId);
        $redactionMasks = $options['redaction_masks'] ?? [];

        $sourceBytes = $this->readSourcePdfBytes($context, $resourceId, $options);
        $originalRevisionId = $sourceBytes['revision_id'];
        $originalSha256 = $sourceBytes['sha256'];
        $hasSignature = PdfBinaryInspector::hasDigitalSignature($sourceBytes['bytes']);

        // Post-read ACL re-check (TOCTOU guard) before committing derived bytes.
        $this->policy->assertCanExportCopy($context, $resourceId);

        $operationId = isset($options['operation_id']) && trim($options['operation_id']) !== ''
            ? trim($options['operation_id'])
            : (string) Str::uuid7();

        $normalizedOptions = [
            'original_revision_id' => $originalRevisionId,
            'original_sha256' => $originalSha256,
            'include_comments' => $includeComments,
            'include_internal_threads' => $includeInternal,
            'redaction_masks' => $redactionMasks,
        ];
        $fingerprint = CanonicalJson::sha256($normalizedOptions);

        // Check for existing idempotent export job before staging new bytes.
        $existingJob = $this->findJobByOperation($tenantId, $workspaceId, $subjectId, $resourceId, $operationId);
        if ($existingJob !== null) {
            if (!hash_equals(DbRow::str($existingJob, 'fingerprint'), $fingerprint)) {
                throw new PdfProblem(
                    'idempotency_payload_mismatch',
                    409,
                    'Export operation_id was reused with different options.',
                );
            }

            return $this->presentJob($existingJob, idempotent: true);
        }

        $revisions = $this->layers->revisionsFor($tenantId, $workspaceId, $resourceId, $originalRevisionId, includeInternal: $includeInternal);
        $exportedComments = [];
        if ($includeComments) {
            foreach ($revisions as $rev) {
                if (($rev['is_internal'] ?? false) === true && !$includeInternal) {
                    continue;
                }
                $exportedComments[] = $rev;
            }
        }

        $warnings = [];
        $signatureStatus = 'none';
        if ($hasSignature) {
            $signatureStatus = 'present_invalidated_in_derived_copy';
            $warnings[] = 'signature_invalidated_in_derived_copy: Original digital signature is preserved on the immutable source revision and stripped from the derived copy.';
        }
        if ($redactionMasks !== []) {
            $warnings[] = 'redaction_scope_notice: Redaction applies only to the derived copy and does not mutate source revisions.';
        }
        if ($includeInternalRequested && !$includeInternal) {
            $warnings[] = 'internal_threads_omitted: Actor lacks edit permission to export internal threads.';
        }

        $derivedBytes = $this->produceDerivedPdfBytes($sourceBytes['bytes'], $exportedComments, $redactionMasks, $options);
        $maxExportBytesRaw = config('vaulter-pdf.max_export_bytes', 50 * 1024 * 1024);
        $maxExportBytes = is_int($maxExportBytesRaw) ? $maxExportBytesRaw : 50 * 1024 * 1024;
        if ($derivedBytes === '' || strlen($derivedBytes) > $maxExportBytes) {
            throw new PdfProblem('payload_too_large', 413, 'Exported PDF exceeds maximum configured export size.');
        }

        $staged = $this->stageBytes($derivedBytes);
        $jobId = (string) Str::uuid7();
        $dedupScopeRaw = config('vaulter-pdf.dedup_scope', 'tenant');
        $dedupScope = is_string($dedupScopeRaw) && in_array($dedupScopeRaw, ['tenant', 'drive', 'off'], true)
            ? $dedupScopeRaw
            : 'tenant';
        $blobScope = BlobScope::forUpload($dedupScope, $context->operation->tenant->id, $context->operation->scope->id);

        try {
            return $this->database->transaction(function (Connection $db) use (
                $jobId,
                $tenantId,
                $workspaceId,
                $resourceId,
                $originalRevisionId,
                $originalSha256,
                $subjectId,
                $operationId,
                $fingerprint,
                $normalizedOptions,
                $signatureStatus,
                $warnings,
                $exportedComments,
                $staged,
                $blobScope,
            ): array {
                $jobsTable = $this->schema->table('pdf_export_jobs');
                $this->database->advisoryLock('vaulter:pdf_export:'.$tenantId.':'.$workspaceId.':'.$resourceId.':'.$operationId);

                $existing = $this->findJobByOperationOn($db, $jobsTable, $tenantId, $workspaceId, $subjectId, $resourceId, $operationId);
                if ($existing !== null) {
                    if (!hash_equals(DbRow::str($existing, 'fingerprint'), $fingerprint)) {
                        throw new PdfProblem(
                            'idempotency_payload_mismatch',
                            409,
                            'Export operation_id was reused with different options.',
                        );
                    }

                    return $this->presentJob($existing, idempotent: true);
                }

                $blob = $this->blobs->commitStaged($staged, $blobScope);
                $this->pins->pin($blob->id, self::EXPORT_PIN_OWNER, $jobId);

                $now = now()->toDateTimeString();
                $report = [
                    'included_comment_count' => count($exportedComments),
                    'included_comments' => $exportedComments,
                    'redaction_mask_count' => count($normalizedOptions['redaction_masks']),
                    'page_count' => PdfBinaryInspector::countPages($this->readBlobOrEmpty($blob->id)),
                    'size_bytes' => $blob->sizeBytes,
                ];

                $db->table($jobsTable)->insert([
                    'id' => $jobId,
                    'tenant_id' => $tenantId,
                    'workspace_id' => $workspaceId,
                    'resource_id' => $resourceId,
                    'original_revision_id' => $originalRevisionId,
                    'original_sha256' => $originalSha256,
                    'subject_id' => $subjectId,
                    'operation_id' => $operationId,
                    'fingerprint' => $fingerprint,
                    'state' => 'succeeded',
                    'options_json' => CanonicalJson::encode($normalizedOptions),
                    'output_blob_id' => $blob->id,
                    'output_sha256' => $blob->sha256,
                    'signature_status' => $signatureStatus,
                    'warnings_json' => CanonicalJson::encode($warnings),
                    'report_json' => CanonicalJson::encode($report),
                    'error_code' => null,
                    'created_at' => $now,
                    'finished_at' => $now,
                ]);

                return [
                    'status' => 'exported',
                    'idempotent' => false,
                    'job_id' => $jobId,
                    'copy_id' => $jobId,
                    'state' => 'succeeded',
                    'resource_id' => $resourceId,
                    'original_revision_id' => $originalRevisionId,
                    'original_sha256' => $originalSha256,
                    'output_blob_id' => $blob->id,
                    'output_sha256' => $blob->sha256,
                    'signature_status' => $signatureStatus,
                    'warnings' => $warnings,
                    'included_comments' => $exportedComments,
                    'report' => $report,
                ];
            });
        } finally {
            $staged->discard();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function findJob(DriveContext $context, string $resourceId, string $jobId): array
    {
        $this->policy->assertCanExportCopy($context, $resourceId);

        $tenantId = PdfContextKey::tenantId($context);
        $workspaceId = PdfContextKey::workspaceId($context);

        $row = $this->database->connection()
            ->table($this->schema->table('pdf_export_jobs'))
            ->where('id', $jobId)
            ->where('tenant_id', $tenantId)
            ->where('workspace_id', $workspaceId)
            ->where('resource_id', $resourceId)
            ->first();

        // Post-read ACL re-check before returning export job metadata.
        $this->policy->assertCanExportCopy($context, $resourceId);

        if (!$row instanceof stdClass) {
            throw new PdfProblem('resource_unavailable', 404, 'PDF export job not found.');
        }

        return $this->presentJob($row, idempotent: false);
    }

    /**
     * @param  array<string, mixed>                                      $options
     * @return array{bytes: string, revision_id: string, sha256: string}
     */
    private function readSourcePdfBytes(DriveContext $context, string $resourceId, array $options): array
    {
        try {
            $handle = $this->policy->driveHandle($context);
            $fileStream = $handle->files()->read($resourceId);
        } catch (NodeNotFoundException) {
            throw new PdfProblem('resource_unavailable', 404, 'PDF node not found.');
        }

        try {
            $bytes = stream_get_contents($fileStream->stream);
            if (!is_string($bytes)) {
                throw new PdfProblem('resource_unavailable', 404, 'Unable to read source PDF bytes.');
            }
        } finally {
            if (is_resource($fileStream->stream)) {
                fclose($fileStream->stream);
            }
        }

        $revisionId = isset($options['original_revision_id']) && is_string($options['original_revision_id']) && trim($options['original_revision_id']) !== ''
            ? trim($options['original_revision_id'])
            : $fileStream->revision->id;

        $sha256 = $fileStream->sha256 !== '' ? strtolower($fileStream->sha256) : hash('sha256', $bytes);

        return [
            'bytes' => $bytes,
            'revision_id' => $revisionId,
            'sha256' => $sha256,
        ];
    }

    /**
     * @param list<array<string, mixed>>                                                              $exportedComments
     * @param list<array{page: int, x: float|int, y: float|int, width: float|int, height: float|int}> $redactionMasks
     * @param array<string, mixed>                                                                    $options
     */
    private function produceDerivedPdfBytes(string $sourceBytes, array $exportedComments, array $redactionMasks, array $options): string
    {
        if (isset($options['derived_pdf_bytes']) && is_string($options['derived_pdf_bytes']) && PdfBinaryInspector::isPdf($options['derived_pdf_bytes'])) {
            return $options['derived_pdf_bytes'];
        }

        $pageTexts = PdfBinaryInspector::extractPageTexts($sourceBytes);
        $lines = [];
        foreach ($pageTexts as $pageNum => $text) {
            $pageMasked = array_any($redactionMasks, fn (array $mask): bool => $mask['page'] === $pageNum);
            $line = $pageMasked ? '[REDACTED PAGE '.$pageNum.']' : ($text !== '' ? $text : 'Page '.$pageNum);
            $lines[] = $line;
        }

        if ($exportedComments !== []) {
            $commentLines = [];
            foreach ($exportedComments as $comment) {
                $body = is_string($comment['body'] ?? null) ? $comment['body'] : '';
                $page = is_int($comment['page'] ?? null) ? $comment['page'] : 1;
                $commentLines[] = sprintf('[p.%d] %s', $page, $body);
            }
            $lines[] = 'Comments: '.implode(' | ', $commentLines);
        }

        return PdfBinaryInspector::buildDerivedPdf($lines, 'Vaulter Derived PDF Copy');
    }

    private function stageBytes(string $bytes): StagedObject
    {
        $stream = fopen('php://temp', 'w+b');
        if (!is_resource($stream)) {
            throw new RuntimeException('Unable to open temporary stream for PDF export.');
        }

        try {
            $written = fwrite($stream, $bytes);
            if ($written === false || $written !== strlen($bytes)) {
                throw new RuntimeException('Failed to write PDF export bytes to temporary stream.');
            }
            rewind($stream);

            return $this->contentStore->stage($stream);
        } finally {
            fclose($stream);
        }
    }

    private function readBlobOrEmpty(string|int $blobId): string
    {
        $stream = $this->blobs->read($blobId);
        if (!is_resource($stream)) {
            return '';
        }

        try {
            $bytes = stream_get_contents($stream);

            return is_string($bytes) ? $bytes : '';
        } finally {
            fclose($stream);
        }
    }

    private function findJobByOperation(
        string $tenantId,
        string $workspaceId,
        string $subjectId,
        string $resourceId,
        string $operationId,
    ): ?stdClass {
        return $this->findJobByOperationOn(
            $this->database->connection(),
            $this->schema->table('pdf_export_jobs'),
            $tenantId,
            $workspaceId,
            $subjectId,
            $resourceId,
            $operationId,
        );
    }

    private function findJobByOperationOn(
        Connection $db,
        string $jobsTable,
        string $tenantId,
        string $workspaceId,
        string $subjectId,
        string $resourceId,
        string $operationId,
    ): ?stdClass {
        $row = $db->table($jobsTable)
            ->where('tenant_id', $tenantId)
            ->where('workspace_id', $workspaceId)
            ->where('subject_id', $subjectId)
            ->where('resource_id', $resourceId)
            ->where('operation_id', $operationId)
            ->first();

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentJob(stdClass $row, bool $idempotent): array
    {
        $warnings = $this->decodeList(DbRow::str($row, 'warnings_json'));
        $report = $this->decodeObject(DbRow::str($row, 'report_json'));
        $includedComments = is_array($report['included_comments'] ?? null) ? $report['included_comments'] : [];

        return [
            'status' => $idempotent ? 'idempotent' : 'exported',
            'idempotent' => $idempotent,
            'job_id' => DbRow::str($row, 'id'),
            'copy_id' => DbRow::str($row, 'id'),
            'state' => DbRow::str($row, 'state'),
            'resource_id' => DbRow::str($row, 'resource_id'),
            'original_revision_id' => DbRow::str($row, 'original_revision_id'),
            'original_sha256' => DbRow::str($row, 'original_sha256'),
            'output_blob_id' => DbRow::nullableStr($row, 'output_blob_id'),
            'output_sha256' => DbRow::nullableStr($row, 'output_sha256'),
            'signature_status' => DbRow::str($row, 'signature_status'),
            'warnings' => $warnings,
            'included_comments' => $includedComments,
            'report' => $report,
        ];
    }

    /**
     * @return list<string>
     */
    private function decodeList(string $json): array
    {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $item) {
            if (is_string($item)) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeObject(string $json): array
    {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}

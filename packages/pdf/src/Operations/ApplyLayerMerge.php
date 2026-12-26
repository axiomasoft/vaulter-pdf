<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Operations;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use JsonException;
use Packman\Attributes\Api;
use stdClass;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Pdf\Data\PdfProblem;
use Vaulter\Pdf\Security\PdfAccessPolicy;
use Vaulter\Pdf\Support\CanonicalJson;
use Vaulter\Pdf\Support\DbRow;
use Vaulter\Pdf\Support\PdfContextKey;
use Vaulter\Schema\SchemaHelpers;

/**
 * Commits 3-way merged PDF annotation & AcroForm snapshots into PostgreSQL/SQLite inside
 * VaulterDatabase::transaction(), enforcing server-side authorization, generation/revision
 * preconditions, and SHA-256 payload-digest idempotency.
 */
#[Api(since: '1.0')]
final readonly class ApplyLayerMerge
{
    public function __construct(
        private VaulterDatabase $database,
        private SchemaHelpers $schema,
        private PdfAccessPolicy $policy,
    ) {}

    /**
     * @param array{
     *   workspace_id?: string,
     *   resource_id: string,
     *   original_revision_id: string,
     *   original_sha256: string,
     *   layer_id?: string,
     *   operation_id: string,
     *   expected_layer_revision: int,
     *   expected_generation: int,
     *   candidate: array<string, mixed>,
     *   acked_seq?: int,
     *   local_pending_events?: list<array<string, mixed>>
     * } $input
     * @return array<string, mixed>
     */
    public function handle(DriveContext $context, array $input): array
    {
        if (config('vaulter-pdf.layer_writes_enabled', true) !== true) {
            throw new PdfProblem('layer_writes_disabled', 403, 'PDF layer writes are disabled.');
        }

        $resourceId = trim($input['resource_id']);
        $originalRevisionId = trim($input['original_revision_id']);
        $originalSha256 = strtolower(trim($input['original_sha256']));
        $operationId = trim($input['operation_id']);

        if ($resourceId === '' || $originalRevisionId === '' || $operationId === '') {
            throw new PdfProblem('invalid_merge_input', 422, 'Required merge identifiers must be non-empty.');
        }
        if (preg_match('/^[0-9a-f]{64}$/', $originalSha256) !== 1) {
            throw new PdfProblem('invalid_merge_input', 422, 'original_sha256 must be a 64-character lowercase hex digest.');
        }

        $expectedLayerRevision = $input['expected_layer_revision'];
        $expectedGeneration = $input['expected_generation'];
        $ackedSeq = $input['acked_seq'] ?? 0;
        if ($expectedLayerRevision < 0 || $expectedGeneration < 0 || $ackedSeq < 0) {
            throw new PdfProblem('invalid_merge_input', 422, 'Expected revision, generation, and acked_seq must be non-negative.');
        }

        $candidate = $input['candidate'];
        $candidateMarks = is_array($candidate['marks'] ?? null) ? $candidate['marks'] : [];
        $candidateFields = is_array($candidate['fields'] ?? null) ? $candidate['fields'] : [];

        // Server-side authorization ONLY — never trust caller-supplied `access: 'granted'`.
        $this->policy->assertCanComment($context, $resourceId);
        if ($candidateFields !== []) {
            $this->policy->assertCanFillForm($context, $resourceId);
        }

        $tenantId = PdfContextKey::tenantId($context);
        $workspaceId = isset($input['workspace_id']) && trim($input['workspace_id']) !== ''
            ? trim($input['workspace_id'])
            : PdfContextKey::workspaceId($context);
        $subjectId = PdfContextKey::subjectId($context);
        $layerId = isset($input['layer_id']) && trim($input['layer_id']) !== ''
            ? trim($input['layer_id'])
            : 'layer-'.$originalRevisionId;

        $normalizedCandidate = [
            'marks' => $candidateMarks,
            'fields' => $candidateFields,
        ];

        $fingerprint = CanonicalJson::sha256([
            'resource_id' => $resourceId,
            'original_revision_id' => $originalRevisionId,
            'original_sha256' => $originalSha256,
            'expected_layer_revision' => $expectedLayerRevision,
            'expected_generation' => $expectedGeneration,
            'acked_seq' => $ackedSeq,
            'candidate' => $normalizedCandidate,
        ]);

        $preservedEvents = $this->preserveLateEvents($input);

        return $this->database->transaction(function (Connection $db) use (
            $tenantId,
            $workspaceId,
            $resourceId,
            $originalRevisionId,
            $originalSha256,
            $layerId,
            $subjectId,
            $operationId,
            $expectedLayerRevision,
            $expectedGeneration,
            $ackedSeq,
            $normalizedCandidate,
            $fingerprint,
            $preservedEvents,
        ): array {
            $headsTable = $this->schema->table('pdf_layer_heads');
            $mergesTable = $this->schema->table('pdf_layer_merge_operations');

            $this->database->advisoryLock('vaulter:pdf_layer:'.$tenantId.':'.$workspaceId.':'.$resourceId.':'.$originalRevisionId);

            $existing = $db->table($mergesTable)
                ->where('tenant_id', $tenantId)
                ->where('workspace_id', $workspaceId)
                ->where('subject_id', $subjectId)
                ->where('resource_id', $resourceId)
                ->where('operation_id', $operationId)
                ->first();

            if ($existing instanceof stdClass) {
                if (!hash_equals(DbRow::str($existing, 'fingerprint'), $fingerprint)) {
                    throw new PdfProblem(
                        'idempotency_payload_mismatch',
                        409,
                        'Merge operation_id was reused with a different payload.',
                    );
                }

                $receipt = $this->decodeJsonObject(DbRow::str($existing, 'receipt_json'));

                return [
                    'status' => 'idempotent',
                    'receipt' => $receipt,
                    'etag' => PdfContextKey::etag($resourceId, DbRow::int($existing, 'generation'), DbRow::int($existing, 'layer_revision')),
                    'preserved_events' => $preservedEvents,
                ];
            }

            $head = $db->table($headsTable)
                ->where('tenant_id', $tenantId)
                ->where('workspace_id', $workspaceId)
                ->where('resource_id', $resourceId)
                ->where('original_revision_id', $originalRevisionId)
                ->first();

            if ($head instanceof stdClass && strtolower(DbRow::str($head, 'original_sha256')) !== $originalSha256) {
                return [
                    'status' => 'copy',
                    'reason' => 'pdf_changed',
                    'preserved_events' => $preservedEvents,
                ];
            }

            $currentRevision = $head instanceof stdClass ? DbRow::int($head, 'head_version') : 0;
            $currentGeneration = $head instanceof stdClass ? DbRow::int($head, 'generation') : 0;
            $currentSeq = $head instanceof stdClass ? DbRow::int($head, 'last_event_seq') : 0;
            $effectiveLayerId = $head instanceof stdClass ? DbRow::str($head, 'layer_id') : $layerId;

            if ($currentRevision !== $expectedLayerRevision || $currentGeneration !== $expectedGeneration) {
                return [
                    'status' => 'stale_remote',
                    'expected_layer_revision' => $expectedLayerRevision,
                    'current_layer_revision' => $currentRevision,
                    'expected_generation' => $expectedGeneration,
                    'current_generation' => $currentGeneration,
                    'etag' => PdfContextKey::etag($resourceId, $currentGeneration, $currentRevision),
                    'preserved_events' => $preservedEvents,
                ];
            }

            $newRevision = $currentRevision + 1;
            $newGeneration = $currentGeneration + 1;
            $newSeq = max($currentSeq, $ackedSeq);
            $snapshotJson = CanonicalJson::encode($normalizedCandidate);
            $now = now()->toDateTimeString();

            if (!$head instanceof stdClass) {
                $db->table($headsTable)->insert([
                    'tenant_id' => $tenantId,
                    'workspace_id' => $workspaceId,
                    'resource_id' => $resourceId,
                    'original_revision_id' => $originalRevisionId,
                    'layer_id' => $effectiveLayerId,
                    'head_version' => $newRevision,
                    'generation' => $newGeneration,
                    'last_event_seq' => $newSeq,
                    'original_sha256' => $originalSha256,
                    'snapshot_json' => $snapshotJson,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $db->table($headsTable)
                    ->where('tenant_id', $tenantId)
                    ->where('workspace_id', $workspaceId)
                    ->where('resource_id', $resourceId)
                    ->where('original_revision_id', $originalRevisionId)
                    ->update([
                        'head_version' => $newRevision,
                        'generation' => $newGeneration,
                        'last_event_seq' => $newSeq,
                        'snapshot_json' => $snapshotJson,
                        'updated_at' => $now,
                    ]);
            }

            $receipt = [
                'tenant_id' => $tenantId,
                'workspace_id' => $workspaceId,
                'resource_id' => $resourceId,
                'original_revision_id' => $originalRevisionId,
                'original_sha256' => $originalSha256,
                'operation_id' => $operationId,
                'layer_revision' => $newRevision,
                'generation' => $newGeneration,
                'acked_seq' => $ackedSeq,
            ];

            $db->table($mergesTable)->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenantId,
                'workspace_id' => $workspaceId,
                'resource_id' => $resourceId,
                'original_revision_id' => $originalRevisionId,
                'layer_id' => $effectiveLayerId,
                'subject_id' => $subjectId,
                'operation_id' => $operationId,
                'fingerprint' => $fingerprint,
                'layer_revision' => $newRevision,
                'generation' => $newGeneration,
                'acked_seq' => $ackedSeq,
                'original_sha256' => $originalSha256,
                'snapshot_json' => $snapshotJson,
                'receipt_json' => CanonicalJson::encode($receipt),
                'created_at' => $now,
            ]);

            return [
                'status' => 'committed',
                'receipt' => $receipt,
                'etag' => PdfContextKey::etag($resourceId, $newGeneration, $newRevision),
                'preserved_events' => $preservedEvents,
            ];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function snapshotsFor(string $tenantId, string $workspaceId, string $resourceId, string $originalRevisionId): array
    {
        $rows = $this->database->connection()
            ->table($this->schema->table('pdf_layer_merge_operations'))
            ->where('tenant_id', $tenantId)
            ->where('workspace_id', $workspaceId)
            ->where('resource_id', $resourceId)
            ->where('original_revision_id', $originalRevisionId)
            ->orderBy('layer_revision')
            ->get();

        $snapshots = [];
        foreach ($rows as $row) {
            $snapshots[] = [
                'layer_revision' => DbRow::int($row, 'layer_revision'),
                'generation' => DbRow::int($row, 'generation'),
                'operation_id' => DbRow::str($row, 'operation_id'),
                'original_sha256' => DbRow::str($row, 'original_sha256'),
                'snapshot' => $this->decodeJsonObject(DbRow::str($row, 'snapshot_json')),
            ];
        }

        return $snapshots;
    }

    /**
     * @param  array<string, mixed>       $input
     * @return list<array<string, mixed>>
     */
    private function preserveLateEvents(array $input): array
    {
        $ackedSeqRaw = $input['acked_seq'] ?? 0;
        $ackedSeq = is_int($ackedSeqRaw) ? $ackedSeqRaw : 0;
        $pending = $input['local_pending_events'] ?? [];
        if (!is_array($pending)) {
            return [];
        }

        $preserved = [];
        foreach ($pending as $event) {
            if (!is_array($event)) {
                continue;
            }
            $seq = is_int($event['seq'] ?? null) ? $event['seq'] : 0;
            if ($seq > $ackedSeq) {
                /** @var array<string, mixed> $event */
                $preserved[] = $event;
            }
        }

        return $preserved;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(string $json): array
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

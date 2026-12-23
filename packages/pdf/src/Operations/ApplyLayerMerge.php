<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Operations;

final class ApplyLayerMerge
{
    /** @var array<string, array{layer_revision: int, generation: int, original_sha256: string, snapshot: array<string, mixed>}> */
    private array $heads = [];

    /** @var array<string, array<string, mixed>> */
    private array $receiptsByKey = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $snapshotsByScope = [];

    /**
     * @param array{
     *   workspace_id: string,
     *   resource_id: string,
     *   original_revision_id: string,
     *   original_sha256: string,
     *   operation_id: string,
     *   expected_layer_revision: int,
     *   expected_generation: int,
     *   candidate: array<string, mixed>,
     *   access?: string,
     *   acked_seq?: int,
     *   local_pending_events?: list<array<string, mixed>>
     * } $input
     * @return array<string, mixed>
     */
    public function handle(array $input): array
    {
        if (($input['access'] ?? 'granted') === 'revoked') {
            return [
                'status' => 'blocked',
                'reason' => 'access_revoked',
                'preserved_events' => $this->preserveLateEvents($input),
            ];
        }

        $receiptKey = $input['workspace_id'] . ':' . $input['operation_id'];
        if (isset($this->receiptsByKey[$receiptKey])) {
            $receipt = $this->receiptsByKey[$receiptKey];
            return [
                'status' => 'idempotent',
                'receipt' => $receipt,
                'preserved_events' => $this->preserveLateEvents($input),
            ];
        }

        $scopeKey = $input['workspace_id'] . ':' . $input['resource_id'] . ':' . $input['original_revision_id'];
        $head = $this->heads[$scopeKey] ?? [
            'layer_revision' => 0,
            'generation' => 0,
            'original_sha256' => $input['original_sha256'],
            'snapshot' => ['marks' => [], 'fields' => []],
        ];

        if ($head['original_sha256'] !== $input['original_sha256']) {
            return [
                'status' => 'copy',
                'reason' => 'pdf_changed',
                'preserved_events' => $this->preserveLateEvents($input),
            ];
        }

        if (
            $head['layer_revision'] !== $input['expected_layer_revision'] ||
            $head['generation'] !== $input['expected_generation']
        ) {
            return [
                'status' => 'stale_remote',
                'expected_layer_revision' => $input['expected_layer_revision'],
                'current_layer_revision' => $head['layer_revision'],
                'expected_generation' => $input['expected_generation'],
                'current_generation' => $head['generation'],
                'preserved_events' => $this->preserveLateEvents($input),
            ];
        }

        $newRevision = $head['layer_revision'] + 1;
        $newGeneration = $head['generation'] + 1;

        $receipt = [
            'workspace_id' => $input['workspace_id'],
            'resource_id' => $input['resource_id'],
            'original_revision_id' => $input['original_revision_id'],
            'original_sha256' => $input['original_sha256'],
            'operation_id' => $input['operation_id'],
            'layer_revision' => $newRevision,
            'generation' => $newGeneration,
            'acked_seq' => $input['acked_seq'] ?? 0,
        ];

        $this->heads[$scopeKey] = [
            'layer_revision' => $newRevision,
            'generation' => $newGeneration,
            'original_sha256' => $input['original_sha256'],
            'snapshot' => $input['candidate'],
        ];
        $this->receiptsByKey[$receiptKey] = $receipt;
        $this->snapshotsByScope[$scopeKey][] = [
            'layer_revision' => $newRevision,
            'generation' => $newGeneration,
            'operation_id' => $input['operation_id'],
            'original_sha256' => $input['original_sha256'],
            'snapshot' => $input['candidate'],
        ];

        return [
            'status' => 'committed',
            'receipt' => $receipt,
            'preserved_events' => $this->preserveLateEvents($input),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function snapshotsFor(string $workspaceId, string $resourceId, string $originalRevisionId): array
    {
        $scopeKey = $workspaceId . ':' . $resourceId . ':' . $originalRevisionId;
        return $this->snapshotsByScope[$scopeKey] ?? [];
    }

    /**
     * @param array<string, mixed> $input
     * @return list<array<string, mixed>>
     */
    private function preserveLateEvents(array $input): array
    {
        $ackedSeq = (int) ($input['acked_seq'] ?? 0);
        $pending = $input['local_pending_events'] ?? [];
        $preserved = [];
        foreach ($pending as $event) {
            if (($event['seq'] ?? 0) > $ackedSeq) {
                $preserved[] = $event;
            }
        }
        return $preserved;
    }
}

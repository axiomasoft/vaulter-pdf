<?php

declare(strict_types=1);

use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Pdf\Data\PdfProblem;
use Vaulter\Pdf\Operations\ApplyLayerMerge;
use Vaulter\Pdf\Support\PdfContextKey;

it('commits layer merge in DB, replays idempotently, rejects payload mismatch, and guards PDF digest', function (): void {
    $drive = DriveTestHelpers::drive();
    $owner = DriveTestHelpers::actor($drive, 301);
    $node = $this->uploadPdf($drive, $owner);
    $ctx = $this->contextFor($drive, $owner);
    $revId = $node->file?->revisionId ?? 'orig-1';
    $sha = $node->file?->sha256 ?? str_repeat('a', 64);
    $tenantId = PdfContextKey::tenantId($ctx);

    $op = app(ApplyLayerMerge::class);

    $first = $op->handle($ctx, [
        'workspace_id' => 'ws-1',
        'resource_id' => $node->id,
        'original_revision_id' => $revId,
        'original_sha256' => $sha,
        'operation_id' => 'op-1',
        'expected_layer_revision' => 0,
        'expected_generation' => 0,
        'candidate' => ['marks' => ['a' => ['body' => 'OK']], 'fields' => []],
        'acked_seq' => 2,
        'local_pending_events' => [
            ['seq' => 2, 'body' => 'Included in op-1'],
            ['seq' => 3, 'body' => 'Late local reply'],
        ],
    ]);

    expect($first['status'])->toBe('committed')
        ->and($first['receipt']['layer_revision'])->toBe(1)
        ->and($first['receipt']['generation'])->toBe(1)
        ->and($first['preserved_events'])->toHaveCount(1)
        ->and($first['preserved_events'][0]['seq'])->toBe(3);

    // Competing commit on stale generation
    $competing = $op->handle($ctx, [
        'workspace_id' => 'ws-1',
        'resource_id' => $node->id,
        'original_revision_id' => $revId,
        'original_sha256' => $sha,
        'operation_id' => 'op-2',
        'expected_layer_revision' => 0,
        'expected_generation' => 0,
        'candidate' => ['marks' => ['b' => ['body' => 'Competing']], 'fields' => []],
    ]);

    expect($competing['status'])->toBe('stale_remote')
        ->and($op->snapshotsFor($tenantId, 'ws-1', $node->id, $revId))->toHaveCount(1);

    // Lost ACK replay returns existing receipt from DB
    $replay = app(ApplyLayerMerge::class)->handle($ctx, [
        'workspace_id' => 'ws-1',
        'resource_id' => $node->id,
        'original_revision_id' => $revId,
        'original_sha256' => $sha,
        'operation_id' => 'op-1',
        'expected_layer_revision' => 0,
        'expected_generation' => 0,
        'candidate' => ['marks' => ['a' => ['body' => 'OK']], 'fields' => []],
        'acked_seq' => 2,
        'local_pending_events' => [
            ['seq' => 2, 'body' => 'Included in op-1'],
            ['seq' => 3, 'body' => 'Late local reply'],
        ],
    ]);

    expect($replay['status'])->toBe('idempotent')
        ->and($replay['receipt']['layer_revision'])->toBe(1)
        ->and($replay['preserved_events'])->toHaveCount(1)
        ->and($op->snapshotsFor($tenantId, 'ws-1', $node->id, $revId))->toHaveCount(1);

    // Reusing op-1 with different candidate throws 409 idempotency_payload_mismatch
    expect(fn (): array => $op->handle($ctx, [
        'workspace_id' => 'ws-1',
        'resource_id' => $node->id,
        'original_revision_id' => $revId,
        'original_sha256' => $sha,
        'operation_id' => 'op-1',
        'expected_layer_revision' => 0,
        'expected_generation' => 0,
        'candidate' => ['marks' => ['a' => ['body' => 'DIFFERENT']], 'fields' => []],
        'acked_seq' => 2,
    ]))->toThrow(PdfProblem::class);

    // Changed original PDF returns copy/pdf_changed
    $changedPdf = $op->handle($ctx, [
        'workspace_id' => 'ws-1',
        'resource_id' => $node->id,
        'original_revision_id' => $revId,
        'original_sha256' => str_repeat('f', 64),
        'operation_id' => 'op-3',
        'expected_layer_revision' => 1,
        'expected_generation' => 1,
        'candidate' => ['marks' => [], 'fields' => []],
    ]);

    expect($changedPdf['status'])->toBe('copy')
        ->and($changedPdf['reason'])->toBe('pdf_changed');
});

it('blocks layer merge when actor lacks server-side Drive permission', function (): void {
    $drive = DriveTestHelpers::drive();
    $owner = DriveTestHelpers::actor($drive, 302);
    $node = $this->uploadPdf($drive, $owner);
    $stranger = $this->makeUser(303);
    $reviewer = $this->makeUser(304);
    $this->grantRole($node, $reviewer, RoleRegistry::REVIEWER);

    $revId = $node->file?->revisionId ?? 'orig-1';
    $sha = $node->file?->sha256 ?? str_repeat('a', 64);
    $op = app(ApplyLayerMerge::class);

    // Stranger without View -> 404 masked
    expect(fn (): array => $op->handle($this->contextFor($drive, $stranger), [
        'resource_id' => $node->id,
        'original_revision_id' => $revId,
        'original_sha256' => $sha,
        'operation_id' => 'op-stranger',
        'expected_layer_revision' => 0,
        'expected_generation' => 0,
        'candidate' => ['marks' => [], 'fields' => []],
    ]))->toThrow(PdfProblem::class);

    // Reviewer cannot merge AcroForm fields (requires Edit)
    expect(fn (): array => $op->handle($this->contextFor($drive, $reviewer), [
        'resource_id' => $node->id,
        'original_revision_id' => $revId,
        'original_sha256' => $sha,
        'operation_id' => 'op-rev-field',
        'expected_layer_revision' => 0,
        'expected_generation' => 0,
        'candidate' => ['marks' => [], 'fields' => ['client' => 'Acme']],
    ]))->toThrow(PdfProblem::class);
});

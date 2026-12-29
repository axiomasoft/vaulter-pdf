<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Pdf\Data\PdfProblem;
use Vaulter\Pdf\Operations\ExportPdfCopy;
use Vaulter\Pdf\Operations\SavePdfLayer;
use Vaulter\Pdf\Support\PdfBinaryInspector;
use Vaulter\Pdf\Support\PdfContextKey;

it('persists layer revisions in DB, enforces SHA-256 idempotency, detects conflicts, and isolates workspaces', function (): void {
    $driveA = DriveTestHelpers::drive();
    $owner = DriveTestHelpers::actor($driveA, 101);
    $node = $this->uploadPdf($driveA, $owner);
    $ctxA = $this->contextFor($driveA, $owner);
    $revId = $node->file?->revisionId ?? 'rev-1';
    $sha = $node->file?->sha256 ?? str_repeat('a', 64);

    $op = app(SavePdfLayer::class);
    $base = [
        'workspace_id' => 'ws-a',
        'resource_id' => $node->id,
        'original_revision_id' => $revId,
        'original_sha256' => $sha,
        'expected_version' => 0,
        'event_id' => 'evt-1',
        'mark_id' => 'mark-1',
        'kind' => 'note',
        'page' => 1,
        'rect_pt' => [10, 20, 100, 80],
        'body' => 'First comment',
    ];

    $saved = $op->handle($ctxA, $base);
    expect($saved['status'])->toBe('saved')
        ->and($saved['head_version'])->toBe(1);

    // Resolve fresh instance to prove state lives in DB, not PHP memory
    $freshOp = app(SavePdfLayer::class);
    $revisions = $freshOp->revisionsFor(PdfContextKey::tenantId($ctxA), 'ws-a', $node->id, $revId);
    expect($revisions)->toHaveCount(1)
        ->and($revisions[0]['body'])->toBe('First comment');

    // Exact replay is idempotent
    $duplicate = $freshOp->handle($ctxA, $base);
    expect($duplicate['status'])->toBe('idempotent');

    // Reusing event_id with a different payload throws 409 idempotency_payload_mismatch
    expect(fn (): array => $freshOp->handle($ctxA, array_merge($base, ['body' => 'Tampered payload'])))
        ->toThrow(PdfProblem::class, 'Event ID was previously committed with a different payload.');

    // Optimistic concurrency conflict on stale expected_version
    $conflict = $freshOp->handle($ctxA, array_merge($base, ['event_id' => 'evt-2']));
    expect($conflict['status'])->toBe('conflict')
        ->and($conflict['expected_version'])->toBe(0)
        ->and($conflict['current_version'])->toBe(1);

    // Different workspace scope is isolated
    $otherWs = $freshOp->handle($ctxA, array_merge($base, ['workspace_id' => 'ws-b', 'event_id' => 'evt-1']));
    expect($otherWs['status'])->toBe('saved')
        ->and($otherWs['head_version'])->toBe(1);
});

it('enforces real server-side Drive ACL roles for comments, forms, and exports', function (): void {
    $drive = DriveTestHelpers::drive();
    $owner = DriveTestHelpers::actor($drive, 201);
    $signedPdf = PdfBinaryInspector::buildDerivedPdf(['Signed Contract 100.00'])."\n% /Type /Sig /ByteRange [0 10 20 30]\n%%EOF\n";
    $node = $this->uploadPdf($drive, $owner, 'signed.pdf', $signedPdf);

    $previewer = $this->makeUser(202);
    $this->grantRole($node, $previewer, RoleRegistry::PREVIEWER);

    $reviewer = $this->makeUser(203);
    $this->grantRole($node, $reviewer, RoleRegistry::REVIEWER);

    $commenter = $this->makeUser(204);
    $this->grantRole($node, $commenter, RoleRegistry::COMMENTER);

    $revId = $node->file?->revisionId ?? 'rev-1';
    $sha = $node->file?->sha256 ?? str_repeat('b', 64);
    $save = app(SavePdfLayer::class);
    $export = app(ExportPdfCopy::class);

    // Previewer cannot comment even if malicious client passes spoofed flags (ignored by contract)
    expect(fn (): array => $save->handle($this->contextFor($drive, $previewer), [
        'resource_id' => $node->id,
        'original_revision_id' => $revId,
        'original_sha256' => $sha,
        'expected_version' => 0,
        'event_id' => 'evt-prev-1',
        'mark_id' => 'm-prev',
        'kind' => 'note',
        'page' => 1,
        'rect_pt' => [10, 10, 50, 25],
        'body' => 'Should fail',
    ]))->toThrow(PdfProblem::class);

    // Reviewer can comment, but CANNOT fill AcroForm fields (requires Edit)
    $noteResult = $save->handle($this->contextFor($drive, $reviewer), [
        'resource_id' => $node->id,
        'original_revision_id' => $revId,
        'original_sha256' => $sha,
        'expected_version' => 0,
        'event_id' => 'evt-rev-note',
        'mark_id' => 'm-public',
        'kind' => 'note',
        'page' => 1,
        'rect_pt' => [10, 10, 50, 25],
        'body' => 'Public note',
        'is_internal' => false,
    ]);
    expect($noteResult['status'])->toBe('saved');

    expect(fn (): array => $save->handle($this->contextFor($drive, $reviewer), [
        'resource_id' => $node->id,
        'original_revision_id' => $revId,
        'original_sha256' => $sha,
        'expected_version' => 1,
        'event_id' => 'evt-rev-form',
        'mark_id' => 'm-form',
        'kind' => 'form',
        'page' => 1,
        'rect_pt' => [10, 10, 50, 25],
        'field_name' => 'client',
        'field_value' => 'Acme',
    ]))->toThrow(PdfProblem::class);

    // Owner adds internal note
    $save->handle($this->contextFor($drive, $owner), [
        'resource_id' => $node->id,
        'original_revision_id' => $revId,
        'original_sha256' => $sha,
        'expected_version' => 1,
        'event_id' => 'evt-owner-internal',
        'mark_id' => 'm-internal',
        'kind' => 'note',
        'page' => 1,
        'rect_pt' => [20, 20, 60, 40],
        'body' => 'Internal legal note',
        'is_internal' => true,
    ]);

    // Reviewer lacks Download ability -> ExportPdfCopy forbidden
    expect(fn (): array => $export->handle($this->contextFor($drive, $reviewer), [
        'resource_id' => $node->id,
        'include_comments' => true,
    ]))->toThrow(PdfProblem::class);

    // Commenter has Download ability -> ExportPdfCopy persists UUIDv7 job + Media blob, omits internal threads, warns on signature
    $copy = $export->handle($this->contextFor($drive, $commenter), [
        'resource_id' => $node->id,
        'operation_id' => 'exp-1',
        'include_comments' => true,
        'include_internal_threads' => true,
    ]);

    expect($copy['status'])->toBe('exported')
        ->and(Str::isUuid((string) $copy['job_id']))->toBeTrue()
        ->and($copy['signature_status'])->toBe('present_invalidated_in_derived_copy')
        ->and($copy['included_comments'])->toHaveCount(1)
        ->and($copy['output_blob_id'])->not->toBeNull();

    // Verify stored blob bytes are a real valid PDF in vaulter-media
    $blobStream = app(BlobStore::class)->read((string) $copy['output_blob_id']);
    expect(is_resource($blobStream))->toBeTrue();
    $exportedBytes = is_resource($blobStream) ? (string) stream_get_contents($blobStream) : '';
    if (is_resource($blobStream)) {
        fclose($blobStream);
    }
    expect(PdfBinaryInspector::isPdf($exportedBytes))->toBeTrue();
});

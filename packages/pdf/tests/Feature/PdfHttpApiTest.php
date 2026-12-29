<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Pdf\Services\PdfPageSourceProvider;

it('serves PDF metadata, bounded byte-range streaming, layers with If-Match/Idempotency, and exports over HTTP v1', function (): void {
    $drive = DriveTestHelpers::drive();
    $owner = DriveTestHelpers::actor($drive, 401);
    $node = $this->uploadPdf($drive, $owner, 'budget.pdf');

    $stranger = $this->makeUser(402);
    $previewer = $this->makeUser(403);
    $this->grantRole($node, $previewer, RoleRegistry::PREVIEWER);

    // Stranger gets 404 RFC 9457 problem+json masking existence
    $denied = $this->actingAs($stranger)->get('/api/vaulter-pdf/v1/documents/'.$node->id);
    $denied->assertStatus(404)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('X-Vaulter-Api-Version', '1')
        ->assertJsonPath('code', 'resource_unavailable');
    expect($denied->headers->get('Cache-Control'))->toContain('no-store');

    // Owner gets document metadata with strong ETag
    $metaRes = $this->actingAs($owner)->get('/api/vaulter-pdf/v1/documents/'.$node->id);
    $metaRes->assertStatus(200)
        ->assertHeader('X-Vaulter-Api-Version', '1')
        ->assertJsonPath('data.mime_type', 'application/pdf')
        ->assertJsonPath('data.page_count', 2)
        ->assertJsonPath('data.layer.head_version', 0);

    $etag = $metaRes->headers->get('ETag');
    expect($etag)->toBe('"'.$node->id.'.0.0"');

    // HTTP Range streaming returns 206 Partial Content
    $rangeRes = $this->actingAs($previewer)
        ->withHeaders(['Range' => 'bytes=0-15'])
        ->get('/api/vaulter-pdf/v1/documents/'.$node->id.'/stream');
    $rangeRes->assertStatus(206)
        ->assertHeader('Accept-Ranges', 'bytes')
        ->assertHeader('Content-Type', 'application/pdf');
    expect(strlen((string) $rangeRes->getContent()))->toBe(16)
        ->and(str_starts_with((string) $rangeRes->getContent(), '%PDF-'))->toBeTrue();

    // Out-of-bounds Range returns 416 with RFC 9457 body
    $badRange = $this->actingAs($previewer)
        ->withHeaders(['Range' => 'bytes=9999999-99999999'])
        ->get('/api/vaulter-pdf/v1/documents/'.$node->id.'/stream');
    $badRange->assertStatus(416)
        ->assertHeader('Content-Type', 'application/problem+json');

    // POST /layers without If-Match returns 428 Precondition Required
    $missingPrecond = $this->actingAs($owner)->postJson('/api/vaulter-pdf/v1/documents/'.$node->id.'/layers', [
        'mark_id' => 'm1',
        'kind' => 'note',
        'page' => 1,
        'rect_pt' => [10, 20, 100, 60],
        'body' => 'Check total',
    ]);
    $missingPrecond->assertStatus(428)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'precondition_required');

    // POST /layers with X-Vaulter-If-Match and Idempotency-Key succeeds with 201
    $layerPayload = [
        'mark_id' => 'm1',
        'kind' => 'note',
        'page' => 1,
        'rect_pt' => [10, 20, 100, 60],
        'body' => 'Check total',
    ];
    $saveRes = $this->actingAs($owner)
        ->withHeaders([
            'X-Vaulter-If-Match' => (string) $etag,
            'Idempotency-Key' => 'http-evt-1',
        ])
        ->postJson('/api/vaulter-pdf/v1/documents/'.$node->id.'/layers', $layerPayload);
    $saveRes->assertStatus(201)
        ->assertJsonPath('data.status', 'saved')
        ->assertJsonPath('data.head_version', 1);

    $etagAfterSave = $saveRes->headers->get('ETag');
    expect($etagAfterSave)->toBe('"'.$node->id.'.0.1"');

    // Idempotent replay with same key & payload returns 200
    $replayRes = $this->actingAs($owner)
        ->withHeaders([
            'If-Match' => (string) $etag,
            'Idempotency-Key' => 'http-evt-1',
        ])
        ->postJson('/api/vaulter-pdf/v1/documents/'.$node->id.'/layers', $layerPayload);
    $replayRes->assertStatus(200)
        ->assertJsonPath('data.status', 'idempotent');

    // Reusing Idempotency-Key with different payload returns 409 idempotency_payload_mismatch
    $mismatchRes = $this->actingAs($owner)
        ->withHeaders([
            'If-Match' => (string) $etag,
            'Idempotency-Key' => 'http-evt-1',
        ])
        ->postJson('/api/vaulter-pdf/v1/documents/'.$node->id.'/layers', array_merge($layerPayload, ['body' => 'Changed']));
    $mismatchRes->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'idempotency_payload_mismatch');

    // Stale ETag returns 412 Precondition Failed
    $staleRes = $this->actingAs($owner)
        ->withHeaders([
            'If-Match' => (string) $etag,
            'Idempotency-Key' => 'http-evt-2',
        ])
        ->postJson('/api/vaulter-pdf/v1/documents/'.$node->id.'/layers', $layerPayload);
    $staleRes->assertStatus(412)
        ->assertJsonPath('code', 'precondition_failed');

    // POST /layers/merge bumps generation and updates ETag
    $mergeRes = $this->actingAs($owner)
        ->withHeaders([
            'If-Match' => (string) $etagAfterSave,
            'Idempotency-Key' => 'http-merge-1',
        ])
        ->postJson('/api/vaulter-pdf/v1/documents/'.$node->id.'/layers/merge', [
            'candidate' => [
                'marks' => ['m1' => ['body' => 'Merged', 'page' => 1, 'rectPt' => [10, 20, 100, 60]]],
                'fields' => ['client' => 'Acme'],
            ],
            'acked_seq' => 1,
        ]);
    $mergeRes->assertStatus(200)
        ->assertJsonPath('data.status', 'committed')
        ->assertJsonPath('data.receipt.generation', 1);
    expect($mergeRes->headers->get('ETag'))->toBe('"'.$node->id.'.1.2"');

    // GET /layers reflects persisted state
    $getLayers = $this->actingAs($owner)->get('/api/vaulter-pdf/v1/documents/'.$node->id.'/layers');
    $getLayers->assertStatus(200)
        ->assertJsonPath('data.head_version', 2)
        ->assertJsonPath('data.generation', 1);

    // Oversized body returns 413 payload_too_large
    config()->set('vaulter-pdf.max_layer_payload_bytes', 64);
    $tooLarge = $this->actingAs($owner)
        ->withHeaders(['If-Match' => '"'.$node->id.'.1.2"', 'Idempotency-Key' => 'http-big'])
        ->postJson('/api/vaulter-pdf/v1/documents/'.$node->id.'/layers', array_merge($layerPayload, ['body' => str_repeat('x', 200)]));
    $tooLarge->assertStatus(413)
        ->assertJsonPath('code', 'payload_too_large');
    config()->set('vaulter-pdf.max_layer_payload_bytes', 512 * 1024);

    // Previewer lacks Download ability -> POST /exports returns 403
    $exportDenied = $this->actingAs($previewer)->postJson('/api/vaulter-pdf/v1/documents/'.$node->id.'/exports', [
        'include_comments' => true,
    ]);
    $exportDenied->assertStatus(403)
        ->assertJsonPath('code', 'forbidden');

    // Owner exports copy and retrieves job via GET /exports/{job}
    $exportRes = $this->actingAs($owner)
        ->withHeaders(['Idempotency-Key' => 'http-export-1'])
        ->postJson('/api/vaulter-pdf/v1/documents/'.$node->id.'/exports', [
            'include_comments' => true,
        ]);
    $exportRes->assertStatus(201)
        ->assertJsonPath('data.state', 'succeeded');

    $jobId = (string) $exportRes->json('data.job_id');
    expect(Str::isUuid($jobId))->toBeTrue();

    $jobShow = $this->actingAs($owner)->get('/api/vaulter-pdf/v1/documents/'.$node->id.'/exports/'.$jobId);
    $jobShow->assertStatus(200)
        ->assertJsonPath('data.job_id', $jobId)
        ->assertJsonPath('data.state', 'succeeded');
});

it('provides AI PdfPageReader and PdfCitations data for authorized PDF pages including FlateDecode streams', function (): void {
    $drive = DriveTestHelpers::drive();
    $owner = DriveTestHelpers::actor($drive, 410);
    $stranger = $this->makeUser(411);

    // Build a PDF containing a FlateDecode-compressed content stream
    $compressed = gzcompress('BT /F1 12 Tf 40 720 Td (Invoice 998877 Amount 4500.00) Tj ET');
    expect(is_string($compressed))->toBeTrue();
    $len = is_string($compressed) ? strlen($compressed) : 0;
    $flatePdf = "%PDF-1.7\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
        ."2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n"
        ."3 0 obj << /Type /Page /Parent 2 0 R /Contents 4 0 R >> endobj\n"
        ."4 0 obj << /Filter /FlateDecode /Length {$len} >>\nstream\n{$compressed}\nendstream\nendobj\n%%EOF\n";

    $node = $this->uploadPdf($drive, $owner, 'flate.pdf', $flatePdf);
    $revId = $node->file?->revisionId ?? 'rev-1';
    $provider = app(PdfPageSourceProvider::class);

    $selection = $provider->resolveSelection(
        $this->contextFor($drive, $owner),
        $node->id,
        'user:410',
        1,
        $revId,
        'sel-1',
    );
    expect($selection)->not->toBeNull()
        ->and($selection['text'] ?? '')->toContain('Invoice 998877 Amount 4500.00')
        ->and($selection['revision_id'] ?? '')->toBe($revId)
        ->and($selection['subject'] ?? '')->toBe('user:410');

    $citations = $provider->searchCitations($this->contextFor($drive, $owner), $node->id, '998877');
    expect($citations)->toHaveCount(1)
        ->and($citations[0]['kind'])->toBe('pdf_page')
        ->and($citations[0]['page'])->toBe(1)
        ->and($citations[0]['snippet'])->toContain('998877');

    // Unauthorized actor gets null / empty citations
    expect($provider->resolveSelection($this->contextFor($drive, $stranger), $node->id, 'user:411', 1, $revId, 'sel-2'))->toBeNull()
        ->and($provider->searchCitations($this->contextFor($drive, $stranger), $node->id, '998877'))->toBe([]);
});

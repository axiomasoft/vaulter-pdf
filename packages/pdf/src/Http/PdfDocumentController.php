<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Http;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\DriveArchivedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;
use Vaulter\Drive\Http\Support\NodeRequestContext;
use Vaulter\Pdf\Data\PdfProblem;
use Vaulter\Pdf\Operations\ApplyLayerMerge;
use Vaulter\Pdf\Operations\ExportPdfCopy;
use Vaulter\Pdf\Operations\SavePdfLayer;
use Vaulter\Pdf\Security\PdfAccessPolicy;
use Vaulter\Pdf\Services\PdfDocumentService;
use Vaulter\Pdf\Support\CanonicalJson;
use Vaulter\Pdf\Support\PdfContextKey;

final readonly class PdfDocumentController
{
    public function __construct(
        private NodeRequestContext $contexts,
        private PdfDocumentService $documents,
        private PdfAccessPolicy $policy,
        private SavePdfLayer $saveLayer,
        private ApplyLayerMerge $mergeLayer,
        private ExportPdfCopy $exportCopy,
    ) {}

    public function show(Request $request, string $node): JsonResponse
    {
        return $this->respondJson($request, function () use ($request, $node): JsonResponse {
            $context = $this->contexts->resolve($request, $node);
            $meta = $this->documents->metadata($context, $node);

            $response = response()->json(['data' => $meta], 200, $this->standardHeaders());
            $response->headers->set('ETag', $meta['etag']);

            return $response;
        });
    }

    public function stream(Request $request, string $node): JsonResponse|Response
    {
        try {
            $context = $this->contexts->resolve($request, $node);
            $rangeHeader = $request->header('Range');
            $range = $this->documents->readRange(
                $context,
                $node,
                is_string($rangeHeader) ? $rangeHeader : null,
            );

            $headers = [
                'Content-Type' => 'application/pdf',
                'Accept-Ranges' => 'bytes',
                'Content-Length' => (string) strlen($range['bytes']),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
                'X-Vaulter-Api-Version' => '1',
                'X-Vaulter-Pdf-Revision' => $range['revision_id'],
                'ETag' => '"'.$range['sha256'].'"',
            ];

            if ($range['status'] === 206) {
                $headers['Content-Range'] = sprintf('bytes %d-%d/%d', $range['start'], $range['end'], $range['total']);
            }

            return response($range['bytes'], $range['status'], $headers);
        } catch (PdfProblem $problem) {
            $response = $problem->toResponse($this->requestId($request));
            if ($problem->status === 416 && is_int($problem->meta['total'] ?? null)) {
                $response->headers->set('Content-Range', 'bytes */'.$problem->meta['total']);
            }

            return $response;
        } catch (NodeNotFoundException|PermissionDeniedException|ProfileRestrictionException|DriveArchivedException) {
            return new PdfProblem('resource_unavailable', 404)->toResponse($this->requestId($request));
        }
    }

    public function showLayers(Request $request, string $node): JsonResponse
    {
        return $this->respondJson($request, function () use ($request, $node): JsonResponse {
            $context = $this->contexts->resolve($request, $node);
            $meta = $this->documents->metadata($context, $node);

            $tenantId = PdfContextKey::tenantId($context);
            $workspaceId = PdfContextKey::workspaceId($context);
            $canSeeInternal = $this->policy->canFillForm($context, $node);

            $head = $this->saveLayer->headFor($tenantId, $workspaceId, $node, $meta['original_revision_id']);
            $revisions = $this->saveLayer->revisionsFor(
                $tenantId,
                $workspaceId,
                $node,
                $meta['original_revision_id'],
                includeInternal: $canSeeInternal,
            );

            // Post-read ACL re-check before emitting layer data.
            $this->policy->assertCanView($context, $node);

            $headVersion = $head !== null ? $head['head_version'] : 0;
            $generation = $head !== null ? $head['generation'] : 0;
            $etag = PdfContextKey::etag($node, $generation, $headVersion);

            $response = response()->json([
                'data' => [
                    'node_id' => $node,
                    'original_revision_id' => $meta['original_revision_id'],
                    'original_sha256' => $meta['original_sha256'],
                    'head_version' => $headVersion,
                    'generation' => $generation,
                    'last_event_seq' => $head !== null ? $head['last_event_seq'] : 0,
                    'snapshot' => $head !== null ? $head['snapshot'] : ['marks' => [], 'fields' => []],
                    'revisions' => $revisions,
                    'etag' => $etag,
                ],
            ], 200, $this->standardHeaders());
            $response->headers->set('ETag', $etag);

            return $response;
        });
    }

    public function saveLayer(Request $request, string $node): JsonResponse
    {
        return $this->respondJson($request, function () use ($request, $node): JsonResponse {
            $context = $this->contexts->resolve($request, $node);
            $this->policy->assertCanView($context, $node);

            $maxBytesRaw = config('vaulter-pdf.max_layer_payload_bytes', 512 * 1024);
            $maxBytes = is_int($maxBytesRaw) && $maxBytesRaw > 0 ? $maxBytesRaw : 512 * 1024;
            $raw = $request->getContent();
            if (strlen($raw) > $maxBytes) {
                throw new PdfProblem('payload_too_large', 413, 'Layer request payload exceeds limit.');
            }

            $precondition = $this->requireIfMatch($request, $node);
            $body = CanonicalJson::decodeObject($raw);

            $meta = $this->documents->metadata($context, $node);
            $idempotencyKey = $this->resolveIdempotencyKey($request, $body, 'event_id');

            $kind = $this->requireString($body, 'kind', 'invalid_layer_input');
            $markId = $this->requireString($body, 'mark_id', 'invalid_layer_input');
            $page = $this->requireInt($body, 'page', 'invalid_layer_input');
            $rectPt = $this->requireRectPt($body);

            $result = $this->saveLayer->handle($context, [
                'resource_id' => $node,
                'original_revision_id' => $meta['original_revision_id'],
                'original_sha256' => $meta['original_sha256'],
                'expected_version' => $precondition['head_version'],
                'expected_generation' => $precondition['generation'],
                'event_id' => $idempotencyKey,
                'mark_id' => $markId,
                'expected_mark_version' => is_int($body['expected_mark_version'] ?? null) ? $body['expected_mark_version'] : 0,
                'kind' => $kind,
                'page' => $page,
                'rect_pt' => $rectPt,
                'body' => is_string($body['body'] ?? null) ? $body['body'] : '',
                'parent_id' => is_string($body['parent_id'] ?? null) ? $body['parent_id'] : null,
                'is_internal' => ($body['is_internal'] ?? false) === true,
                'field_name' => is_string($body['field_name'] ?? null) ? $body['field_name'] : null,
                'field_value' => is_string($body['field_value'] ?? null) || is_bool($body['field_value'] ?? null)
                    ? $body['field_value']
                    : null,
            ]);

            if ($result['status'] === 'conflict') {
                throw new PdfProblem(
                    'precondition_failed',
                    412,
                    'PDF layer head version changed before save.',
                    retryable: true,
                    meta: [
                        'current_version' => is_int($result['current_version'] ?? null) ? $result['current_version'] : 0,
                        'current_generation' => is_int($result['current_generation'] ?? null) ? $result['current_generation'] : 0,
                    ],
                );
            }

            $status = $result['status'] === 'saved' ? 201 : 200;
            $response = response()->json(['data' => $result], $status, $this->standardHeaders());
            if (is_string($result['etag'] ?? null) && $result['etag'] !== '') {
                $response->headers->set('ETag', $result['etag']);
            }

            return $response;
        });
    }

    public function mergeLayer(Request $request, string $node): JsonResponse
    {
        return $this->respondJson($request, function () use ($request, $node): JsonResponse {
            $context = $this->contexts->resolve($request, $node);
            $this->policy->assertCanView($context, $node);

            $maxBytesRaw = config('vaulter-pdf.max_merge_payload_bytes', 2 * 1024 * 1024);
            $maxBytes = is_int($maxBytesRaw) && $maxBytesRaw > 0 ? $maxBytesRaw : 2 * 1024 * 1024;
            $raw = $request->getContent();
            if (strlen($raw) > $maxBytes) {
                throw new PdfProblem('payload_too_large', 413, 'Layer merge payload exceeds limit.');
            }

            $precondition = $this->requireIfMatch($request, $node);
            $body = CanonicalJson::decodeObject($raw);
            $meta = $this->documents->metadata($context, $node);
            $operationId = $this->resolveIdempotencyKey($request, $body, 'operation_id');

            $candidate = $body['candidate'] ?? null;
            if (!is_array($candidate)) {
                throw new PdfProblem('invalid_merge_input', 422, 'candidate object is required.');
            }
            /** @var array<string, mixed> $candidate */
            $originalSha256 = is_string($body['original_sha256'] ?? null) && trim($body['original_sha256']) !== ''
                ? strtolower(trim($body['original_sha256']))
                : $meta['original_sha256'];

            $pending = [];
            if (is_array($body['local_pending_events'] ?? null)) {
                foreach ($body['local_pending_events'] as $event) {
                    if (is_array($event)) {
                        /** @var array<string, mixed> $event */
                        $pending[] = $event;
                    }
                }
            }

            $result = $this->mergeLayer->handle($context, [
                'resource_id' => $node,
                'original_revision_id' => $meta['original_revision_id'],
                'original_sha256' => $originalSha256,
                'operation_id' => $operationId,
                'expected_layer_revision' => $precondition['head_version'],
                'expected_generation' => $precondition['generation'],
                'candidate' => $candidate,
                'acked_seq' => is_int($body['acked_seq'] ?? null) ? $body['acked_seq'] : 0,
                'local_pending_events' => $pending,
            ]);

            if ($result['status'] === 'copy') {
                throw new PdfProblem('pdf_changed', 409, 'Underlying PDF changed; rebase or export a copy.');
            }

            if ($result['status'] === 'stale_remote') {
                throw new PdfProblem(
                    'precondition_failed',
                    412,
                    'PDF layer revision or generation changed before merge commit.',
                    retryable: true,
                    meta: [
                        'current_layer_revision' => is_int($result['current_layer_revision'] ?? null) ? $result['current_layer_revision'] : 0,
                        'current_generation' => is_int($result['current_generation'] ?? null) ? $result['current_generation'] : 0,
                    ],
                );
            }

            $response = response()->json(['data' => $result], 200, $this->standardHeaders());
            if (is_string($result['etag'] ?? null) && $result['etag'] !== '') {
                $response->headers->set('ETag', $result['etag']);
            }

            return $response;
        });
    }

    public function createExport(Request $request, string $node): JsonResponse
    {
        return $this->respondJson($request, function () use ($request, $node): JsonResponse {
            $context = $this->contexts->resolve($request, $node);
            $this->policy->assertCanExportCopy($context, $node);

            $maxBytesRaw = config('vaulter-pdf.max_layer_payload_bytes', 512 * 1024);
            $maxBytes = is_int($maxBytesRaw) && $maxBytesRaw > 0 ? $maxBytesRaw : 512 * 1024;
            $raw = $request->getContent();
            if (strlen($raw) > $maxBytes) {
                throw new PdfProblem('payload_too_large', 413, 'Export request payload exceeds limit.');
            }

            $body = trim($raw) === '' ? [] : CanonicalJson::decodeObject($raw);
            $idempotencyHeader = $request->header('Idempotency-Key');
            $operationId = is_string($idempotencyHeader) && trim($idempotencyHeader) !== ''
                ? trim($idempotencyHeader)
                : (is_string($body['operation_id'] ?? null) && trim($body['operation_id']) !== '' ? trim($body['operation_id']) : null);

            $masks = [];
            if (is_array($body['redaction_masks'] ?? null)) {
                foreach ($body['redaction_masks'] as $mask) {
                    if (!is_array($mask)) {
                        throw new PdfProblem('invalid_export_input', 422, 'Each redaction mask must be an object.');
                    }
                    $page = $mask['page'] ?? null;
                    $x = $mask['x'] ?? null;
                    $y = $mask['y'] ?? null;
                    $width = $mask['width'] ?? null;
                    $height = $mask['height'] ?? null;
                    if (!is_int($page) || $page < 1
                        || (!is_int($x) && !is_float($x)) || !is_finite((float) $x)
                        || (!is_int($y) && !is_float($y)) || !is_finite((float) $y)
                        || (!is_int($width) && !is_float($width)) || !is_finite((float) $width) || (float) $width <= 0.0
                        || (!is_int($height) && !is_float($height)) || !is_finite((float) $height) || (float) $height <= 0.0) {
                        throw new PdfProblem('invalid_export_input', 422, 'Redaction mask coordinates must be finite positive dimensions.');
                    }
                    $masks[] = [
                        'page' => $page,
                        'x' => (float) $x,
                        'y' => (float) $y,
                        'width' => (float) $width,
                        'height' => (float) $height,
                    ];
                }
            }

            $options = [
                'resource_id' => $node,
                'include_comments' => ($body['include_comments'] ?? false) === true,
                'include_internal_threads' => ($body['include_internal_threads'] ?? false) === true,
                'redaction_masks' => $masks,
            ];
            if ($operationId !== null) {
                $options['operation_id'] = $operationId;
            }

            $result = $this->exportCopy->handle($context, $options);
            $status = ($result['idempotent'] ?? false) === true ? 200 : 201;

            return response()->json(['data' => $result], $status, $this->standardHeaders());
        });
    }

    public function showExport(Request $request, string $node, string $job): JsonResponse
    {
        return $this->respondJson($request, function () use ($request, $node, $job): JsonResponse {
            $context = $this->contexts->resolve($request, $node);
            $result = $this->exportCopy->findJob($context, $node, $job);

            return response()->json(['data' => $result], 200, $this->standardHeaders());
        });
    }

    /**
     * @param Closure(): JsonResponse $call
     */
    private function respondJson(Request $request, Closure $call): JsonResponse
    {
        try {
            return $call();
        } catch (PdfProblem $problem) {
            return $problem->toResponse($this->requestId($request));
        } catch (NodeNotFoundException|PermissionDeniedException|ProfileRestrictionException|DriveArchivedException) {
            return new PdfProblem('resource_unavailable', 404)->toResponse($this->requestId($request));
        }
    }

    /**
     * @return array{generation: int, head_version: int}
     */
    private function requireIfMatch(Request $request, string $node): array
    {
        $raw = $request->header('If-Match');
        if (!is_string($raw) || trim($raw) === '') {
            $raw = $request->header('X-Vaulter-If-Match');
        }
        if (!is_string($raw) || trim($raw) === '') {
            throw new PdfProblem('precondition_required', 428, 'If-Match or X-Vaulter-If-Match header is required.');
        }

        $parsed = PdfContextKey::parseEtag($raw, $node);
        if ($parsed === null) {
            throw new PdfProblem('precondition_failed', 412, 'Invalid or mismatched strong ETag precondition.');
        }

        return $parsed;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function resolveIdempotencyKey(Request $request, array $body, string $fallbackField): string
    {
        $header = $request->header('Idempotency-Key');
        $key = is_string($header) && trim($header) !== ''
            ? trim($header)
            : (is_string($body[$fallbackField] ?? null) ? trim($body[$fallbackField]) : '');

        if ($key === '' || strlen($key) > 191) {
            throw new PdfProblem('invalid_layer_input', 422, sprintf('Idempotency-Key header or %s body field is required.', $fallbackField));
        }

        return $key;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function requireString(array $body, string $field, string $errorCode): string
    {
        $val = $body[$field] ?? null;
        if (!is_string($val) || trim($val) === '') {
            throw new PdfProblem($errorCode, 422, sprintf('Field "%s" must be a non-empty string.', $field));
        }

        return trim($val);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function requireInt(array $body, string $field, string $errorCode): int
    {
        $val = $body[$field] ?? null;
        if (!is_int($val)) {
            throw new PdfProblem($errorCode, 422, sprintf('Field "%s" must be an integer.', $field));
        }

        return $val;
    }

    /**
     * @param  array<string, mixed>                          $body
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function requireRectPt(array $body): array
    {
        $rect = $body['rect_pt'] ?? null;
        if (!is_array($rect) || count($rect) !== 4 || !array_is_list($rect)) {
            throw new PdfProblem('invalid_layer_input', 422, 'Field "rect_pt" must be a 4-element numeric tuple.');
        }

        $coords = [];
        foreach ($rect as $coord) {
            if ((!is_int($coord) && !is_float($coord)) || !is_finite((float) $coord)) {
                throw new PdfProblem('invalid_layer_input', 422, 'rect_pt coordinates must be finite numbers.');
            }
            $coords[] = (float) $coord;
        }

        return [$coords[0], $coords[1], $coords[2], $coords[3]];
    }

    /**
     * @return array<string, string>
     */
    private function standardHeaders(): array
    {
        return [
            'Cache-Control' => 'private, no-store',
            'X-Vaulter-Api-Version' => '1',
        ];
    }

    private function requestId(Request $request): string
    {
        $id = $request->header('X-Request-Id');

        return is_string($id) ? $id : '';
    }
}

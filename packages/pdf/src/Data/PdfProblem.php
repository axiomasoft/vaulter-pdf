<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Data;

use Illuminate\Http\JsonResponse;
use Packman\Attributes\Api;
use RuntimeException;

#[Api(since: '1.0')]
final class PdfProblem extends RuntimeException
{
    /**
     * @param array<string, scalar|null> $meta
     */
    public function __construct(
        public readonly string $problem,
        public readonly int $status,
        public readonly string $detail = '',
        public readonly bool $retryable = false,
        public readonly array $meta = [],
    ) {
        parent::__construct($detail !== '' ? $detail : $problem, $status);
    }

    public function toResponse(string $requestId = ''): JsonResponse
    {
        $payload = [
            'type' => 'urn:vaulter:pdf:problem:'.$this->problem,
            'title' => $this->title(),
            'status' => $this->status,
            'code' => $this->problem,
            'detail' => $this->detail !== '' ? $this->detail : $this->title(),
            'retryable' => $this->retryable,
            'request_id' => $requestId,
        ];

        if ($this->meta !== []) {
            $payload['meta'] = $this->meta;
        }

        return response()->json($payload, $this->status, [
            'Content-Type' => 'application/problem+json',
            'Cache-Control' => 'private, no-store',
            'X-Vaulter-Api-Version' => '1',
        ]);
    }

    private function title(): string
    {
        return match ($this->problem) {
            'resource_unavailable' => 'PDF resource is unavailable.',
            'forbidden' => 'Operation is forbidden for the current actor.',
            'precondition_required' => 'An If-Match or X-Vaulter-If-Match precondition header is required.',
            'precondition_failed' => 'The PDF layer version precondition failed.',
            'idempotency_payload_mismatch' => 'Idempotency key was reused with a different payload.',
            'payload_too_large' => 'Request payload exceeds the configured byte limit.',
            'invalid_layer_input' => 'Layer payload validation failed.',
            'invalid_merge_input' => 'Layer merge payload validation failed.',
            'invalid_export_input' => 'PDF export request validation failed.',
            'pdf_changed' => 'Underlying PDF revision changed; export or rebase required.',
            'range_not_satisfiable' => 'Requested byte range cannot be satisfied.',
            'unsupported_media_type' => 'Target node is not a canonical application/pdf file.',
            'layer_writes_disabled' => 'PDF layer writes are disabled by configuration.',
            default => ucfirst(str_replace('_', ' ', $this->problem)).'.',
        };
    }
}

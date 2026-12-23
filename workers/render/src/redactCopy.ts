import { sha256Hex } from './convert.ts';
import type { PagePlan, RedactionMaskRect } from './pagePlan.ts';
import { validateMaskCoordinates } from './pagePlan.ts';

export const INCREMENTAL_SAVE_FORBIDDEN = true;
export const REDACTION_SCOPE_WARNING =
  'Redaction applies only to the marked regions of the derived copy and does not delete source revisions.';

export interface RedactionConfirmation {
  acceptedLossOfSearch: boolean;
  acceptedLossOfForms: boolean;
  acceptedLossOfLinks: boolean;
  acceptedLossOfSignatures: boolean;
  acceptedLossOfAccessibility: boolean;
}

export interface ReusedObjectRisk {
  objectId: string;
  kind: 'reused_image' | 'complex_form' | 'ambiguous_xobject';
  instanceIds: string[];
  reason: string;
}

export interface RenderedPageSurface {
  instanceId: string;
  outputPage: number;
  widthPx: number;
  heightPx: number;
  maskedRects: RedactionMaskRect[];
  surfaceDigest: string;
  opaqueMaskCoverage: boolean;
}

export interface RedactedContainerPayload {
  schemaVersion: '1.0';
  derivedId: string;
  rebuiltFromScratch: true;
  incrementalSaveUsed: false;
  stripped: {
    metadata: true;
    layers: true;
    attachments: true;
    ocrText: true;
    history: true;
    previousRevisions: true;
    originalDictionary: true;
    links: true;
    forms: true;
    signatures: true;
  };
  pages: RenderedPageSurface[];
  streams: Array<{ id: string; kind: 'raster_surface'; instanceId: string; digest: string }>;
  warnings: string[];
}

export interface RedactCopyRequest {
  plan: PagePlan;
  masks: RedactionMaskRect[];
  confirmation: RedactionConfirmation;
  reusedObjects?: ReusedObjectRisk[];
  incremental?: boolean;
  signal?: AbortSignal;
  renderSurface: (entry: PagePlan['entries'][number], masks: RedactionMaskRect[]) => RenderedPageSurface;
}

export interface RedactCopyResult {
  derivedId: string;
  derivedSha256: string;
  containerBytes: Uint8Array;
  container: RedactedContainerPayload;
  warnings: string[];
  published: boolean;
}

export function assertRedactionConfirmation(confirmation: RedactionConfirmation): void {
  const checks: Array<[boolean, string]> = [
    [confirmation.acceptedLossOfSearch, 'confirmation_required:search'],
    [confirmation.acceptedLossOfForms, 'confirmation_required:forms'],
    [confirmation.acceptedLossOfLinks, 'confirmation_required:links'],
    [confirmation.acceptedLossOfSignatures, 'confirmation_required:signatures'],
    [confirmation.acceptedLossOfAccessibility, 'confirmation_required:accessibility'],
  ];
  for (const [ok, code] of checks) {
    if (!ok) {
      throw new Error(code);
    }
  }
}

export function auditRedactionPreconditions(
  plan: PagePlan,
  masks: RedactionMaskRect[],
  reusedObjects: ReusedObjectRisk[] = [],
): void {
  if (plan.operation !== 'redact') {
    throw new Error(`invalid_operation_for_redaction:${plan.operation}`);
  }
  validateMaskCoordinates(plan, masks);

  const targetedInstances = new Set(masks.map((m) => m.instanceId));
  for (const risk of reusedObjects) {
    const overlaps = risk.instanceIds.some((id) => targetedInstances.has(id));
    if (overlaps || risk.kind === 'complex_form' || risk.kind === 'ambiguous_xobject') {
      throw new Error(`redaction_rejected:${risk.kind}:${risk.objectId}:${risk.reason}`);
    }
  }
}

export function redactCopy(request: RedactCopyRequest): RedactCopyResult {
  if (request.incremental === true) {
    throw new Error('incremental_save_forbidden');
  }
  if (request.signal?.aborted) {
    throw new Error('redaction_aborted');
  }

  assertRedactionConfirmation(request.confirmation);
  // Stage 1: validate every mask and reused object BEFORE any surface render or write.
  auditRedactionPreconditions(request.plan, request.masks, request.reusedObjects ?? []);

  const masksByInstance = new Map<string, RedactionMaskRect[]>();
  for (const mask of request.masks) {
    const list = masksByInstance.get(mask.instanceId) ?? [];
    list.push(mask);
    masksByInstance.set(mask.instanceId, list);
  }

  // Stage 2: render fresh raster surfaces only, apply opaque masks, never copy source dict/layers/attachments.
  const pages: RenderedPageSurface[] = [];
  const streams: RedactedContainerPayload['streams'] = [];

  for (const entry of request.plan.entries) {
    if (request.signal?.aborted) {
      throw new Error('redaction_aborted');
    }
    const instanceMasks = masksByInstance.get(entry.instanceId) ?? [];
    const surface = request.renderSurface(entry, instanceMasks);
    if (!surface.opaqueMaskCoverage && instanceMasks.length > 0) {
      throw new Error(`incomplete_mask_coverage:${entry.instanceId}`);
    }
    pages.push(surface);
    streams.push({
      id: `surface-${entry.outputPage}`,
      kind: 'raster_surface',
      instanceId: entry.instanceId,
      digest: surface.surfaceDigest,
    });
  }

  if (request.signal?.aborted) {
    throw new Error('redaction_aborted');
  }

  const warnings = [...request.plan.warnings, REDACTION_SCOPE_WARNING];
  const provisionalPayload = JSON.stringify({
    pages,
    streams,
    warnings,
  });
  const derivedSha256 = sha256Hex(new TextEncoder().encode(provisionalPayload));
  const derivedId = `derived-${derivedSha256.slice(0, 16)}`;

  const container: RedactedContainerPayload = {
    schemaVersion: '1.0',
    derivedId,
    rebuiltFromScratch: true,
    incrementalSaveUsed: false,
    stripped: {
      metadata: true,
      layers: true,
      attachments: true,
      ocrText: true,
      history: true,
      previousRevisions: true,
      originalDictionary: true,
      links: true,
      forms: true,
      signatures: true,
    },
    pages,
    streams,
    warnings,
  };

  const containerBytes = new TextEncoder().encode(JSON.stringify(container));
  const finalSha256 = sha256Hex(containerBytes);

  return {
    derivedId,
    derivedSha256: finalSha256,
    containerBytes,
    container,
    warnings,
    published: true,
  };
}

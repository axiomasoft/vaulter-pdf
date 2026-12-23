import type { RedactedContainerPayload } from './redactCopy.ts';

export interface VerifyCopyIssue {
  code: string;
  message: string;
}

export interface VerifyCopyOptions {
  expectedPageCount: number;
  expectedMaskedInstances: string[];
  forbiddenSentinels?: string[];
  originalSha256s?: string[];
  derivedSha256?: string;
}

export interface VerifyCopyResult {
  ok: boolean;
  issues: VerifyCopyIssue[];
}

export function verifyCopy(
  containerBytes: Uint8Array,
  options: VerifyCopyOptions,
): VerifyCopyResult {
  const issues: VerifyCopyIssue[] = [];
  const rawText = new TextDecoder().decode(containerBytes);

  let parsed: Partial<RedactedContainerPayload>;
  try {
    parsed = JSON.parse(rawText) as Partial<RedactedContainerPayload>;
  } catch {
    return {
      ok: false,
      issues: [{ code: 'unparseable_container', message: 'Independent verifier could not parse container.' }],
    };
  }

  if (parsed.rebuiltFromScratch !== true) {
    issues.push({ code: 'not_rebuilt_from_scratch', message: 'Container was not rebuilt from scratch.' });
  }
  if (parsed.incrementalSaveUsed !== false) {
    issues.push({ code: 'incremental_save_detected', message: 'Incremental save is forbidden for redacted copies.' });
  }

  if (options.derivedSha256 && options.originalSha256s?.includes(options.derivedSha256)) {
    issues.push({ code: 'derived_matches_original', message: 'Derived copy digest must differ from source digests.' });
  }

  const requiredStripped: Array<keyof RedactedContainerPayload['stripped']> = [
    'metadata',
    'layers',
    'attachments',
    'ocrText',
    'history',
    'previousRevisions',
    'originalDictionary',
    'links',
    'forms',
    'signatures',
  ];
  for (const key of requiredStripped) {
    if (parsed.stripped?.[key] !== true) {
      issues.push({ code: `unstripped_${key}`, message: `Forbidden source structure not stripped: ${key}` });
    }
  }

  const pages = Array.isArray(parsed.pages) ? parsed.pages : [];
  if (pages.length !== options.expectedPageCount) {
    issues.push({
      code: 'page_count_mismatch',
      message: `Expected ${options.expectedPageCount} pages, got ${pages.length}.`,
    });
  }

  const streams = Array.isArray(parsed.streams) ? parsed.streams : [];
  for (const stream of streams) {
    if (!stream || stream.kind !== 'raster_surface') {
      issues.push({
        code: 'unknown_stream_detected',
        message: `Unexpected stream kind: ${String(stream?.kind)}`,
      });
    }
  }

  for (const instanceId of options.expectedMaskedInstances) {
    const page = pages.find((p) => p.instanceId === instanceId);
    if (!page) {
      issues.push({ code: 'missing_masked_page', message: `Masked instance missing: ${instanceId}` });
    } else if (!page.opaqueMaskCoverage) {
      issues.push({ code: 'uncovered_mask', message: `Mask coverage incomplete on: ${instanceId}` });
    }
  }

  for (const sentinel of options.forbiddenSentinels ?? []) {
    if (sentinel.length > 0 && rawText.includes(sentinel)) {
      issues.push({ code: 'sentinel_leaked', message: `Forbidden sentinel found in derived copy.` });
    }
  }

  return {
    ok: issues.length === 0,
    issues,
  };
}

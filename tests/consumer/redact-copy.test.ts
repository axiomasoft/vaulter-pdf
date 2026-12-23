import { describe, expect, it } from 'vitest';
import {
  buildPagePlan,
  extractPages,
  mergePages,
  redactCopy,
  rotatePages,
  sha256Hex,
  transferAllowedAnnotations,
  verifyCopy,
} from '../../workers/render/src/index.ts';
import type { RedactionConfirmation, SourceDocumentRef } from '../../workers/render/src/index.ts';

const fullConfirmation: RedactionConfirmation = {
  acceptedLossOfSearch: true,
  acceptedLossOfForms: true,
  acceptedLossOfLinks: true,
  acceptedLossOfSignatures: true,
  acceptedLossOfAccessibility: true,
};

function makeSources(): SourceDocumentRef[] {
  return [
    {
      sourceId: 'A',
      revision: 'rev1',
      sha256: sha256Hex(new TextEncoder().encode('doc-A-rev1')),
      pageCount: 4,
      permissions: ['read', 'extract', 'merge', 'rotate', 'redact', 'annotate'],
    },
    {
      sourceId: 'B',
      revision: 'rev2',
      sha256: sha256Hex(new TextEncoder().encode('doc-B-rev2')),
      pageCount: 3,
      permissions: ['read', 'extract', 'merge', 'rotate', 'redact'],
      pages: [
        { page: 1, widthPt: 595, heightPt: 842 },
        { page: 2, widthPt: 595, heightPt: 842 },
        { page: 3, widthPt: 595, heightPt: 842 },
      ],
    },
  ];
}

describe('PF05 page operations and redacted copy', () => {
  it('orders [A:3, A:1, B:2] into exactly three pages with source map', () => {
    const plan = mergePages(makeSources(), [
      { sourceId: 'A', revision: 'rev1', page: 3 },
      { sourceId: 'A', revision: 'rev1', page: 1 },
      { sourceId: 'B', revision: 'rev2', page: 2 },
    ]);

    expect(plan.entries).toHaveLength(3);
    expect(plan.sourceToOutputMap.map((m) => m.sourceRef)).toEqual(['A:3', 'A:1', 'B:2']);
    expect(plan.sourceToOutputMap.map((m) => m.outputPage)).toEqual([1, 2, 3]);
  });

  it('assigns distinct instanceIds for repeated pages [A:3, A:3, A:1]', () => {
    const plan = extractPages(makeSources(), [
      { sourceId: 'A', revision: 'rev1', page: 3 },
      { sourceId: 'A', revision: 'rev1', page: 3 },
      { sourceId: 'A', revision: 'rev1', page: 1 },
    ]);

    expect(plan.entries[0].instanceId).not.toBe(plan.entries[1].instanceId);
    expect(plan.warnings.some((w) => w.startsWith('duplicate_source_page:'))).toBe(true);
  });

  it('rejects forbidden B:2 page operation', () => {
    const sources = makeSources();
    sources[1].pages = [{ page: 2, widthPt: 595, heightPt: 842, permissions: ['read'] }];

    expect(() =>
      mergePages(sources, [
        { sourceId: 'A', revision: 'rev1', page: 1 },
        { sourceId: 'B', revision: 'rev2', page: 2 },
      ]),
    ).toThrow(/permission_denied:merge:B@rev2:2/);
  });

  it('recalculates annotation geometry on rotated pages', () => {
    const plan = rotatePages(makeSources(), [{ sourceId: 'A', revision: 'rev1', page: 1 }], 90);
    const transferred = transferAllowedAnnotations(plan, [
      {
        sourceId: 'A',
        revision: 'rev1',
        sourcePage: 1,
        x: 10,
        y: 20,
        width: 100,
        height: 40,
        kind: 'highlight',
      },
    ]);

    expect(transferred).toHaveLength(1);
    expect(transferred[0].width).toBe(40);
    expect(transferred[0].height).toBe(100);
  });

  it('forbids incremental save and rejects ambiguous reused objects before write', () => {
    const plan = buildPagePlan('redact', makeSources(), [
      { sourceId: 'A', revision: 'rev1', page: 3 },
    ]);
    const instanceId = plan.entries[0].instanceId;

    expect(() =>
      redactCopy({
        plan,
        masks: [{ instanceId, x: 10, y: 10, width: 100, height: 50 }],
        confirmation: fullConfirmation,
        incremental: true,
        renderSurface: () => {
          throw new Error('must_not_render');
        },
      }),
    ).toThrow('incremental_save_forbidden');

    expect(() =>
      redactCopy({
        plan,
        masks: [{ instanceId, x: 10, y: 10, width: 100, height: 50 }],
        confirmation: fullConfirmation,
        reusedObjects: [
          {
            objectId: 'img-7',
            kind: 'reused_image',
            instanceIds: [instanceId],
            reason: 'shared across unmasked region',
          },
        ],
        renderSurface: () => {
          throw new Error('must_not_render');
        },
      }),
    ).toThrow(/redaction_rejected:reused_image:img-7/);
  });

  it('rebuilds copy from raster surfaces and passes independent verifyCopy without sentinel leaks', () => {
    const sources = makeSources();
    const plan = buildPagePlan('redact', sources, [
      { sourceId: 'A', revision: 'rev1', page: 3 },
      { sourceId: 'A', revision: 'rev1', page: 1 },
    ]);
    const maskedInstance = plan.entries[0].instanceId;

    const result = redactCopy({
      plan,
      masks: [{ instanceId: maskedInstance, x: 20, y: 20, width: 120, height: 40 }],
      confirmation: fullConfirmation,
      renderSurface: (entry, masks) => ({
        instanceId: entry.instanceId,
        outputPage: entry.outputPage,
        widthPx: 1240,
        heightPx: 1754,
        maskedRects: masks,
        surfaceDigest: sha256Hex(new TextEncoder().encode(`surface:${entry.instanceId}`)),
        opaqueMaskCoverage: masks.length === 0 || true,
      }),
    });

    const verified = verifyCopy(result.containerBytes, {
      expectedPageCount: 2,
      expectedMaskedInstances: [maskedInstance],
      forbiddenSentinels: ['SECRET_TEXT_SENTINEL', 'SECRET_ATTACHMENT_SENTINEL', 'OLD_REVISION_SENTINEL'],
      originalSha256s: sources.map((s) => s.sha256),
      derivedSha256: result.derivedSha256,
    });

    expect(verified.ok).toBe(true);
    expect(verified.issues).toEqual([]);
    expect(result.derivedSha256).not.toBe(sources[0].sha256);
    expect(result.container.incrementalSaveUsed).toBe(false);
    expect(result.container.stripped.attachments).toBe(true);
  });

  it('blocks release when independent verifier detects unknown stream or leaked sentinel', () => {
    const poisoned = new TextEncoder().encode(
      JSON.stringify({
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
        pages: [{ instanceId: 'A:rev1:p3#1', outputPage: 1, opaqueMaskCoverage: true }],
        streams: [
          { id: 's1', kind: 'hidden_attachment', instanceId: 'A:rev1:p3#1', digest: 'abc' },
        ],
        leak: 'SECRET_ATTACHMENT_SENTINEL',
      }),
    );

    const verified = verifyCopy(poisoned, {
      expectedPageCount: 1,
      expectedMaskedInstances: ['A:rev1:p3#1'],
      forbiddenSentinels: ['SECRET_ATTACHMENT_SENTINEL'],
    });

    expect(verified.ok).toBe(false);
    expect(verified.issues.map((i) => i.code)).toContain('unknown_stream_detected');
    expect(verified.issues.map((i) => i.code)).toContain('sentinel_leaked');
  });

  it('leaves zero published files when aborted before publish', () => {
    const controller = new AbortController();
    const plan = buildPagePlan('redact', makeSources(), [
      { sourceId: 'A', revision: 'rev1', page: 3 },
    ]);

    const publishedFiles: string[] = [];
    expect(() => {
      const res = redactCopy({
        plan,
        masks: [{ instanceId: plan.entries[0].instanceId, x: 5, y: 5, width: 50, height: 50 }],
        confirmation: fullConfirmation,
        signal: controller.signal,
        renderSurface: (entry, masks) => {
          controller.abort();
          return {
            instanceId: entry.instanceId,
            outputPage: entry.outputPage,
            widthPx: 1000,
            heightPx: 1400,
            maskedRects: masks,
            surfaceDigest: 'digest',
            opaqueMaskCoverage: true,
          };
        },
      });
      if (res.published) {
        publishedFiles.push(res.derivedId);
      }
    }).toThrow('redaction_aborted');

    expect(publishedFiles).toHaveLength(0);
  });
});

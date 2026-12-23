import { describe, expect, it } from 'vitest';
import { existsSync } from 'node:fs';
import {
  convertDocxToPdf,
  sha256Hex,
  verifyProfileQualification,
  type QualificationManifest,
} from '../../workers/render/src/index.ts';

const manifest: QualificationManifest = {
  schemaVersion: '1.0',
  engine: {
    name: 'libreoffice-headless',
    version: '24.8.3',
    buildSha256: 'a'.repeat(64),
  },
  profiles: [
    {
      id: 'act-ru-v1',
      locale: 'ru_RU',
      templateVersion: 'act-template/1',
      templateSha256: 'b'.repeat(64),
      fonts: [{ family: 'DejaVu Sans', sha256: 'c'.repeat(64) }],
      status: 'qualified',
      corpusReference: 'synthetic-act-pf02',
    },
    {
      id: 'real-template-e08',
      locale: 'ru_RU',
      templateVersion: 'e08-template/1',
      templateSha256: 'd'.repeat(64),
      fonts: [{ family: 'PT Serif', sha256: 'e'.repeat(64) }],
      status: 'pending_reference',
    },
  ],
};

describe('PF02 renderer qualification & conversion', () => {
  it('returns empty version when a single font digest changes in one profile', () => {
    const ok = verifyProfileQualification(manifest, 'act-ru-v1', {
      engineBuildSha256: 'a'.repeat(64),
      templateSha256: 'b'.repeat(64),
      fonts: { 'DejaVu Sans': 'c'.repeat(64) },
      locale: 'ru_RU',
    });
    expect(ok.qualified).toBe(true);
    expect(ok.version).toBe('libreoffice-headless/24.8.3+act-ru-v1');

    const badFont = verifyProfileQualification(manifest, 'act-ru-v1', {
      engineBuildSha256: 'a'.repeat(64),
      templateSha256: 'b'.repeat(64),
      fonts: { 'DejaVu Sans': 'f'.repeat(64) },
      locale: 'ru_RU',
    });
    expect(badFont.qualified).toBe(false);
    expect(badFont.version).toBe('');
    expect(badFont.templateVersion).toBe('');
    expect(badFont.mismatches).toContain('font_digest_mismatch:DejaVu Sans');
  });

  it('keeps real template qualification open without approved E08 reference', () => {
    const pending = verifyProfileQualification(manifest, 'real-template-e08', {
      engineBuildSha256: 'a'.repeat(64),
      templateSha256: 'd'.repeat(64),
      fonts: { 'PT Serif': 'e'.repeat(64) },
      locale: 'ru_RU',
    });
    expect(pending.qualified).toBe(false);
    expect(pending.mismatches).toContain('profile_not_qualified:pending_reference');
  });

  it('reports page diagnostics and removes temporary directory on abort', async () => {
    const docx = new TextEncoder().encode('PK-fake-docx');
    const docxSha = sha256Hex(docx);
    const controller = new AbortController();
    let capturedDir = '';

    await expect(
      convertDocxToPdf(
        { docxBytes: docx, docxSha256: docxSha, profileId: 'act-ru-v1', signal: controller.signal },
        async (workDir) => {
          capturedDir = workDir;
          controller.abort();
          return new Uint8Array();
        },
        () => ({ openable: false, pageCount: 0, pages: [] }),
      ),
    ).rejects.toThrow('conversion_aborted');

    expect(capturedDir).not.toBe('');
    expect(existsSync(capturedDir)).toBe(false);

    const res = await convertDocxToPdf(
      {
        docxBytes: docx,
        docxSha256: docxSha,
        profileId: 'act-ru-v1',
        expectedTexts: ['Итого 12 345,67 ₽'],
      },
      async () => new TextEncoder().encode('%PDF-1.4\n%%EOF\n'),
      () => ({ openable: true, pageCount: 2, pages: ['Итого 12 345,67 ₽', ''] }),
    );
    expect(res.pageCount).toBe(2);
    expect(res.diagnostics).toEqual([
      { page: 2, code: 'empty_page_text', message: 'Page 2 has empty text layer.' },
    ]);
  });
});

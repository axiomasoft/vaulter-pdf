import { createHash } from 'node:crypto';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

export interface FontDigest {
  family: string;
  sha256: string;
}

export interface QualificationProfile {
  id: string;
  locale: string;
  templateVersion: string;
  templateSha256: string;
  fonts: FontDigest[];
  status: 'qualified' | 'suspended' | 'pending_reference';
  corpusReference?: string;
}

export interface QualificationManifest {
  schemaVersion: '1.0';
  engine: {
    name: string;
    version: string;
    buildSha256: string;
  };
  profiles: QualificationProfile[];
}

export interface PageDiagnostic {
  page: number;
  code: string;
  message: string;
}

export interface IndependentPdfRead {
  openable: boolean;
  pageCount: number;
  pages: string[];
}

export interface ConvertRequest {
  docxBytes: Uint8Array;
  docxSha256: string;
  profileId: string;
  expectedTexts?: string[];
  signal?: AbortSignal;
}

export interface ConvertResult {
  pdfBytes: Uint8Array;
  pdfSha256: string;
  pageCount: number;
  diagnostics: PageDiagnostic[];
}

export function sha256Hex(bytes: Uint8Array): string {
  return createHash('sha256').update(bytes).digest('hex');
}

export function verifyProfileQualification(
  manifest: QualificationManifest,
  profileId: string,
  env: {
    engineBuildSha256: string;
    templateSha256: string;
    fonts: Record<string, string>;
    locale?: string;
  },
): { qualified: boolean; version: string; templateVersion: string; mismatches: string[] } {
  const profile = manifest.profiles.find((p) => p.id === profileId);
  if (!profile) {
    return { qualified: false, version: '', templateVersion: '', mismatches: ['profile_not_found'] };
  }

  const mismatches: string[] = [];
  if (profile.status !== 'qualified') {
    mismatches.push(`profile_not_qualified:${profile.status}`);
  }
  if (manifest.engine.buildSha256.toLowerCase() !== env.engineBuildSha256.toLowerCase()) {
    mismatches.push('engine_build_mismatch');
  }
  if (profile.templateSha256.toLowerCase() !== env.templateSha256.toLowerCase()) {
    mismatches.push('template_digest_mismatch');
  }
  if (env.locale !== undefined && env.locale !== profile.locale) {
    mismatches.push('locale_mismatch');
  }
  for (const font of profile.fonts) {
    const actual = env.fonts[font.family];
    if (!actual || actual.toLowerCase() !== font.sha256.toLowerCase()) {
      mismatches.push(`font_digest_mismatch:${font.family}`);
    }
  }

  if (mismatches.length > 0) {
    return { qualified: false, version: '', templateVersion: '', mismatches };
  }

  return {
    qualified: true,
    version: `${manifest.engine.name}/${manifest.engine.version}+${profile.id}`,
    templateVersion: profile.templateVersion,
    mismatches: [],
  };
}

export async function convertDocxToPdf(
  request: ConvertRequest,
  engine: (workDir: string, inputPath: string, signal?: AbortSignal) => Promise<Uint8Array>,
  reader: (pdfBytes: Uint8Array) => IndependentPdfRead,
): Promise<ConvertResult> {
  if (sha256Hex(request.docxBytes) !== request.docxSha256.toLowerCase()) {
    throw new Error('source_digest_mismatch');
  }

  const workDir = mkdtempSync(join(tmpdir(), 'vaulter-pdf-worker-'));
  const inputPath = join(workDir, 'input.docx');
  try {
    if (request.signal?.aborted) {
      throw new Error('conversion_aborted');
    }
    writeFileSync(inputPath, request.docxBytes);

    const pdfBytes = await engine(workDir, inputPath, request.signal);
    if (request.signal?.aborted) {
      throw new Error('conversion_aborted');
    }

    const read = reader(pdfBytes);
    const diagnostics: PageDiagnostic[] = [];
    if (!read.openable) {
      diagnostics.push({ page: 0, code: 'pdf_unopenable', message: 'Independent reader could not open PDF.' });
    }
    if (read.pageCount <= 0) {
      diagnostics.push({ page: 0, code: 'pdf_zero_pages', message: 'PDF has zero pages.' });
    }
    for (let i = 0; i < read.pages.length; i += 1) {
      const pageText = read.pages[i] ?? '';
      if (pageText.trim() === '') {
        diagnostics.push({ page: i + 1, code: 'empty_page_text', message: `Page ${i + 1} has empty text layer.` });
      }
    }
    for (const expected of request.expectedTexts ?? []) {
      const found = read.pages.some((p) => p.includes(expected));
      if (!found) {
        diagnostics.push({ page: 0, code: 'missing_expected_text', message: `Expected text not found: ${expected}` });
      }
    }

    return {
      pdfBytes,
      pdfSha256: sha256Hex(pdfBytes),
      pageCount: read.pageCount,
      diagnostics,
    };
  } finally {
    rmSync(workDir, { recursive: true, force: true });
  }
}

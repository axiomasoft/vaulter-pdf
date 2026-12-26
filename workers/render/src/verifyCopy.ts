import { inflateRawSync, inflateSync } from 'node:zlib'
import { PDFArray, PDFDict, PDFDocument, PDFName, PDFRawStream } from 'pdf-lib'
import { sha256Hex } from './convert.js'

export interface VerifyCopyIssue {
  code: string
  message: string
}

export interface VerifyCopyOptions {
  expectedPageCount: number
  /** 1-indexed output page numbers expected to carry opaque redaction mask drawing ops. */
  expectedMaskedPages?: number[]
  /** Backwards-compatible count indicator for masked instances. */
  expectedMaskedInstances?: string[]
  forbiddenSentinels?: string[]
  originalSha256s?: string[]
  derivedSha256?: string
}

export interface VerifyCopyResult {
  ok: boolean
  pageCount: number
  issues: VerifyCopyIssue[]
}

const MAX_INFLATED_STREAM_BYTES = 16 * 1024 * 1024
const MAX_TOTAL_INFLATED_BYTES = 64 * 1024 * 1024

function countEofMarkers(rawLatin1: string): number {
  const matches = rawLatin1.match(/%%EOF\b/g)
  return matches ? matches.length : 0
}

function hasFlateFilter(dict: PDFDict): boolean {
  const filter = dict.get(PDFName.of('Filter'))
  if (!filter) return false
  if (filter instanceof PDFName) {
    return filter.asString() === '/FlateDecode'
  }
  if (filter instanceof PDFArray) {
    for (let i = 0; i < filter.size(); i++) {
      const item = filter.get(i)
      if (item instanceof PDFName && item.asString() === '/FlateDecode') {
        return true
      }
    }
  }
  return false
}

function safeDecompress(raw: Uint8Array): Uint8Array | null {
  try {
    return inflateSync(raw, { maxOutputLength: MAX_INFLATED_STREAM_BYTES })
  } catch {
    try {
      return inflateRawSync(raw, { maxOutputLength: MAX_INFLATED_STREAM_BYTES })
    } catch {
      return null
    }
  }
}

function unescapePdfText(streamText: string): string {
  return streamText
    .replaceAll('\\n', '\n')
    .replaceAll('\\r', '\r')
    .replaceAll('\\t', '\t')
    .replaceAll('\\(', '(')
    .replaceAll('\\)', ')')
    .replaceAll('\\\\', '\\')
}

/**
 * Decode PDF hex strings (`<48656C6C6F>`) inside content streams into both Latin-1 and UTF-16BE text,
 * catching pdf-lib and PDF producers that emit hex-encoded text operators (`<...> Tj` / `[<...>] TJ`).
 */
function decodePdfHexStrings(streamText: string): string {
  const decoded: string[] = []
  const hexPattern = /<([0-9A-Fa-f\s]{2,})>/g
  let match: RegExpExecArray | null
  while ((match = hexPattern.exec(streamText)) !== null) {
    const clean = match[1].replace(/\s+/g, '')
    const even = clean.length % 2 === 1 ? `${clean}0` : clean
    const bytes = Buffer.from(even, 'hex')
    if (bytes.length >= 2 && bytes[0] === 0xfe && bytes[1] === 0xff) {
      let utf16 = ''
      for (let i = 2; i + 1 < bytes.length; i += 2) {
        utf16 += String.fromCharCode((bytes[i] << 8) | bytes[i + 1])
      }
      decoded.push(utf16)
    } else {
      decoded.push(bytes.toString('latin1'))
      decoded.push(bytes.toString('utf8'))
    }
  }
  return decoded.join('\n')
}

function readPageContentText(pdfDoc: PDFDocument, pageNode: PDFDict): string {
  const contentEntry = pageNode.get(PDFName.of('Contents'))
  if (!contentEntry) return ''
  const resolved = pdfDoc.context.lookup(contentEntry)
  const streams: PDFRawStream[] = []
  if (resolved instanceof PDFRawStream) {
    streams.push(resolved)
  } else if (resolved instanceof PDFArray) {
    for (let i = 0; i < resolved.size(); i++) {
      const item = pdfDoc.context.lookup(resolved.get(i))
      if (item instanceof PDFRawStream) {
        streams.push(item)
      }
    }
  }
  const chunks: string[] = []
  for (const stream of streams) {
    const bytes = hasFlateFilter(stream.dict)
      ? (safeDecompress(stream.getContents()) ?? new Uint8Array())
      : stream.getContents()
    chunks.push(Buffer.from(bytes).toString('latin1'))
  }
  return chunks.join('\n')
}

/**
 * Independent PDF binary verifier using pdf-lib + zlib decompression.
 * Rejects JSON containers, non-PDF bytes, incremental saves (multiple %%EOF),
 * unstripped metadata/forms/attachments/layers/links/signatures/active scripts,
 * and leaked sentinels across raw bytes, literal strings, hex strings, and FlateDecode-decompressed PDF streams.
 */
export async function verifyCopy(
  pdfBytes: Uint8Array,
  options: VerifyCopyOptions,
): Promise<VerifyCopyResult> {
  const issues: VerifyCopyIssue[] = []
  const rawLatin1 = Buffer.from(pdfBytes).toString('latin1')

  if (!rawLatin1.startsWith('%PDF-') || !rawLatin1.trimEnd().endsWith('%%EOF')) {
    return {
      ok: false,
      pageCount: 0,
      issues: [{ code: 'unparseable_container', message: 'Independent verifier requires a valid %PDF binary container.' }],
    }
  }

  const eofCount = countEofMarkers(rawLatin1)
  if (eofCount !== 1) {
    issues.push({
      code: 'incremental_save_detected',
      message: `Expected exactly 1 %%EOF marker in rebuilt PDF, found ${eofCount}.`,
    })
  }

  const computedSha256 = options.derivedSha256 ?? sha256Hex(pdfBytes)
  if (options.originalSha256s?.includes(computedSha256)) {
    issues.push({
      code: 'derived_matches_original',
      message: 'Derived copy digest must differ from source digests.',
    })
  }

  let pdfDoc: PDFDocument
  try {
    pdfDoc = await PDFDocument.load(pdfBytes, {
      ignoreEncryption: false,
      throwOnInvalidObject: true,
      updateMetadata: false,
    })
  } catch {
    return {
      ok: false,
      pageCount: 0,
      issues: [{ code: 'unparseable_container', message: 'Independent pdf-lib parser could not open PDF binary.' }],
    }
  }

  const pageCount = pdfDoc.getPageCount()
  if (pageCount !== options.expectedPageCount) {
    issues.push({
      code: 'page_count_mismatch',
      message: `Expected ${options.expectedPageCount} pages, got ${pageCount}.`,
    })
  }

  // Check catalog & trailer for forbidden unstripped structures
  if (pdfDoc.context.trailerInfo.Info !== undefined) {
    const infoObj = pdfDoc.context.lookup(pdfDoc.context.trailerInfo.Info)
    if (infoObj instanceof PDFDict && infoObj.keys().length > 0) {
      issues.push({ code: 'unstripped_metadata', message: 'PDF Info metadata dictionary was not stripped.' })
    }
  }
  if (pdfDoc.catalog.has(PDFName.of('Metadata'))) {
    issues.push({ code: 'unstripped_metadata', message: 'PDF XMP Metadata stream was not stripped.' })
  }
  if (pdfDoc.catalog.has(PDFName.of('AcroForm'))) {
    issues.push({ code: 'unstripped_forms', message: 'AcroForm dictionary was not stripped.' })
  }
  if (pdfDoc.catalog.has(PDFName.of('OCProperties'))) {
    issues.push({ code: 'unstripped_layers', message: 'Optional content layers (OCProperties) were not stripped.' })
  }
  if (pdfDoc.catalog.has(PDFName.of('Names')) || pdfDoc.catalog.has(PDFName.of('EmbeddedFiles'))) {
    issues.push({ code: 'unstripped_attachments', message: 'Embedded file names dictionary was not stripped.' })
  }
  if (pdfDoc.catalog.has(PDFName.of('OpenAction')) || pdfDoc.catalog.has(PDFName.of('AA'))) {
    issues.push({ code: 'active_content_detected', message: 'Automatic PDF actions were not stripped.' })
  }

  const decompressedChunks: string[] = [rawLatin1, decodePdfHexStrings(rawLatin1)]
  let totalInflated = 0
  const seenIssueCodes = new Set<string>(issues.map((i) => i.code))
  const pushOnce = (code: string, message: string): void => {
    if (!seenIssueCodes.has(code)) {
      seenIssueCodes.add(code)
      issues.push({ code, message })
    }
  }

  for (const [, obj] of pdfDoc.context.enumerateIndirectObjects()) {
    if (obj instanceof PDFDict) {
      const typeName = obj.get(PDFName.of('Type'))
      const subtypeName = obj.get(PDFName.of('Subtype'))
      const typeStr = typeName instanceof PDFName ? typeName.asString() : ''
      const subtypeStr = subtypeName instanceof PDFName ? subtypeName.asString() : ''

      if (typeStr === '/Filespec' || typeStr === '/EmbeddedFile' || subtypeStr === '/EmbeddedFile') {
        pushOnce('unstripped_attachments', 'Embedded file object detected in derived PDF.')
      }
      if (typeStr === '/Sig' || obj.has(PDFName.of('ByteRange'))) {
        pushOnce('unstripped_signatures', 'Digital signature object detected in derived PDF.')
      }
      if (typeStr === '/Annot' || subtypeStr === '/Link' || obj.has(PDFName.of('URI'))) {
        pushOnce('unstripped_links', 'Annotation or link object detected in derived PDF.')
      }
      if (obj.has(PDFName.of('JS')) || obj.has(PDFName.of('JavaScript')) || subtypeStr === '/JavaScript') {
        pushOnce('active_content_detected', 'JavaScript action detected in derived PDF.')
      }
      if (typeStr === '/Page' && obj.has(PDFName.of('Annots'))) {
        pushOnce('unstripped_links', 'Page annotations array was not stripped.')
      }
    }

    if (obj instanceof PDFRawStream) {
      const dict = obj.dict
      const typeName = dict.get(PDFName.of('Type'))
      const subtypeName = dict.get(PDFName.of('Subtype'))
      const typeStr = typeName instanceof PDFName ? typeName.asString() : ''
      const subtypeStr = subtypeName instanceof PDFName ? subtypeName.asString() : ''

      if (typeStr === '/EmbeddedFile') {
        pushOnce('unknown_stream_detected', 'Embedded file stream detected in redacted PDF.')
      }
      if (typeStr === '/XObject' && subtypeStr !== '/Image') {
        pushOnce('unknown_stream_detected', `Unexpected XObject stream subtype: ${subtypeStr}`)
      }
      if (dict.has(PDFName.of('JavaScript')) || dict.has(PDFName.of('JS'))) {
        pushOnce('unknown_stream_detected', 'Executable script stream detected in redacted PDF.')
      }

      const rawContents = obj.getContents()
      let decodedBytes: Uint8Array = rawContents
      if (hasFlateFilter(dict)) {
        const inflated = safeDecompress(rawContents)
        if (inflated === null) {
          pushOnce('corrupt_flate_stream', 'Unable to decompress FlateDecode PDF stream during verification.')
          continue
        }
        decodedBytes = inflated
      }

      totalInflated += decodedBytes.byteLength
      if (totalInflated > MAX_TOTAL_INFLATED_BYTES) {
        pushOnce('stream_budget_exceeded', 'Decompressed PDF stream budget exceeded during verification.')
        break
      }

      const utf8Text = new TextDecoder('utf-8', { fatal: false }).decode(decodedBytes)
      const latin1Text = Buffer.from(decodedBytes).toString('latin1')
      const hexDecoded = decodePdfHexStrings(latin1Text)
      decompressedChunks.push(utf8Text, unescapePdfText(utf8Text), latin1Text, unescapePdfText(latin1Text), hexDecoded)
    }
  }

  // Verify masked pages contain opaque fill drawing ops (`re ... f`, `h ... f`, or raster XObject `Do`)
  const maskedPageNumbers = options.expectedMaskedPages ?? []
  const pages = pdfDoc.getPages()
  for (const pageNum of maskedPageNumbers) {
    const page = pages[pageNum - 1]
    if (!page) {
      issues.push({ code: 'missing_masked_page', message: `Masked output page ${pageNum} is missing.` })
      continue
    }
    const pageStreamText = readPageContentText(pdfDoc, page.node)
    const hasOpaqueDraw = /\b(?:re\s+f|h\s+f|f\*?|B\*?|Do)\b/.test(pageStreamText)
    if (!hasOpaqueDraw) {
      issues.push({ code: 'uncovered_mask', message: `No opaque redaction mask or raster surface detected on page ${pageNum}.` })
    }
  }

  // Scan raw + all decompressed + hex-decoded PDF streams for any forbidden sentinel leaks
  for (const sentinel of options.forbiddenSentinels ?? []) {
    if (sentinel.length === 0) continue
    const leaked = decompressedChunks.some((chunk) => chunk.includes(sentinel))
    if (leaked) {
      issues.push({
        code: 'sentinel_leaked',
        message: 'Forbidden sentinel found in derived PDF bytes or decompressed content stream.',
      })
    }
  }

  return {
    ok: issues.length === 0,
    pageCount,
    issues,
  }
}

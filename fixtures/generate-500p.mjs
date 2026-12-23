#!/usr/bin/env node
/**
 * Generates a minimal deterministic 500-page PDF buffer with page markers
 * at the start (page 1) and end (page 500) for range-read testing.
 */
export function generate500PagePdf() {
  const pageCount = 500
  const objects = []
  const kids = []

  // 1: Catalog, 2: Pages
  objects.push('1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n')
  objects.push('') // placeholder for 2: Pages

  for (let i = 1; i <= pageCount; i++) {
    const pageObjNum = 3 + (i - 1) * 2
    const contentObjNum = pageObjNum + 1
    kids.push(`${pageObjNum} 0 R`)
    const marker = i === 1 ? 'START_MARKER_PAGE_1' : i === pageCount ? 'END_MARKER_PAGE_500' : `PAGE_${i}`
    const stream = `BT /F1 12 Tf 72 720 Td (${marker}) Tj ET`
    objects.push(`${pageObjNum} 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents ${contentObjNum} 0 R >>\nendobj\n`)
    objects.push(`${contentObjNum} 0 obj\n<< /Length ${Buffer.byteLength(stream)} >>\nstream\n${stream}\nendstream\nendobj\n`)
  }

  objects[1] = `2 0 obj\n<< /Type /Pages /Count ${pageCount} /Kids [ ${kids.join(' ')} ] >>\nendobj\n`

  let body = '%PDF-1.4\n'
  const offsets = [0]
  for (const obj of objects) {
    offsets.push(Buffer.byteLength(body))
    body += obj
  }

  const xrefOffset = Buffer.byteLength(body)
  let xref = `xref\n0 ${offsets.length}\n0000000000 65535 f \n`
  for (let i = 1; i < offsets.length; i++) {
    xref += `${String(offsets[i]).padStart(10, '0')} 00000 n \n`
  }

  return Buffer.from(
    `${body}${xref}trailer\n<< /Size ${offsets.length} /Root 1 0 R >>\nstartxref\n${xrefOffset}\n%%EOF\n`,
    'utf8',
  )
}

if (import.meta.url === `file://${process.argv[1]}`) {
  const buf = generate500PagePdf()
  process.stdout.write(buf)
}

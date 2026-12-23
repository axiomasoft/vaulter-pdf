export type CellType = 'string' | 'number' | 'formula'

export interface TableCell {
  raw: string
  value: string | number
  type: CellType
  needsReview?: boolean
}

export interface TableDraft {
  rows: TableCell[][]
  warnings: string[]
  preservedDuplicateRows: boolean
}

export interface ToTableOptions {
  allowFormulas?: boolean
}

const AMBIGUOUS_COMMA_PATTERN = /^\d{1,3}(,\d{1,3})+$/
const PLAIN_NUMBER_PATTERN = /^-?\d+(\.\d+)?$/

function classifyCell(raw: string, allowFormulas: boolean, warnings: string[]): TableCell {
  if (raw.startsWith('=')) {
    if (allowFormulas) {
      return { raw, value: raw, type: 'formula' }
    }
    return { raw, value: raw, type: 'string' }
  }

  if (AMBIGUOUS_COMMA_PATTERN.test(raw)) {
    warnings.push(`ambiguous_comma_value:${raw}`)
    return { raw, value: raw, type: 'string', needsReview: true }
  }

  if (PLAIN_NUMBER_PATTERN.test(raw)) {
    return { raw, value: Number(raw), type: 'number' }
  }

  return { raw, value: raw, type: 'string' }
}

export function toTable(
  rawRows: string[][],
  options: ToTableOptions = {}
): TableDraft {
  const allowFormulas = Boolean(options.allowFormulas)
  const warnings: string[] = []

  const rows = rawRows.map((row) =>
    row.map((cell) => classifyCell(cell, allowFormulas, warnings))
  )

  return {
    rows,
    warnings,
    preservedDuplicateRows: true,
  }
}

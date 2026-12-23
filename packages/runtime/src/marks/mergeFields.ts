export interface MergeConflict {
  code: string
  path: string
}

export type FieldValue = string | boolean

export interface ActV1FieldRule {
  type: 'text' | 'checkbox' | 'choice' | 'signature'
  maxLength?: number
  options?: readonly string[]
  widgets?: number
  readonly?: boolean
}

export const ACT_V1_FIELDS: Readonly<Record<string, ActV1FieldRule>> = {
  client: { type: 'text', maxLength: 120 },
  total: { type: 'text', maxLength: 30 },
  approved: { type: 'checkbox', widgets: 2 },
  currency: { type: 'choice', options: ['RUB', 'EUR'] },
  sign: { type: 'signature', readonly: true },
}

const MISSING = Symbol('missing')

export function validateFieldEntry(
  name: string,
  value: unknown,
  catalog: string = 'act-v1',
): { ok: true } | { ok: false; reason: 'forbidden_field' | 'invalid_option' } {
  if (catalog !== 'act-v1') {
    return { ok: false, reason: 'forbidden_field' }
  }
  const rule = ACT_V1_FIELDS[name]
  if (!rule || rule.readonly || rule.type === 'signature') {
    return { ok: false, reason: 'forbidden_field' }
  }
  if (rule.type === 'text') {
    if (typeof value !== 'string') return { ok: false, reason: 'invalid_option' }
    if (rule.maxLength !== undefined && value.length > rule.maxLength) {
      return { ok: false, reason: 'invalid_option' }
    }
    return { ok: true }
  }
  if (rule.type === 'checkbox') {
    if (typeof value !== 'boolean') return { ok: false, reason: 'invalid_option' }
    return { ok: true }
  }
  if (rule.type === 'choice') {
    if (typeof value !== 'string' || !rule.options || !rule.options.includes(value)) {
      return { ok: false, reason: 'invalid_option' }
    }
    return { ok: true }
  }
  return { ok: false, reason: 'forbidden_field' }
}

export function mergeFields(
  base: Readonly<Record<string, FieldValue>>,
  local: Readonly<Record<string, FieldValue>>,
  remote: Readonly<Record<string, FieldValue>>,
): { fields: Record<string, FieldValue>; conflicts: MergeConflict[] } {
  const keys = Array.from(
    new Set([...Object.keys(base), ...Object.keys(local), ...Object.keys(remote)]),
  ).sort((a, b) => (a < b ? -1 : a > b ? 1 : 0))

  const fields: Record<string, FieldValue> = {}
  const conflicts: MergeConflict[] = []

  for (const key of keys) {
    const b = Object.prototype.hasOwnProperty.call(base, key) ? base[key] : MISSING
    const l = Object.prototype.hasOwnProperty.call(local, key) ? local[key] : MISSING
    const r = Object.prototype.hasOwnProperty.call(remote, key) ? remote[key] : MISSING

    let resolved: FieldValue | typeof MISSING
    if (Object.is(l, r) || Object.is(l, b)) {
      resolved = r
    } else if (Object.is(r, b)) {
      resolved = l
    } else {
      conflicts.push({ code: 'field_diverged', path: `/fields/${key}` })
      continue
    }

    if (resolved !== MISSING) {
      fields[key] = resolved
    }
  }

  return { fields, conflicts }
}

export function validateCrossFields(
  fields: Readonly<Record<string, FieldValue>>,
): MergeConflict[] {
  const conflicts: MergeConflict[] = []
  if (fields.approved === true) {
    const client = fields.client
    if (typeof client !== 'string' || client.trim().length === 0) {
      conflicts.push({ code: 'cross_field', path: '/fields/client' })
    }
  }
  return conflicts
}

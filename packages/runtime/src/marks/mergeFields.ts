export interface MergeConflict {
  code: string
  path: string
}

export type FieldValue = string | boolean

export interface AcroFormFieldRule {
  type: 'text' | 'checkbox' | 'choice' | 'signature'
  maxLength?: number
  options?: readonly string[]
  widgets?: number
  readonly?: boolean
}

/** Backwards-compatible alias for {@link AcroFormFieldRule}. */
export type ActV1FieldRule = AcroFormFieldRule

export type CrossFieldValidator = (fields: Readonly<Record<string, FieldValue>>) => MergeConflict[]

export interface AcroFormFieldCatalog {
  readonly id?: string
  readonly fields: Readonly<Record<string, AcroFormFieldRule>>
  readonly crossFieldValidators?: readonly CrossFieldValidator[]
}

const FORBIDDEN_KEYS: ReadonlySet<string> = new Set(['__proto__', 'constructor', 'prototype'])

export function isSafeRecordKey(key: string): boolean {
  return key.length > 0 && !FORBIDDEN_KEYS.has(key)
}

/** Test preset for MG07 contract vector verification. Production callers pass a dynamic AcroFormFieldCatalog. */
export const ACT_V1_FIELDS: Readonly<Record<string, AcroFormFieldRule>> = Object.freeze({
  client: Object.freeze({ type: 'text' as const, maxLength: 120 }),
  total: Object.freeze({ type: 'text' as const, maxLength: 30 }),
  approved: Object.freeze({ type: 'checkbox' as const, widgets: 2 }),
  currency: Object.freeze({ type: 'choice' as const, options: ['RUB', 'EUR'] as const }),
  sign: Object.freeze({ type: 'signature' as const, readonly: true }),
})

const actV1CrossFieldValidator: CrossFieldValidator = (fields) => {
  const conflicts: MergeConflict[] = []
  if (fields.approved === true) {
    const client = fields.client
    if (typeof client !== 'string' || client.trim().length === 0) {
      conflicts.push({ code: 'cross_field', path: '/fields/client' })
    }
  }
  return conflicts
}

/** Named test preset catalog for MG07 contract vectors. */
export const ACT_V1_FIELD_CATALOG: AcroFormFieldCatalog = Object.freeze({
  id: 'act-v1',
  fields: ACT_V1_FIELDS,
  crossFieldValidators: [actV1CrossFieldValidator],
})

export function createAcroFormFieldCatalog(
  fields: Readonly<Record<string, AcroFormFieldRule>>,
  options?: { id?: string; crossFieldValidators?: readonly CrossFieldValidator[] },
): AcroFormFieldCatalog {
  const safeFields: Record<string, AcroFormFieldRule> = Object.create(null) as Record<string, AcroFormFieldRule>
  for (const [name, rule] of Object.entries(fields)) {
    if (!isSafeRecordKey(name)) {
      throw new RangeError(`Unsafe AcroForm field name: ${name}`)
    }
    safeFields[name] = { ...rule, ...(rule.options ? { options: [...rule.options] } : {}) }
  }
  return {
    ...(options?.id !== undefined ? { id: options.id } : {}),
    fields: safeFields,
    ...(options?.crossFieldValidators !== undefined ? { crossFieldValidators: [...options.crossFieldValidators] } : {}),
  }
}

export function resolveFieldCatalog(catalog: AcroFormFieldCatalog | string): AcroFormFieldCatalog | null {
  if (typeof catalog === 'string') {
    return catalog === 'act-v1' ? ACT_V1_FIELD_CATALOG : null
  }
  return catalog
}

const MISSING = Symbol('missing')

export function validateFieldEntry(
  name: string,
  value: unknown,
  catalog: AcroFormFieldCatalog | string = ACT_V1_FIELD_CATALOG,
): { ok: true } | { ok: false; reason: 'forbidden_field' | 'invalid_option' } {
  if (!isSafeRecordKey(name)) {
    return { ok: false, reason: 'forbidden_field' }
  }
  const resolved = resolveFieldCatalog(catalog)
  if (!resolved) {
    return { ok: false, reason: 'forbidden_field' }
  }
  const rule = Object.prototype.hasOwnProperty.call(resolved.fields, name) ? resolved.fields[name] : undefined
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
  )
    .filter(isSafeRecordKey)
    .sort((a, b) => (a < b ? -1 : a > b ? 1 : 0))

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
      Object.defineProperty(fields, key, {
        value: resolved,
        writable: true,
        enumerable: true,
        configurable: true,
      })
    }
  }

  return { fields, conflicts }
}

export function validateCrossFields(
  fields: Readonly<Record<string, FieldValue>>,
  catalog: AcroFormFieldCatalog | string = ACT_V1_FIELD_CATALOG,
): MergeConflict[] {
  const resolved = resolveFieldCatalog(catalog)
  if (!resolved || !resolved.crossFieldValidators) {
    return []
  }
  const conflicts: MergeConflict[] = []
  for (const validator of resolved.crossFieldValidators) {
    conflicts.push(...validator(fields))
  }
  return conflicts
}

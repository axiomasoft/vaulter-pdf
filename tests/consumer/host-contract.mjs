import assert from 'node:assert/strict'
import { existsSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { pathToFileURL } from 'node:url'

const root = resolve(import.meta.dirname, '../..')
const manifest = JSON.parse(readFileSync(resolve(root, 'contracts/host/v1/module.json'), 'utf8'))
const capabilities = JSON.parse(readFileSync(resolve(root, 'contracts/v1/capabilities.json'), 'utf8'))
const readerSchema = JSON.parse(readFileSync(resolve(root, 'contracts/v1/reader.schema.json'), 'utf8'))
const httpSpec = readFileSync(resolve(root, 'contracts/http-v1.yaml'), 'utf8')

// Validate strictly against @vaulter/host validateModuleManifest when sibling checkout is present
const hostManifestValidatorPath = resolve(root, '../vaulter/packages/host/src/manifest.ts')
if (existsSync(hostManifestValidatorPath)) {
  const { validateModuleManifest } = await import(pathToFileURL(hostManifestValidatorPath).href)
  const result = validateModuleManifest(manifest)
  assert.equal(
    result.valid,
    true,
    `validateModuleManifest failed: ${JSON.stringify(result.errors)}`,
  )
}

// Standalone strict allowlist assertions matching @vaulter/host manifest contract
const allowedTopLevelKeys = new Set([
  'id',
  'version',
  'hostProtocolMajor',
  'dependencies',
  'handlers',
  'capabilities',
  'title',
])
for (const key of Object.keys(manifest)) {
  assert.ok(allowedTopLevelKeys.has(key), `Unexpected manifest top-level key: ${key}`)
}

assert.equal(manifest.id, 'vaulter/pdf')
assert.match(manifest.version, /^\d+\.\d+\.\d+/)
assert.equal(manifest.hostProtocolMajor, 1)
assert.deepEqual(manifest.handlers, ['vaulter/pdf'])
assert.ok(Array.isArray(manifest.capabilities) && manifest.capabilities.length > 0)
assert.ok(manifest.capabilities.every((c) => typeof c === 'string' && c.length > 0))
assert.deepEqual(
  manifest.dependencies.map((d) => d.id),
  ['vaulter/core', 'vaulter/drive', 'vaulter/documents', 'vaulter/media'],
)

// Extended operational security & fallback contract assertions
assert.equal(capabilities.handlerKey, 'vaulter/pdf')
assert.equal(capabilities.fallbackHandlerKey, 'vaulter/pdf-preview')
assert.deepEqual(capabilities.mimeTypes, ['application/pdf'])
assert.equal(capabilities.extensionFallback, false)
assert.equal(capabilities.security.activeContent, false)
assert.equal(capabilities.security.scripts, false)
assert.equal(capabilities.security.embeddedFiles, false)
assert.equal(capabilities.security.autoActions, false)
assert.equal(capabilities.security.incrementalRedactionForbidden, true)
assert.deepEqual(capabilities.requiredPorts, ['fileHandlers', 'contentDelivery', 'accessControl'])
assert.deepEqual(capabilities.optionalPorts, ['thumbnails', 'telemetry'])

assert.equal(readerSchema.properties.kind.const, 'pdf')
assert.equal(readerSchema.properties.writeMode.const, 'read-only')

assert.ok(httpSpec.includes('/documents/{node}/stream'))
assert.ok(httpSpec.includes('/documents/{node}/layers/merge'))
assert.ok(httpSpec.includes('/documents/{node}/exports/{job}'))
assert.ok(httpSpec.includes('application/problem+json'))

console.log('host-contract: OK (vaulter/pdf v' + manifest.version + ')')

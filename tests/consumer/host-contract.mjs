import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const root = resolve(import.meta.dirname, '../..')
const manifest = JSON.parse(readFileSync(resolve(root, 'contracts/host/v1/module.json'), 'utf8'))
const schema = JSON.parse(readFileSync(resolve(root, 'contracts/v1/reader.schema.json'), 'utf8'))

assert.equal(manifest.id, 'vaulter/pdf')
assert.equal(manifest.handlerKey, 'vaulter/pdf')
assert.equal(manifest.fallbackHandlerKey, 'vaulter/pdf-preview')
assert.deepEqual(manifest.mimeTypes, ['application/pdf'])
assert.equal(manifest.extensionFallback, false)
assert.equal(manifest.capabilities.activeContent, false)
assert.equal(manifest.capabilities.scripts, false)
assert.equal(manifest.capabilities.embeddedFiles, false)
assert.equal(manifest.capabilities.autoActions, false)
assert.deepEqual(manifest.requiredPorts, ['fileHandlers', 'contentDelivery', 'accessControl'])
assert.deepEqual(manifest.optionalPorts, ['thumbnails', 'telemetry'])

assert.equal(schema.properties.kind.const, 'pdf')
assert.equal(schema.properties.writeMode.const, 'read-only')

console.log('host-contract: OK (vaulter/pdf v' + manifest.schemaVersion + ')')

import { test } from 'node:test'
import assert from 'node:assert/strict'
import { canonicalTab } from './routeAliases.js'

test('#assistance mène à #support', () => {
  assert.equal(canonicalTab('assistance'), 'support')
})

test('#support et les autres adresses ne bougent pas', () => {
  assert.equal(canonicalTab('support'), 'support')
  assert.equal(canonicalTab('caisse'), 'caisse')
  assert.equal(canonicalTab(''), '')
  assert.equal(canonicalTab('constructor'), 'constructor')
})

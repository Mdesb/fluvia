// Avertissements d'import. Lancer : `cd frontend && node --test src/api/importWarnings.test.js`.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { formatImportWarnings } from './importWarnings.js'

test('un lot avec avertissements rend une entrée par ligne', () => {
  const r = formatImportWarnings({ 3: 'client X introuvable' })
  assert.deepEqual(r, [{ line: '3', message: 'client X introuvable' }])
})

test('null, undefined ou objet vide : liste vide', () => {
  assert.deepEqual(formatImportWarnings(null), [])
  assert.deepEqual(formatImportWarnings(undefined), [])
  assert.deepEqual(formatImportWarnings({}), [])
})

test('tri numérique par ligne, pas lexical', () => {
  const r = formatImportWarnings({ 10: 'c', 2: 'a', 100: 'd', 9: 'b' })
  assert.deepEqual(r.map((w) => w.line), ['2', '9', '10', '100'])
})

test('le message est conservé tel quel (pas d’interprétation HTML)', () => {
  const r = formatImportWarnings({ 2: '<b>x</b>' })
  assert.equal(r[0].message, '<b>x</b>')
})

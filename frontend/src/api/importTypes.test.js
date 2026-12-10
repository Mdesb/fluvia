// Types d'import et rapport. Lancer : `cd frontend && node --test src/api/importTypes.test.js`.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { TYPES, COLONNES, AIDE_PRODUITS, splitImportReport } from './importTypes.js'

test('l’ordre des types est stable et products est proposé en dernier', () => {
  assert.deepEqual(TYPES.map(([code]) => code), ['customers', 'subscribers', 'card_credits', 'products'])
  assert.deepEqual(TYPES.find(([code]) => code === 'products'), ['products', 'Produits'])
})

test('chaque type proposé a ses colonnes', () => {
  for (const [code] of TYPES) assert.ok(COLONNES[code], code)
})

test('products : colonnes obligatoires et facultatives de G-2', () => {
  const texte = COLONNES.products
  for (const nom of ['externalRef', 'libelle', 'type', 'code', 'categorieComptable', 'canaux', 'description', 'entreesPayees', 'entreesCreditees', 'validiteJours', 'periodicite']) {
    assert.ok(texte.includes(nom), nom)
  }
  assert.ok(texte.indexOf('externalRef') < texte.indexOf('libelle'))
  assert.ok(texte.indexOf('libelle') < texte.indexOf('periodicite'))
})

test('l’aide des produits dit brouillon, sans prix et droits requis', () => {
  assert.match(AIDE_PRODUITS, /brouillon, sans prix/)
  assert.match(AIDE_PRODUITS, /Droits requis : import et création d’offres/)
})

test('rapport : résumé en clé 0, lignes triées numériquement', () => {
  const r = splitImportReport({ 0: '3 créés', 10: 'ligne 10 : b', 2: 'ligne 2 : a' })
  assert.equal(r.summary, '3 créés')
  assert.deepEqual(r.lines.map((l) => l.line), ['2', '10'])
})

test('rapport : un tableau d’un seul résumé (JSON liste) est lu aussi', () => {
  const r = splitImportReport(['0 créé'])
  assert.equal(r.summary, '0 créé')
  assert.deepEqual(r.lines, [])
})

test('rapport nul : rien à afficher', () => {
  assert.deepEqual(splitImportReport(null), { summary: null, lines: [] })
  assert.deepEqual(splitImportReport(undefined), { summary: null, lines: [] })
})

test('un message du rapport reste du texte brut', () => {
  const r = splitImportReport({ 2: '<img src=x onerror=alert(1)>' })
  assert.equal(r.lines[0].message, '<img src=x onerror=alert(1)>')
})

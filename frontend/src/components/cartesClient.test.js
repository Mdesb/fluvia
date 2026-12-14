// CQ-0 (G-5, G-6) — règles d'affichage du bloc « Cartes et titres ».
// Lancer : `cd frontend && node --test src/components/cartesClient.test.js`
import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { cartesVisibles, cartesModifiables, etatCarte } from './cartesClient.js'

const LECTURE = ['crm.lire', 'acces.lire']
const TOUT = ['crm.lire', 'acces.lire', 'crm.modifier', 'acces.appairer']

test('témoin positif : droits et capacité réunis, le bloc est affiché', () => {
  assert.equal(cartesVisibles(LECTURE, ['controle_acces']), true)
})

test('masqué sans crm.lire, sans acces.lire ou sans la capacité', () => {
  assert.equal(cartesVisibles(['acces.lire'], ['controle_acces']), false)
  assert.equal(cartesVisibles(['crm.lire'], ['controle_acces']), false)
  assert.equal(cartesVisibles(LECTURE, ['billetterie']), false)
  assert.equal(cartesVisibles(LECTURE, []), false)
  assert.equal(cartesVisibles([], ['controle_acces']), false)
})

test('repli : capacités non connues (pas un tableau), le bloc n’est pas masqué', () => {
  assert.equal(cartesVisibles(LECTURE, undefined), true)
  assert.equal(cartesVisibles(LECTURE, null), true)
  assert.equal(cartesVisibles([], undefined), false)
})

test('actions : il faut crm.modifier ET acces.appairer', () => {
  assert.equal(cartesModifiables(TOUT), true)
  assert.equal(cartesModifiables(LECTURE), false)
  assert.equal(cartesModifiables(['crm.modifier']), false)
  assert.equal(cartesModifiables(['acces.appairer']), false)
  assert.equal(cartesModifiables(undefined), false)
})

test('libellés d’état', () => {
  assert.deepEqual(etatCarte('active'), { libelle: 'Active', ton: 'good' })
  assert.equal(etatCarte('expired').libelle, 'Expirée')
  assert.equal(etatCarte('blocked').libelle, 'Bloquée')
  assert.deepEqual(etatCarte('autre'), { libelle: 'État inconnu', ton: 'warn', titre: 'autre' })
  assert.equal(etatCarte(undefined).libelle, 'État inconnu')
  assert.equal(etatCarte(undefined).titre, undefined)
})

test('câblage : le bloc est monté sous les abonnements avec les capacités', () => {
  const clients = readFileSync(new URL('../pages/Clients.jsx', import.meta.url), 'utf8')
  assert.match(clients, /<CartesClient client=\{c\} droits=\{droits\} capacites=\{capacites\} \/>/)
  const app = readFileSync(new URL('../App.jsx', import.meta.url), 'utf8')
  assert.match(app, /<Clients .*capacites=\{capacites\}/)
})

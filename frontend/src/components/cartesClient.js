// Règles d'affichage du bloc « Cartes et titres » d'une fiche client (CQ-0, G-5/G-6).
// Fonctions pures, testées par `cartesClient.test.js`. Le serveur reste le vrai contrôle : ces règles
// ne décident que de ce qu'on MONTRE.
import { aLeDroit } from '../api/droits.js'

/**
 * Le bloc se montre avec `crm.lire` ET `acces.lire` ET la capacité `controle_acces`.
 * Repli : si `capacites` n'est pas un tableau (pas encore connu), on ne masque pas — comme
 * `isModuleActive` ; le serveur refusera ce qui doit l'être.
 */
export function cartesVisibles(droits, capacites) {
  if (!aLeDroit(droits, 'crm.lire') || !aLeDroit(droits, 'acces.lire')) return false
  return !Array.isArray(capacites) || capacites.includes('controle_acces')
}

/** Rattacher / détacher : `crm.modifier` ET `acces.appairer`. */
export function cartesModifiables(droits) {
  return aLeDroit(droits, 'crm.modifier') && aLeDroit(droits, 'acces.appairer')
}

const ETATS = {
  active: { libelle: 'Active', ton: 'good' },
  expired: { libelle: 'Expirée', ton: 'warn' },
  blocked: { libelle: 'Bloquée', ton: 'crit' },
}

/** Libellé et ton d'un état serveur. Un état inconnu se dit « État inconnu », le code brut en `titre`. */
export function etatCarte(state) {
  return ETATS[state] || { libelle: 'État inconnu', ton: 'warn', titre: state || undefined }
}

// Types de reprise initiale proposés à l'écran, avec leurs colonnes. Module pur (testable sans React).
// Lancer : `cd frontend && node --test src/api/importTypes.test.js`.
import { formatImportWarnings } from './importWarnings.js'

// Un type n'est proposé ici que s'il a un RowImporter côté serveur : `customers` (I1),
// `subscribers` et `card_credits` (#348), `products` (reprise des produits). On n'offre que ce qui existe.
export const TYPES = [
  ['customers', 'Clients'],
  ['subscribers', 'Abonnements en cours'],
  ['card_credits', 'Soldes de cartes'],
  ['products', 'Produits'],
]

// Les colonnes attendues, dites AVANT le dépôt : un fichier refusé pour une colonne manquante coûte un
// aller-retour avec l'ancien logiciel.
export const COLONNES = {
  customers: 'externalRef ; type (physique ou morale) ; nom ; prenom ; email ; telephone ; dateNaissance…',
  subscribers: 'externalRef ; supportIdentifiant (numéro de carte) ; produit (code du produit Fluvia) ; dateFin ; dateDebut (facultatif) ; typeSupport (RFID ou QR, facultatif) ; clientExternalRef (facultatif)',
  card_credits: 'externalRef ; supportIdentifiant (numéro de carte) ; produit (code d’une carte à entrées) ; creditRestant ; dateFin (facultatif) ; typeSupport (facultatif) ; clientExternalRef (facultatif)',
  products: 'externalRef ; libelle ; type (code d’un type de produit) ; code (facultatif, généré si vide) ; categorieComptable (facultatif) ; canaux (facultatif : guichet, en_ligne, borne, séparés par |) ; description (facultatif) ; entreesPayees, entreesCreditees, validiteJours (facultatifs, types à carte) ; periodicite (facultatif, mensuel ou annuel, types à formule)',
}

// Texte d'aide propre aux produits (plan, étape 10).
export const AIDE_PRODUITS = 'Produits : arrivent en brouillon, sans prix. Complétez tarifs et zones d’accès à l’écran du produit avant de publier. Droits requis : import et création d’offres.'

// Rapport posé après application : { "0": "<résumé>", "<ligne>": "<message>" } ou null.
// Rend { summary, lines } ; lignes triées par numéro. Les messages sont à rendre comme nœuds texte.
export function splitImportReport(report) {
  const entries = formatImportWarnings(report)
  const summary = entries.find((e) => e.line === '0')?.message ?? null
  return { summary, lines: entries.filter((e) => e.line !== '0') }
}

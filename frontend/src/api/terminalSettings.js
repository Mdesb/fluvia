// LE RÉGLAGE DU TERMINAL DE PAIEMENT D'UN POINT DE VENTE (spec TPE lot 1 §6).
//
// Le serveur attend `PointDeVente.tpe = { connecteur, marque?, ref? }` et refuse toute autre forme ;
// sans réglage, le point de vente encaisse par le terminal EXTERNE (le caissier déclare le résultat).
// L'écran Paramètres en fait trois champs, repliés ici en un seul réglage à l'envoi.

// Les connecteurs disponibles ; ceux des lots suivants (Nepting, Stripe) s'ajouteront ici.
export const CONNECTEURS_TPE = [
  { valeur: 'externe', libelle: 'Externe — le caissier déclare le résultat' },
  { valeur: 'caisse_ap_pont', libelle: 'Relié (Caisse-AP) — le montant part au terminal par le pont de caisse' },
  { valeur: 'simule', libelle: 'Simulé — démonstration seulement' },
]

// `existant` : le réglage actuel du point de vente. Ce que le formulaire ne montre pas — la trace de
// la migration (`terminaux`, `ancien`), les paramètres d'un connecteur — est GARDÉ : le reconstruire
// à partir des trois champs l'effaçait à chaque modification (relecture D3). Un réglage d'avant ce
// lot (liste, booléen) n'est pas un objet de paramètres : il n'est pas recopié.
export function avecTerminal({ tpe, tpeMarque, tpeRef, tpeClePont, tpePont, tpeTiroir, ...corps }, existant = null) {
  const garde = existant && typeof existant === 'object' && !Array.isArray(existant) ? existant : {}
  const reglage = { ...garde, connecteur: tpe || 'externe' }
  delete reglage.marque
  delete reglage.ref
  if (typeof tpeMarque === 'string' && tpeMarque.trim()) reglage.marque = tpeMarque.trim()
  if (typeof tpeRef === 'string' && tpeRef.trim()) reglage.ref = tpeRef.trim()
  // Le pont de caisse (#340) : sa clé PUBLIQUE, son adresse sur le poste, et le tiroir qu'il ouvre.
  // Un champ montré et vidé efface le réglage ; un champ absent du formulaire le garde.
  if (typeof tpeClePont === 'string') {
    if (tpeClePont.trim()) reglage.clePont = tpeClePont.trim()
    else delete reglage.clePont
  }
  if (typeof tpePont === 'string') {
    if (tpePont.trim()) reglage.pont = tpePont.trim()
    else delete reglage.pont
  }
  if (typeof tpeTiroir === 'boolean') {
    if (tpeTiroir) reglage.tiroir = true
    else delete reglage.tiroir
  }
  return { ...corps, tpe: reglage }
}

// UN REFUS DU SERVEUR NE DOIT PAS COMMENCER PAR LE NOM D'UN CHAMP (#366).
//
// API Platform préfixe chaque violation du chemin de la propriété (« tpe: Le connecteur… »). Le
// message du serveur est déjà une phrase écrite pour qui règle le point de vente ; seul « tpe: »,
// nom technique de la colonne, n'a pas de sens pour lui. On l'ôte ici, là où l'erreur du terminal
// s'affiche, plutôt que de toucher au préfixe que d'autres écrans lisent.
export function messageTerminal(message) {
  return String(message ?? '').replace(/^tpe:\s*/gim, '')
}

/** À brancher en `.catch` d'une écriture : rejoue la même erreur, message sans préfixe technique. */
export function sansPrefixeTerminal(erreur) {
  if (erreur && typeof erreur.message === 'string') erreur.message = messageTerminal(erreur.message)
  throw erreur
}

// LES ANCIENNES ADRESSES D'ÉCRANS QUI EXISTENT TOUJOURS SOUS UN AUTRE NOM (#366).
//
// `#assistance` rendait « Cet écran n’existe pas » : la route réelle de l'écran d'assistance est
// `#support`. Un favori ou un lien reçu doit y mener sans panneau d'erreur. Contrairement à
// `DEMENAGES` (App.jsx), qui nomme un écran parti AILLEURS dans l'application et demande un clic,
// ici l'écran est le même, simplement renommé : rien à expliquer, on redirige.
//
// Lancer : `cd frontend && node --test src/api/routeAliases.test.js`.

export const TAB_ALIASES = { assistance: 'support' }

/** L'onglet réel pour une adresse demandée ; une adresse sans alias est rendue telle quelle. */
export function canonicalTab(onglet) {
  return Object.hasOwn(TAB_ALIASES, onglet) ? TAB_ALIASES[onglet] : onglet
}

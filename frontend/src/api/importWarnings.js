// Avertissements d'un lot d'import : { "<ligne>": "<message>" } ou null → liste triée par ligne.
// Le message contient une chaîne du CSV : à rendre comme nœud texte, jamais en HTML.
export function formatImportWarnings(warnings) {
  if (!warnings || typeof warnings !== 'object') return []
  return Object.entries(warnings)
    .map(([line, message]) => ({ line, message: String(message) }))
    .sort((a, b) => {
      const na = Number(a.line)
      const nb = Number(b.line)
      if (Number.isNaN(na) || Number.isNaN(nb)) return a.line.localeCompare(b.line)
      return na - nb
    })
}

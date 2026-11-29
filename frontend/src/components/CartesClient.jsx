import { useCallback, useEffect, useRef, useState } from 'react'
import { api, membres } from '../api/client.js'
import { dateFr } from './Liste.jsx'
import { confirmer } from './Confirmation.jsx'
import { cartesVisibles, cartesModifiables, etatCarte } from './cartesClient.js'

/**
 * LES CARTES ET TITRES D'UN CLIENT (CQ-0, G-5 et G-6).
 *
 * Le client désigne la carte, jamais l'inverse : la liste vient de `GET /clients/{id}/cartes`, et
 * « Rattacher » / « Détacher » écrivent via le serveur, qui reste le seul vrai contrôle (cloisonnement
 * par établissement compris). Les règles de visibilité sont dans `cartesClient.js`.
 *
 * ⚠ « AUCUNE CARTE » N'EST PAS « LECTURE IMPOSSIBLE ». Comme pour les abonnements, un refus ne se dit
 * pas « aucune carte » : ce serait affirmer une absence qu'on n'a pas mesurée.
 */
export default function CartesClient({ client, droits, capacites }) {
  const [cartes, setCartes] = useState(undefined)
  const [ouvert, setOuvert] = useState(false)
  const [identifiant, setIdentifiant] = useState('')
  const [busy, setBusy] = useState(false)
  const [erreur, setErreur] = useState(null)
  const [erreurListe, setErreurListe] = useState(null)
  const [succes, setSucces] = useState(null)
  const [enCours, setEnCours] = useState(null) // rightId de la ligne en cours de détachement
  const champ = useRef(null)

  const visible = cartesVisibles(droits, capacites)
  const modifiable = cartesModifiables(droits)

  const charger = useCallback(async () => {
    if (!client?.id || !visible) return
    try {
      setCartes(membres(await api.cartesDuClient(client.id)))
    } catch {
      setCartes(null)
    }
  }, [client?.id, visible])

  useEffect(() => { charger() }, [charger])

  // Le focus va au champ à l'ouverture du formulaire et après chaque erreur.
  useEffect(() => {
    if (ouvert) champ.current?.focus()
  }, [ouvert, erreur])

  if (!visible) return null

  async function rattacher(e) {
    e.preventDefault()
    const n = identifiant.trim()
    if (n === '') {
      setErreur('Saisissez le numéro de la carte.')
      return
    }
    setBusy(true)
    setErreur(null)
    setErreurListe(null)
    setSucces(null)
    try {
      await api.rattacherCarte(client.id, n)
      setIdentifiant('')
      setOuvert(false)
      setSucces(`Carte ${n} rattachée.`)
      await charger()
    } catch (err) {
      // Le message du serveur est repris tel quel : ses refus (introuvable, déjà portée, autre
      // établissement) sont distincts et parlants.
      setErreur(err?.message || 'Le rattachement n’a pas abouti.')
    } finally {
      setBusy(false)
    }
  }

  async function detacher(c) {
    if (enCours) return // un second clic pendant l'appel est ignoré
    const ok = await confirmer({
      titre: `Détacher la carte ${c.supportNumber || ''} ?`.replace('  ', ' '),
      texte: 'La carte ne sera plus liée à ce client.',
      libelleOk: 'Détacher',
      danger: true,
    })
    if (!ok) return
    setErreurListe(null)
    setSucces(null)
    setEnCours(c.rightId)
    try {
      await api.detacherCarte(client.id, c.rightId)
      setSucces(`Carte ${c.supportNumber || ''} détachée.`.replace('  ', ' '))
      await charger()
    } catch (err) {
      setErreurListe(err?.message || 'Le détachement n’a pas abouti.')
    } finally {
      setEnCours(null)
    }
  }

  return (
    <div>
      <div className="fiche-sec">
        Cartes et titres {Array.isArray(cartes) ? `(${cartes.length})` : ''}
      </div>

      {modifiable && !ouvert && (
        <button type="button" className="btn" onClick={() => { setOuvert(true); setErreur(null); setSucces(null) }}>
          Rattacher une carte
        </button>
      )}

      {modifiable && ouvert && (
        <form onSubmit={rattacher} style={{ display: 'flex', gap: 'var(--esp-serre)', alignItems: 'flex-end', flexWrap: 'wrap' }}>
          <div className="field" style={{ marginBottom: 0 }}>
            <label htmlFor="carte-identifiant">N° de carte</label>
            <input
              id="carte-identifiant"
              ref={champ}
              value={identifiant}
              onChange={(e) => setIdentifiant(e.target.value)}
              aria-invalid={erreur ? 'true' : undefined}
              aria-describedby={erreur ? 'carte-erreur' : undefined}
              autoComplete="off"
            />
          </div>
          <button type="submit" className="btn primary" disabled={busy}>
            {busy ? 'Rattachement…' : 'Rattacher'}
          </button>
          <button type="button" className="btn" onClick={() => { setOuvert(false); setErreur(null) }}>
            Annuler
          </button>
        </form>
      )}
      {erreur && <div id="carte-erreur" className="banner banner-error" role="alert">{erreur}</div>}
      {succes && <div className="banner banner-ok" role="status">{succes}</div>}
      {erreurListe && <div className="banner banner-error" role="alert">{erreurListe}</div>}

      {cartes === undefined && <div className="empty" style={{ padding: 'var(--esp-large)' }}>Lecture…</div>}

      {cartes === null && (
        <div className="banner banner-warn">
          Les cartes n’ont pas pu être lues. La liste est vide parce que la lecture a échoué, pas
          parce que ce client n’en a aucune.
        </div>
      )}

      {Array.isArray(cartes) && cartes.length === 0 && (
        <div className="empty" style={{ padding: 'var(--esp-large)' }}>Aucune carte ni titre n’est rattaché à ce client.</div>
      )}

      {Array.isArray(cartes) && cartes.length > 0 && (
        <div style={{ overflowX: 'auto' }}>
          <table className="tbl">
            <thead>
              <tr>
                <th>N°</th><th>Produit</th><th>Établissement</th><th>Validité</th><th>Crédit</th><th>État</th>
                {modifiable && <th><span className="sr-only">Actions</span></th>}
              </tr>
            </thead>
            <tbody>
              {cartes.map((c) => {
                const etat = etatCarte(c.state)
                return (
                  <tr key={c.rightId}>
                    <td className="mono">{c.supportNumber || '—'}</td>
                    <td>{c.productLabel || '—'}</td>
                    <td>{c.establishment?.name || '—'}</td>
                    <td>{c.windowStart || c.windowEnd ? `${dateFr(c.windowStart)} → ${dateFr(c.windowEnd)}` : '—'}</td>
                    <td className="num">{c.creditRemaining ?? '—'}</td>
                    <td><span className={`badge ${etat.ton}`} title={etat.titre}>{etat.libelle}</span></td>
                    {modifiable && (
                      <td>
                        <button
                          type="button"
                          className="btn danger"
                          aria-label={`Détacher la carte ${c.supportNumber || ''}`.trim()}
                          disabled={enCours === c.rightId}
                          onClick={() => detacher(c)}
                        >
                          {enCours === c.rightId ? 'Détachement…' : 'Détacher'}
                        </button>
                      </td>
                    )}
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      )}
    </div>
  )
}

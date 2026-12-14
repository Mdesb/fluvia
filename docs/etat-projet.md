# Tableau de bord — Fluvia

> **Vue régénérée par `/point-projet`** — ne pas éditer à la main, ne rien y stocker d'introuvable ailleurs.
> Dernière mise à jour : 14/12/2026 (cycle complet — retrait de Project, Lodging et Dining).
> Sources : PR et Issues GitHub, `COORDINATION/DECISIONS.md`, `features/`.

## Où on en est
Deux chantiers attendent ton feu vert pour sortir du brouillon. Le **retrait de Project, Lodging et Dining** (D140, PR #386) est construit, relu en mode adversarial, vérifié de bout en bout et contre sa spec. La **reprise des produits** (lot A de #348, PR #385) en est au même point ; les lots B (tarifs) et C (personnel) restent à lancer.

## Dernières livraisons
| Date | Livré | Impact pour l'utilisateur |
|------|-------|---------------------------|
| 14/12/2026 | Retrait de Project, Lodging et Dining (#386, en brouillon, CI verte) | Les écrans projets, hébergement et restauration disparaissent ; leurs données, options et activations sont purgées ; le séjour reste activable seul |
| 14/12/2026 | Correctif nginx / déploiement (#384, fusionnée) | — |
| 10/12/2026 | Reprise des produits (#385, en brouillon, CI verte) | Un catalogue se reprend d'un fichier : produits en brouillon, sans prix, code final de chaque ligne dans un rapport |
| 10/12/2026 | Porteur d'une carte (#383, CQ-0) | Une carte d'accès peut être rattachée à la fiche d'un client |
| 10/12/2026 | Aide de la borne libre-service (#379) | La fiche d'aide s'adresse aux agents |

## Reste à faire (par module)
- **Import / reprise (#348)** — lot B tarifs *(prioritaire : un produit repris ne se publie pas sans prix)*, lot C personnel.
- **Abonnements clients** — #14 (onglet Exploitation, encore ouverte), #96 (deux jeux de CGV), #101 (parcours à alléger et dé-jargonner).
- **Retrait des modules, au déploiement** — compter les lignes des tables supprimées en préprod/prod avant de passer la migration (non bloquant), et mesurer `atz_operation_sensible` pour ces modules.
- **Déploiement** — `deploy-preprod.sh` sert le nouveau code (`up -d`) avant de jouer les migrations : quelques instants de code neuf sur données anciennes à chaque déploiement qui migre.
- **PR en brouillon à trancher** — #372 (probablement redondante depuis #384), #373 à #378, #380 à #382, et plus anciennes (#80, #305, #308, #312, #313).

## ⏳ En attente de toi (décisions / validations)
- **#386** — passer le retrait des modules en « prête » (fusion automatique sur CI verte). Une fois fusionné, données supprimées sans archive (ta décision).
- **#386, spec** — y écrire que les lignes de base des garde-fous ont été retouchées à la main (un regel aurait embarqué la dérive d'autres chantiers).
- **#385** — passer la reprise des produits en « prête ».
- **Sondage des codes produits** — le message « code indisponible » révèle qu'un code existe, y compris dans un autre établissement. À arbitrer : laisser, ou rendre l'unicité des codes locale.
- **Lot suivant de #348** — B (tarifs) ou C (personnel).
- **#305** — CP-1 de la spec VERI*FACTU.

## Santé du projet
| Indicateur | État | Dernier contrôle |
|------------|------|------------------|
| CI (garde-fous + banc d'essai) | 🟢 sur #386 et #385 | 14/12/2026 |
| Suite PHP complète | 🟢 3361 tests, 25734 assertions | 14/12/2026 (branche `feature/retrait-project-lodging-dining`) |
| Garde-fous en local | 🟠 3/62 en échec sur l'hôte (PHP 8.3) ; les deux relancés en PHP 8.4 sont verts, le troisième est vert en CI | 14/12/2026 |
| Dérive de schéma | 🟠 132 instructions, identique à `main` (préexistante, surtout des index renommés) | 14/12/2026 |
| Cohérence (`/verifier-coherence`) | non relancé | — |
| Performance requêtes (`/audit-donnees`) | non relancé | — |

# Tableau de bord — Fluvia

> **Vue régénérée par `/point-projet`** — ne pas éditer à la main, ne rien y stocker d'introuvable ailleurs.
> Dernière mise à jour : 10/12/2026 (cycle complet — reprise des produits, lot A de #348).
> Sources : PR et Issues GitHub, `COORDINATION/DECISIONS.md`, `features/`.

## Où on en est
La reprise de données d'un exploitant qui arrive (#348) avance par lots. Le **lot A, les produits**, est construit, relu en mode adversarial et vérifié contre sa spec ; il attend ton feu vert pour sortir du brouillon (PR #385). Les lots B (tarifs) et C (personnel) restent à lancer.

## Dernières livraisons
| Date | Livré | Impact pour l'utilisateur |
|------|-------|---------------------------|
| 10/12/2026 | Reprise des produits (#385, en brouillon, CI verte) | Un catalogue se reprend d'un fichier : produits en brouillon, sans prix, code final de chaque ligne dans un rapport |
| 10/12/2026 | Porteur d'une carte (#383, CQ-0) | Une carte d'accès peut être rattachée à la fiche d'un client |
| 10/12/2026 | Aide de la borne libre-service (#379) | La fiche d'aide s'adresse aux agents |
| 08/11/2026 | Trousseau de clés NF525 (#368) | Scellement en échec fermé, garde au déploiement |
| 08/11/2026 | Reprise des abonnements et soldes de cartes (#356) | Abonnements en cours et crédits restants se reprennent |

## Reste à faire (par module)
- **Import / reprise (#348)** — lot B tarifs *(prioritaire : un produit repris ne se publie pas sans prix)*, lot C personnel.
- **Import, dettes relevées** — le parseur CSV ne retire pas le BOM UTF-8 et décode tout le fichier avant le plafond ; le refus de doublon par empreinte ne filtre pas par type ; colonnes de référence produit sans index (`vente_ligne.produit`…).
- **PR en brouillon à trancher** — #372 à #378, #380 à #382, #384, et plus anciennes (#80, #305, #308, #312, #313).

## ⏳ En attente de toi (décisions / validations)
- **#385** — passer la reprise des produits en « prête » (fusion automatique sur CI verte).
- **Sondage des codes produits** — le message « code indisponible » révèle qu'un code existe, y compris dans un autre établissement (borné à 5 000 lignes par fichier). À arbitrer : laisser, ou rendre l'unicité des codes locale.
- **Lot suivant de #348** — B (tarifs) ou C (personnel).
- **#305** — CP-1 de la spec VERI*FACTU.

## Santé du projet
| Indicateur | État | Dernier contrôle |
|------------|------|------------------|
| CI (garde-fous + banc d'essai) | 🟢 sur #385 | 10/12/2026 |
| Suite PHP complète | 🟢 3541 tests, 26675 assertions | 10/12/2026 (branche `feature/reprise-produits`) |
| Garde-fous en local | 🟠 3/62 en échec, tous dus au PHP 8.3 de l'hôte (8.4 exigé) | 10/12/2026 |
| Cohérence (`/verifier-coherence`) | non relancé | — |
| Performance requêtes (`/audit-donnees`) | non relancé | — |

# Suivi d'implémentation — cq0-porteur-droit-acces

**État :** review
**Branche :** feature/cq0-porteur-droit-acces
**Spec :** features/cq0-porteur-droit-acces/specs/spec-cq0-porteur-droit-acces.md
**Plan :** features/cq0-porteur-droit-acces/plans/plan-cq0-porteur-droit-acces.md

## Checkpoints

- [x] **CP-1** — spec validée par Maxime le 29/11/2026
- [x] **CP-2** — plan : porte automatique (Maxime : « pas besoin de vérifier, lance le dev »)
- [ ] **CP-3** — CI verte et résumé de PR

## Étapes (reprises du plan)

- [x] Étape 1 — porteur dans le modèle, migration, invariant de groupe (G-1)
- [x] Étape 2 — le porteur ne sort pas : tests G-9
- [x] Étape 3 — plomberie des avertissements d'import (G-2)
- [x] Étape 4 — l'import rattache par `clientExternalRef` (G-2)
- [x] Étape 5 — annulation exacte (G-3)
- [x] Étape 6 — la vente identifiée pose le porteur (G-4)
- [x] Étape 7 — lecture des cartes d'un client sur le groupe (G-5)
- [x] Étape 8 — rattacher et détacher depuis la fiche (G-6)
- [x] Étape 9 — recherche par n° de carte (G-7)
- [x] Étape 10 — export RGPD et registre (G-8)
- [x] Étape 11 — bloc « Cartes et titres » de la fiche client (G-5, G-6)
- [x] Étape 12 — avertissements visibles dans l'écran de reprise (G-2)
- [x] Étape 13 — décision D138, vérification spec ↔ code

## Journal de Session

- 29/11 — Étape 4 : `CustomerRowImporter` ne pose pas `Client.externalRef` ; la résolution lit aussi
  `ImportedEntityRef` sur le groupe (sinon toute carte d'un client repris tombait en « introuvable »).
- 29/11 — Chaque étape relue par `relecteur` et `security-reviewer` en mode adversarial (et
  `relecteur-ui` pour l'étape 11) ; aucun bloquant ; corrections intégrées aux commits.
- 29/11 — D138 (porteur d'une carte) ; numéro figé. D134 à D137 sont pris par des PR ouvertes.

## Journal de Rétropropagation

- 29/11/2026 — `/verifier-specs` : aucun bug, 9 écarts légitimes (E1 à E9), validés par Maxime ;
  ajoutés à la spec (section « Ajustements découverts en construction », et G-2 3e puce).

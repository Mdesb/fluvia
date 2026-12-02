# Suivi d'implémentation — reprise-produits

**État :** build <!-- discovery → spec → plan → build → review → done -->
**Branche :** feature/reprise-produits
**Spec :** features/reprise-produits/specs/spec-reprise-produits.md
**Plan :** features/reprise-produits/plans/plan-reprise-produits.md

## Checkpoints

- [x] **CP-1** — spec validée par Maxime, 02/12/2026
- [x] **CP-2** — porte automatique, 02/12/2026
- [ ] **CP-3** — revue avant merge (date + qui)

## Étapes (reprises du plan)

<!-- Coche au fur et à mesure. Ne modifie jamais une étape déjà « fait » : crée une nouvelle étape. -->

- [ ] Étape 0 — porte : #383 fusionnée (précondition de 7 à 10)
- [x] Étape 1 — `off_produit.import_batch_ref`, migration à la main (G-4, G-7)
- [x] Étape 2 — `SearchLabelProjector` partagé (G-4)
- [x] Étape 3 — `ProductReferenceChecker`, 13 colonnes (G-7)
- [ ] Étape 4 — `ProductRowReader` (G-2)
- [ ] Étape 5 — `ProductImportLookup` (G-3, G-5, G-6)
- [ ] Étape 6 — `ProductRowImporter` + `ImportType::Products` (G-1 à G-7)
- [ ] Étape 7 — droits `offre.creer` (G-8)
- [ ] Étape 8 — avertissements du rejeu (G-6, G-9)
- [ ] Étape 9 — rapport après application (G-5, G-9)
- [ ] Étape 10 — écran (G-9)
- [ ] Étape 11 — clôture

## Journal de Session

<!-- Décisions prises en cours de route, écarts constatés, changements d'avis. Append-only. -->

- **02/12/2026, étapes 1 à 3.**
  - **Écarts au plan.**
    - Le projecteur s'appelle `SearchLabelProjector`, car le garde-fou D5 refuse « Libelle » dans un fichier ajouté.
    - P-4 compte 13 colonnes au lieu de 11 : s'ajoutent `Padel\LocationMateriel::article` et `Offre\Promotion::eligibilite`.
  - **Revue adversariale.**
    - `relecteur` : à corriger. Les colonnes JSON sont en `utf8mb4_bin`, donc un identifiant écrit en majuscules dans un kiosque échappait au `LIKE`. Corrigé par `LOWER(col) LIKE`, avec un test qui échoue sans la correction (mutation vérifiée).
    - `security-reviewer` : pas de bloquant. Le contrôle coûtait N × 13 balayages. Il passe à `isAnyReferenced()` : une requête par colonne et par tranche de 200 identifiants.
    - Reporté à l'étape 6 : contrôle et suppression dans la même transaction, sous verrou.
  - **Remarque acceptée.** `Reporting\Mesure.produit` bloque l'annulation une fois le reporting calculé. C'est le sens sûr de G-7.
  - **Tests.** `tests/Import` + `tests/Offre` : 172 tests, 0 échec.

## Journal de Rétropropagation

<!-- Rempli par /verifier-specs : date, écart trouvé, décision prise, fichier spec modifié. -->

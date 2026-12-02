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
- [x] Étape 4 — `ProductRowReader` (G-2)
- [x] Étape 5 — `ProductImportLookup` (G-3, G-5, G-6)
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

- **02/12/2026, étapes 4 et 5.**
  - **Écarts au plan.**
    - Trois DTO ajoutés (`ProductRowData`, `KnownProduct`, `CategoryLookupResult` + enum `CategoryLookupStatus`) ; `findKnownProduct` lit la référence en scalaire par la chaîne `'products'` (le cas `ImportType::Products` n'existe pas avant l'étape 6, l'entité ne s'hydrate pas sans lui). Étape 6 : remplacer la chaîne par le cas d'enum.
    - Ajout de `listTypeCodes()` (message « type inconnu »).
    - Le Reader refuse aussi une valeur numérique > 2147483647 ; les contrôles de facette (carnet/formule) restent à l'importeur (étape 6).
  - **Tests.** `tests/Import` : 85 tests, 0 échec ; garde-fous : 4 échecs connus (environnement).

## Journal de Rétropropagation

<!-- Rempli par /verifier-specs : date, écart trouvé, décision prise, fichier spec modifié. -->

## Arbitrage de Maxime du 02/12/2026 : sondage des codes produits

**Contexte.** La revue sécurité des étapes 4 et 5 relève que le refus « code indisponible », imposé par G-5 et global par nature, permet de vérifier si un code donné existe ailleurs.

**Décision.** On garde le refus et on ajoute un plafond de **5 000 lignes** par fichier de produits. Il sera posé à l'étape 6.

**Contrepartie.** Sonder les codes reste possible pour un exploitant qui a les droits d'import et `offre.creer`, mais lentement et de façon visible dans les lots. Ce sondage ne révèle qu'un code, jamais le client qui le porte.

- **02/12/2026, revue adversariale des étapes 4 et 5.**
  - `relecteur` et `security-reviewer` : aucun bloquant. Huit corrections sont faites :
    1. un produit connu n'est rendu que s'il est rattaché à l'établissement du lot, et à lui seul ;
    2. les longueurs sont bornées ;
    3. les plafonds numériques sont fixés (validité 36 500 jours, entrées 100 000) ;
    4. la casse des canaux et de la périodicité est ignorée ;
    5. le code produit est restreint à `[A-Za-z0-9._-]` ;
    6. un libellé ou une description qui commence par `=`, `+` ou `@` est refusé, contre l'injection de formule ;
    7. les valeurs reprises dans les messages sont tronquées ;
    8. les tests sont complétés.
  - Tests : `tests/Import` passe, 113 tests, aucun échec.
  - Reporté à l'étape 6 : le plafond de 5 000 lignes, et l'emploi de `ImportType::Products` à la place de `REF_TYPE`.
  - Remarque, hors périmètre : `CsvImportParser` ne retire pas le BOM UTF-8 d'un CSV issu d'Excel. Dette préexistante, à signaler.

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

- [x] Étape 0 — porte : #383 fusionnée (précondition de 7 à 10) — fusionnée, constaté le 10/12/2026
- [x] Étape 1 — `off_produit.import_batch_ref`, migration à la main (G-4, G-7)
- [x] Étape 2 — `SearchLabelProjector` partagé (G-4)
- [x] Étape 3 — `ProductReferenceChecker`, 13 colonnes (G-7)
- [x] Étape 4 — `ProductRowReader` (G-2)
- [x] Étape 5 — `ProductImportLookup` (G-3, G-5, G-6)
- [x] Étape 6 — `ProductRowImporter` + `ImportType::Products` (G-1 à G-7)
- [x] Étape 7 — droits `offre.creer` (G-8)
- [x] Étape 8 — avertissements du rejeu (G-6, G-9)
- [x] Étape 9 — rapport après application (G-5, G-9)
- [x] Étape 10 — écran (G-9)
- [x] Étape 11 — clôture (10/12/2026 : D139 figée, SPEC-REPRISE-INITIALE §4, /verifier-specs E1–E12, suite PHP complète 3541 OK, garde-fous 3/62 en échec local tous dus au PHP 8.3 de l'hôte, /point-projet). Mesure préprod des codes `off_type_produit` : non faite (pas d'accès préprod depuis cette session).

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

- **10/12/2026, E1.** Écart : le rapport après application n'était pas conservé (code généré visible une fois) ; ajouté `ImportBatch.report` (clé 0 = résumé), groupe `import_batch:read_content`, remis à nul à l'annulation, bouton « Rapport », migration JSON nullable. Décision : spec corrigée, validée par Maxime (« Tout reporter »). Section modifiée : G-5, Contraintes.
- **10/12/2026, E2.** Écart : catégorie portée par plusieurs catégories = ambiguë, erreur (sinon choix arbitraire). Décision : spec corrigée, validée par Maxime (« Tout reporter »). Section modifiée : G-3.
- **10/12/2026, E3.** Écart : fichier > 5 000 lignes refusé en bloc (ligne 0), arbitrage sécurité du 02/12. Décision : spec corrigée, validée par Maxime (« Tout reporter »). Section modifiée : G-1.
- **10/12/2026, E4.** Écart : produit connu mais plus rattaché au seul établissement du lot : ignoré, message neutre (cloisonnement). Décision : spec corrigée, validée par Maxime (« Tout reporter »). Section modifiée : G-6.
- **10/12/2026, E5.** Écart : code fourni limité à `[A-Za-z0-9._-]`, 64 caractères (revue adversariale). Décision : spec corrigée, validée par Maxime (« Tout reporter »). Section modifiée : G-5.
- **10/12/2026, E6.** Écart : bornes de longueur et numériques, cohérence des entrées, refus des préfixes de formule, casse ignorée pour canaux et périodicité (revue sécurité). Décision : spec corrigée, validée par Maxime (« Tout reporter »). Section modifiée : G-2.
- **10/12/2026, E7.** Écart : rejeu : colonne facultative vide conserve la valeur, `type` et `code` ignorés, facettes sur le type réel, produit disparu recréé. Décision : spec corrigée, validée par Maxime (« Tout reporter »). Section modifiée : G-6.
- **10/12/2026, E8.** Écart : annuler le lot d'origine supprime les produits même mis à jour par un rejeu ; contrôle refait sous verrou ; plafond 5 000 valable à l'annulation. Décision : spec corrigée, validée par Maxime (« Tout reporter »). Section modifiée : G-7.
- **10/12/2026, E9.** Écart : valeurs `guichet`, `en_ligne`, `borne` (enum `Canal`). Décision : spec corrigée, validée par Maxime (« Tout reporter »). Section modifiée : G-2 `canaux`.
- **10/12/2026, E10.** Écart : sans `offre.creer`, lots de produits invisibles en lecture (404, absents de la liste) ; actions en 403 (D139). Décision : spec corrigée, validée par Maxime (« Tout reporter »). Section modifiée : G-8.
- **10/12/2026, E11.** Écart : #383 fusionnée : `RowWarningsInterface` / `ImportBatch.warnings`. Décision : spec corrigée, validée par Maxime (« Tout reporter »). Section modifiée : Contraintes (Avertissements).
- **10/12/2026, E12.** Écart : ajout du test : rôle personnalisé sans `offre.creer` ne peut plus reprendre de produits (contrepartie de D139). Décision : spec corrigée, validée par Maxime (« Tout reporter »). Section modifiée : Critères d'acceptation G-8.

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

- **02/12/2026, étape 6.**
  - **Écarts au plan.**
    - Ajout de `ProductAssembler` (construction et mise à jour du produit), pour tenir le seuil de 400 lignes.
    - Plafond de 5 000 lignes : erreur de lot sur la ligne 0 (convention de `CardCreditRowImporter`), rien d'autre n'est contrôlé.
    - `REF_TYPE` remplacé par `ImportType::Products->value`.
    - Rejeu : une colonne facultative vide laisse la valeur en place (ne vide pas ce que l'écran a complété). Type et code du fichier ignorés, facettes jugées sur le type réel du produit.
    - Annulation : `RevertImportBatchProcessor` appelle `isReferenced` hors transaction puis `revert` dans une autre. Le produit refait donc le contrôle dans `revert()`, après `SELECT … FOR UPDATE`, et lève 409. Limité au type products, processeur inchangé.
    - Le verrou ne protège pas les colonnes nues (sans clé étrangère) : la fenêtre se réduit à la durée de la transaction.
    - Extraction du trait de test `DesignatesProductRows` depuis `ProductReferenceCheckerTest`.
  - **Tests.** `tests/Import` + `tests/Offre` : 268 tests, 0 échec. Garde-fous : 4 échecs connus (environnement).

- **02/12/2026, étape 6, corrections après revues adversariales.**
  - **Corrigé.**
    - Coût de l'annulation : `ReverseReferenceChecker::isAnyReferenced` (une requête par association et par tranche de 200, associations en cache), utilisé par `ProductRowImporter` pour tout le lot ; test de comptage des requêtes.
    - `revert()` : le `SELECT … FOR UPDATE` est la première lecture de la transaction ; le 409 est levé après la transaction ; test HTTP « publié entre le contrôle préalable et le verrou ».
    - Rejeu : `entreesCreditees` vide conserve la valeur existante (relevée aux payées si elle passait dessous).
    - Doublons d'`externalRef` et de `code` comparés sans casse ni accents ; réservation des codes dans `ProductCodeReservation`, testée seule.
    - Le lecteur refuse aussi `\n` en tête, et un `externalRef` commençant par `=`, `+` ou `@`.
    - Tests de facettes sur le type réel, témoins positifs de cloisonnement.
  - **Notes.**
    - Le plafond de 5 000 lignes vaut aussi pour l'annulation.
    - Annuler un lot d'origine supprime les produits qu'il a créés, même mis à jour par un rejeu.
    - Les colonnes nues sans index (`vente_ligne.produit`…) sont une dette mesurée : chaque contrôle y fait un balayage.
    - Le parseur décode tout le fichier avant le plafond : défaut hérité, hors périmètre.
    - Le 409 reste levé dans la closure `wrapInTransaction` du processeur (il enveloppe `revert()`) : l'EntityManager y est fermé, la réponse reste un 409 propre. Y remédier suppose de modifier le processeur, pour tous les types.

### Étapes 7 et 8 (10/12/2026)
- Droit `offre.creer` : `RowPermissionsInterface` (facultative) + `ImportPermissionGuard` (décide sur le type stocké, `Security::isGranted('PERM', …)` sur l'établissement actif). Validation, application, annulation : `AccessDeniedException` (même 403/corps qu'un droit `import.*` manquant). Lecture : `ImportScopeExtension` exclut les lots de ces types sur les GET (item et collection, 404 / absent) ; les POST appliquer/annuler restent en 403 par leur processor.
- Écart : `RowImporterRegistry` inchangé ; le guard prend son propre itérateur d'importeurs. Tests de produits : l'administrateur du socle reçoit `offre.creer` dans `ProductImportTestCase`.
- Étape 8 : `warnings()` dans `ProductRowImporter` (publié / archivé / hors établissement, message neutre) ; vide au-delà de `MAX_ROWS`. Un produit disparu n'est pas sauté (recréé) : pas d'avertissement.
- Corrections après revue adversariale : filtre de type de `ImportScopeExtension` appliqué sauf POST explicite (opération nulle = filtre) ; établissement actif contrôlé (422) avant le guard à la validation ; tests ajoutés (lecture inter-établissements avec témoin, `subscribers`/`card_credits` valides sans `offre.creer`, `warnings()` > 5000 lignes sans requête avec témoin, produit disparu avec témoin publié, extension à opération nulle).
- **Constat « qui porte `offre.creer` en production » (mesuré dans migrations, `InstallPlatformCommand`, `ProvisioningService`, fixtures) :** la permission est créée par `Version20260814164700`. Le rôle modèle « Administrateur d'établissement » (`Version20260824233000`) porte `*.*` ; `ProvisioningService` et `InstallPlatformCommand` en copient les permissions : les administrateurs provisionnés ont donc `offre.creer`. `Version20260826170000` accorde le module `offre` entier à des profils de démonstration (Caissier, Responsable de site, Agent d'accueil réservation, Gestionnaire boutique) si ces rôles existent. « Administrateur groupe » n'a `offre.*` que par `OffreFixtures` (fixtures, pas de migration), et son `*.lire` ne couvre pas `creer`. Donc des rôles réels l'ont : rien n'est changé. Conséquence à savoir : des rôles personnalisés sans `offre.creer` ne pourront plus reprendre de produits.

### Étapes 9 et 10 (10/12/2026)
- Étape 9 : `ImportBatch.report` (JSON nullable), migration `Version20261210090000` écrite à la main (`ALTER TABLE import_batch ADD report JSON DEFAULT NULL`, identique au `--dump-sql`). Après application, `--dump-sql` ne montre plus que la dérive étrangère `finance_treasury_cash_alert`. `ProductRowImporter::apply()` pose le rapport : par ligne « produit créé / mis à jour, code X » ou « ignorée », clé 0 = résumé. Autres types : `report` nul (omis du JSON). Test : `ProductReportTest` (3 tests).
- Étape 10 : `frontend/src/api/importTypes.js` (`TYPES`, `COLONNES` avec `products`, `AIDE_PRODUITS`, `splitImportReport` qui s'appuie sur `formatImportWarnings`) + test `node --test`. `Imports.jsx` importe le module ; après « Appliquer », la fenêtre de rapport s'ouvre avec le résumé et le code de chaque ligne (nœuds texte). L'astuce « zone d'accès » ne vaut plus que pour `subscribers`/`card_credits`.
- Écarts : pas de script `lint` dans `frontend/package.json` (non lancé) ; `npm ci` a installé `node_modules` (build vert).
- Corrections après revue adversariale (relecteur + security-reviewer, 10/12/2026) : `report` passe au groupe `import_batch:read_content` (Get et appliquer ; hors collection, jusqu'à 5000 lignes) ; l'annulation remet `report` à `null` (il décrirait des produits supprimés) ; l'écran n'affiche le rapport que d'un lot `applied` et offre un bouton « Rapport » sur un lot de produits appliqué sans avertissement (sinon le code généré n'était visible qu'une fois). Tests ajoutés : collection sans `report` (témoin : l'item le porte), annulation qui l'efface en base (témoin : présent avant). `tests/Import` + `tests/Offre` : 314 OK.
- Constat hors périmètre (security-reviewer), à arbitrer par Maxime : `isCodeTaken` est global, donc un utilisateur ayant `offre.creer` peut sonder, par « le code X est indisponible », l'existence d'un code produit d'un autre établissement. Préexistant aux étapes 9-10, borné par le plafond de 5000 lignes.
- Limite connue : le rapport d'un lot de rejeu B reste affiché si l'on annule ensuite le lot d'origine A (qui supprime les produits, cf. notes de l'étape 6).

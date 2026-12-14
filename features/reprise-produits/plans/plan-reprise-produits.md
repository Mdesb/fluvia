# Plan — reprise-produits (lot A du #348 : reprendre le catalogue par fichier)

**Spec :** `features/reprise-produits/specs/spec-reprise-produits.md` (CP-1 le 02/12/2026)
**Faits :** `features/reprise-produits/refs/faits-existant.md`
**Branche :** `feature/reprise-produits` (partie d'origin/main 5b36f37d)
**État :** en attente de CP-2 (porte automatique).
**Zone sensible :** base (2 colonnes), cloisonnement multi-tenant, catalogue (caisse, TVA). `relecteur` et `security-reviewer` en mode adversarial sur les étapes 3, 5, 6, 7.

## 0. En clair (pour le responsable produit)

On ajoute « Produits » à la reprise initiale. L'exploitant dépose un CSV ; le serveur vérifie tout sans rien écrire,
puis crée les produits **en brouillon**, rattachés à son seul établissement. Rejouer le fichier met à jour les
brouillons et signale (sans bloquer) ceux déjà publiés. Annuler un lot supprime ses produits, sauf si l'un a servi
(vente, abonnement repris, tarif, etc.). Il faut les droits d'import **et** « créer des offres ». Aucun prix, aucune
publication, aucune catégorie créée.

## 1. Objectifs (repris tels quels de la spec)

| # | Objectif |
|---|---|
| G-1 | Un type d'import `products` dans le cadre existant (valider sans écrire, appliquer, annuler). |
| G-2 | Les colonnes (obligatoires : `externalRef`, `libelle`, `type` ; facultatives : `code`, `categorieComptable`, `canaux`, `description`, `entreesPayees`, `entreesCreditees`, `validiteJours`, `periodicite`) et leurs erreurs nommant la ligne. |
| G-3 | Catégorie comptable résolue par libellé (commune ou locale à l'établissement du lot), jamais créée. |
| G-4 | Toujours en brouillon, rattaché au seul établissement du lot. |
| G-5 | Code fourni repris s'il est libre, sinon « code indisponible » sans fuite ; code généré si vide ; code final rendu dans le rapport. |
| G-6 | Rejeu : brouillon mis à jour ; publié/archivé ignoré avec avertissement. |
| G-7 | Annulation sûre : refusée (409) dès qu'un produit a servi, y compris par une référence invisible à Doctrine. |
| G-8 | Droits : import habituel **et** `offre.creer` (annulation : `import.revert` **et** `offre.creer`). |
| G-9 | L'écran propose « Produits » + colonnes ; le rapport sépare erreurs et avertissements. |

## 2. Décisions

**P-1 — On bâtit sur le cadre existant, sans le modifier sauf deux ajouts facultatifs.** Un `ProductRowImporter`
(`app/src/Import/Service/`, tag automatique par `RowImporterInterface`, `RowImporterRegistry` inchangé) + un cas
`ImportType::Products = 'products'` (`app/src/Import/Enum/ImportType.php`). Deux capacités *facultatives*, sur le patron
de `RowWarningsInterface` (#383) : `RowPermissionsInterface` (P-5) et le rapport (P-7). Source : plan-import-i1 §0.3,
`RowImporterInterface` (docblock : « chaque type futur ajoute une implémentation taguée »).

**P-2 — Écriture directe vers Offre, assumée (même dette que `CustomerRowImporter`, D2).** Justification : comme
pour les clients, la reprise doit savoir dans la même transaction combien de lignes sont créées ; un événement
asynchrone ne le garantit pas, et `ProduitProcessor` est un processor d'API (il exige une `Operation`, le contexte
d'établissement *actif* et la désérialisation HTTP). On **réutilise** ce qui est public et pur, on **reproduit**
le reste, et on ne touche à rien d'autre :
- code : `GenerateurCodeProduit::generer()` (existant, public) ; l'import garde en plus un ensemble de codes déjà
  tirés dans le lot (la boucle anti-collision du service ne voit pas les produits non encore écrits) ;
- `libelleRecherche` : la projection est une méthode **privée** de `ProduitProcessor` (`projeterLibelle`, l. 203). Pour
  ne pas la dupliquer (risque de divergence), étape 2 l'extrait dans un service pur `LibelleRechercheProjector`
  utilisé par les deux ;
- rattachement : `Produit::addEtablissement($batch->getEstablishment())`, **jamais** le socle (D92), **jamais**
  une colonne du fichier (D41) ;
- `ResolveurFacettes` (existant) sert à savoir quelles colonnes le type accepte (carnet → carte, formule → périodicité) ;
- **jamais** `setStatut(Publie)` : on laisse le statut par défaut `Brouillon`, `PublicationGuard` reste le seul chemin ;
- **pas** d'appel à `DefaultCategoryResolver::appliquer()` : G-3 dit « vide → sans catégorie » ; appliquer le défaut du
  type donnerait une catégorie (donc une TVA, D123) que personne n'a choisie dans le fichier. Ce choix se renverse en
  une ligne si Maxime préfère le comportement de l'écran ; la catégorie du fichier est résolue par une requête
  propre (le résolveur existant a sa recherche privée et part d'un `Produit`).
Le docblock de `ProductRowImporter` porte cette justification, comme celui de `CustomerRowImporter`.

**P-3 — Avertissements : on attend la fusion de #383, on ne la reprend pas.** La PR #383
(`feature/cq0-porteur-droit-acces`, 14 commits CQ-0 sans rapport avec les produits, ouverte, **en brouillon** le
02/12/2026) ajoute `RowWarningsInterface`, `ImportBatch.warnings` (migrations `Version20261129090000` et
`…091000`) et l'affichage dans `Imports.jsx`. Construire *sur* sa branche importerait 48 fichiers et une revue qui
n'est pas la nôtre ; dupliquer le minimum créerait deux colonnes `warnings` en conflit. Donc :
- **Ordre de fusion : #383 d'abord, puis la PR de ce lot.** (À demander à Maxime : passer #383 « prête ».)
- Les étapes 1 à 6 ne touchent aucun fichier de #383 : elles se codent dès maintenant.
- **Étape 0 = porte** : les étapes 7 à 10 (qui modifient `ImportBatch.php`, les trois processors, `Imports.jsx`,
  tous modifiés par #383) ne démarrent qu'après la fusion de #383, `git fetch origin && git merge origin/main`.
- Nos migrations portent un horodatage **postérieur** à `Version20261129091000` (le développeur vérifie le plus
  récent de `main` au moment d'écrire).
- Si #383 est encore en brouillon quand les étapes 1-6 sont finies : le dire à Maxime (pas de duplication de secours).
- Note de contrat : #383 change le message du 409 d'annulation (sans détail, pour ne pas citer un autre
  établissement). Celui des produits doit rester aussi neutre (pas de nom de produit d'un autre site).

**P-4 — Références à contrôler pour `isReferenced` (G-7).** `ReverseReferenceChecker` voit les `ManyToOne`/`OneToOne`
Doctrine vers `Produit` (vérifié : GrilleTarifaire, ComplementaryProduct×2, ProductPhoto, ConversionType, ArticleStock,
GroupBookingItem, GroupProductLine, LignePanierEnLigne, AllocationQuotaOTA, Exposition, Audioguide, OptionProduit,
Activite.produitTarifReference). Il **ne voit pas** les colonnes suivantes (recherche exhaustive dans `app/src`,
colonnes nues ou JSON, relevées entité par entité) :

| Colonne (entité:ligne) | Forme |
|---|---|
| `Vente\Entity\LigneVente.produit` (:35) | Uuid |
| `Acces\Entity\DroitAcces.produitRef` (:54) | Uuid |
| `Acces\Entity\ProductAccessZone.productRef` (:103) | Uuid |
| `Compta\Entity\EtalementPca.produit` (:51) | Uuid |
| `Reporting\Entity\Mesure.produit` (:70) | Uuid |
| `Padel\Entity\ParametragePadel.produitTerrainRef` (:49) | Uuid |
| `Patinoire\Entity\ParcPatins.produitLocationRef` (:66) | Uuid |
| `Kiosk\Entity\Kiosk.productIds` (:116) | liste JSON d'Uuid |
| `Acces\Entity\SousReseau.droitsEligiblesRef` (:61) | liste JSON d'Uuid |
| `Patinoire\Entity\SaisonEphemere.catalogueAssocie` (:88) | liste JSON d'Uuid |
| `Caisse\Entity\PointDeVente.favoris` (:128) | liste JSON d'Uuid |

(`Reservation` ne porte pas de produit nu : seulement `Activite.produitTarifReference`, association vue par Doctrine.
`PriceQuote` et `LigneVenteProjectionDto` sont des DTO, non persistés.) Un service `ProductReferenceChecker`
(étape 3) porte cette liste **en tant que couples classe/champ** ; table et colonne sont lues dans les métadonnées
Doctrine (pas de nom de table écrit à la main), les Uuid par `WHERE col = :id`, les listes JSON par
`LIKE :needle` (l'Uuid au format RFC 4122 entre guillemets, paramètre lié). Un **test-témoin** parcourt toutes les
métadonnées et échoue si une colonne `Uuid` ou JSON nommée `produit|product|favoris|catalogue…` n'est ni dans la liste
ni dans une liste d'exclusions commentée : la prochaine colonne nue ajoutée par un autre module casse un test au
lieu de passer en silence. Le test vérifie aussi un témoin positif par colonne (une ligne qui désigne le produit →
`true`), pas seulement `false` partout.

**P-5 — `offre.creer` (G-8) : capacité facultative du `RowImporter`, contrôlée par les processors.** Nouvelle
interface `App\Import\Port\RowPermissionsInterface { public function requiredPermissions(): array; }` (liste de codes
`PERM`). Les trois processors (`Validate`, `Apply`, `Revert`) font, pour un importer qui l'implémente,
`isGranted('PERM', $code)` et lèvent `AccessDeniedException` (même 403 que l'expression de sécurité d'API Platform
sur `import.create/apply/revert`, `ImportBatch.php:61-82`). Raisons : le droit se dit au même endroit que le type
(pas de `match` sur le type dans les processors, qui resteraient à modifier à chaque type), et il est vérifié
**avant** toute écriture. Dans `Validate` : avant le décodage et avant le `persist` du lot (aucun lot créé).
Dans `Apply`/`Revert` : après le contrôle de périmètre D8 (404 si hors périmètre) et avant les 409 de statut.
Un test compare le code et le corps de la réponse à ceux d'un droit d'import manquant. (Récupérer `Security` : même
idiome que `Vente\State\CreerVenteProcessor`, déjà utilisé ailleurs, donc pas de fiche.)

**P-6 — Format de `validiteJours` (UNVERIFIED de la spec, levé).** `CarteMultiEntrees.validiteDuree` est un
`\DateInterval` en colonne `dateinterval` ; DBAL 4.4 le stocke en `%RP%YY%MM%DDT%HH%IM%SS`
(`vendor/doctrine/dbal/src/Types/DateIntervalType.php:20`, lu dans le vendor) et `CardExpiryCalculator` fait
`$maintenant->add($duree)`. `validiteJours = n` → `new \DateInterval('P'.$n.'D')` (le test d'Offre utilise `'P1Y'`,
même type). Confirmé en fiche (§6). `dateButoir` et `rechargeValidityMode` ne sont pas dans le fichier : défauts de l'entité.

**P-7 — Rapport par ligne (G-5, G-9) : une colonne `import_batch.report` (JSON, nullable).** G-5 exige « le code
final pour chaque ligne » *après application*, et le parcours dit « le lot affiche le nombre de produits créés/mis à
jour ». Aucun champ du lot ne le porte (`ImportBatch` : `errors`, et `warnings` avec #383). On ajoute
`report: array<int,string>` (ligne → message, clé 0 = résumé « 3 produits créés, 1 mis à jour, 1 ignoré »), posé par
`ProductRowImporter::apply()` sur le `ImportBatch` qu'il reçoit, dans la transaction ; groupe de lecture
`import_batch:read`. **Écart avec la spec** : celle-ci ne décrit que la migration de `off_produit.import_batch_ref` ;
cette seconde colonne en découle (G-5) et est signalée ici pour CP-2. Pas de nouvelle interface : seul l'importer
produits l'utilise (principe 7, pas de généralisation avant besoin).

**P-8 — Modèle de ligne.**
- Clés de colonnes : le parseur les met en minuscules sans espaces (`CsvImportParser.php:49`) : `externalref`,
  `categoriecomptable`, `entreespayees`… ; l'importer lit ces clés comme `CustomerRowImporter`.
- `libelle` → `['fr' => …]` ; `description` → `['fr' => …]` (seul le français est repris, hors périmètre spec).
- `canaux` ⊂ {`guichet`, `en_ligne`, `borne`} (valeurs de `Canal`, RG-M1-09), séparés par `|`, doublons écartés.
  Vide → liste vide (la publication l'exigera).
- Carte : créée seulement si le type a la facette `carnet` **et** une colonne de carte est renseignée. Si `entreesPayees`
  est donné sans `entreesCreditees`, créditées = payées ; `entreesCreditees` sans payées, ou `validiteJours` seul →
  erreur (sinon les défauts 1/1 de l'entité s'appliqueraient en silence) ; créditées < payées → erreur
  (même règle que `CarteCoherenteValidator`).
- Formule : créée seulement si le type a la facette `formule` et `periodicite` ∈ {`mensuel`, `annuel`} (`personnalise`
  refusé : il exige des champs hors fichier). Les autres champs de `Formule` gardent leurs défauts.
- Un type connu mais sans la facette demandée + colonne remplie → erreur nommant la ligne et la colonne (G-2).
- Type inconnu → erreur qui liste les codes de type **existants** (`off_type_produit` : seul `prestation` est semé
  par migration, `Version20260904232000` ; `entree_unitaire`, `abonnement`, `carte` viennent des fixtures
  `OffreFixtures.php:38-41` — UNVERIFIED de la spec levé *côté code* : la résolution se fait par code en base, jamais
  par liste figée ; **à mesurer par le développeur sur la préprod** : `SELECT code FROM off_type_produit`, pour dire
  à Maxime lesquels existent réellement avant la CAMVS).
- Catégorie comptable : libellé exact (axe `comptable`), parmi `portee = socle` OU `etablissement = lot`
  (`DefaultCategoryResolver::trouver`, l. 156-173 pour le patron ; comparaison Uuid un à un, D58, jamais `IN`).
  **Deux correspondances** (socle et locale de même libellé) → erreur « ambiguë » plutôt que choisir au hasard.
  La catégorie d'un autre établissement n'est jamais retenue.
- Code : un `code` donné est refusé s'il existe **n'importe où** (`findOneBy(['code'=>…])`, l'index unique est
  global) → message unique « code indisponible » (jamais le groupe, l'établissement, ni le libellé du possesseur).
  **UNVERIFIED de la spec (message actuel de l'écran) : aucun message d'Offre sur le code** (pas de `UniqueEntity` sur
  `Produit`, seule la contrainte SQL `uniq_produit_code`) ; on n'en reprend donc aucun, le nôtre est neutre par
  construction. Au rejeu d'une référence connue, `code` et `type` du fichier sont **ignorés** (G-6 : ni le type ni le
  code ne changent) ; il n'y a donc pas de contrôle de code sur ces lignes.
- Référence connue (`ImportedEntityRef`, clé `(établissement, products, externalRef)`, D100) : produit brouillon →
  mise à jour ; publié/archivé → ignoré (avertissement, étape 8) ; produit introuvable derrière la référence (supprimé
  à la main) → création, la référence est supprimée puis recréée ; produit qui n'est plus rattaché **exactement** à
  l'établissement du lot → ignoré avec avertissement (échec fermé, cloisonnement).
- Annulation : `revert()` ne supprime que les produits `importBatchRef = lot` **et** encore brouillon **et**
  rattachés au seul établissement du lot ; sinon `isReferenced()` répond `true` (409). Carte et formule partent par
  `cascade remove`/`orphanRemoval` déjà déclarés (`Produit.php:262,268`) ; les références `ImportedEntityRef`
  sont supprimées comme pour les clients. Les mises à jour d'un rejeu ne sont pas défaites.

## 3. Étapes

Chaque étape : un objectif, ses fichiers, son « fait », reste sous ~400 lignes de code, et laisse build + garde-fous
+ tests verts. Identifiants anglais (D5) ; requêtes paramétrées ; migrations à la main. `app/config/reference.php` :
`git checkout --` avant chaque commit.

### Étape 0 — Porte : #383 fusionnée (aucun code)
- **Couvre :** précondition de G-6, G-9.
- **Fait quand :** `gh api repos/Mdesb/fluvia/pulls/383` donne `merged: true`, `git merge origin/main` passe, et
  `RowWarningsInterface` existe dans l'arbre. Les étapes 1 à 6 n'attendent pas cette porte ; 7 à 10 si.

### Étape 1 — Colonne `off_produit.import_batch_ref` (migration à la main)
- **Couvre :** G-4, G-7 (support). **Fichiers :** `app/src/Offre/Entity/Produit.php` (`?Uuid $importBatchRef`, nu,
  nullable, **hors** de tout groupe de sérialisation ; D2), `app/migrations/Version<horodatage>.php`.
- **Méthode :** (1) ajouter la propriété, (2) `doctrine:schema:update --dump-sql` via `./infra/test-stack.sh run <jeton> …`
  AVANT d'écrire, (3) écrire à la main `ALTER TABLE off_produit ADD import_batch_ref BINARY(16) DEFAULT NULL` +
  `INDEX idx_produit_import_batch_ref (import_batch_ref)` et le `down()`, (4) rejouer `--dump-sql` : **vide de ce lot**
  (aucune dérive).
- **Fait quand :** migration up/down passe sur la pile de test ; `doctrine:schema:validate` sans nouvelle dérive ;
  suites Offre existantes vertes ; `./bin/garde-fous.sh` vert (le garde-fou de cloisonnement peut demander une ligne de
  base : la poser seulement si `Produit` y est déjà déclaré comme réf. M2M).
- **Tests :** un test d'intégration persiste un `Produit` avec et sans `importBatchRef` ; `GET /produits/{id}` ne le
  rend pas.

### Étape 2 — Projection du libellé de recherche partagée
- **Couvre :** G-4. **Fichiers :** `app/src/Offre/Service/LibelleRechercheProjector.php` (nouveau, pur, reprend
  `projeterLibelle` à l'identique : valeurs jointes par espace, 512 caractères), `app/src/Offre/State/ProduitProcessor.php`
  (délègue ; comportement inchangé).
- **Fait quand :** les tests Offre existants passent sans modification ; test unitaire sur le projecteur (plusieurs
  langues, vide → `null`, > 512 caractères).

### Étape 3 — `ProductReferenceChecker` (références nues)
- **Couvre :** G-7. **Fichiers :** `app/src/Import/Service/ProductReferenceChecker.php`, tests. Liste = tableau P-4.
- **Fait quand :** `isReferenced(Uuid): bool` rend `true` pour **chacune des 11 colonnes** (un test par colonne, avec
  une ligne qui désigne le produit) et `false` pour un produit neuf ; le test-témoin de complétude (P-4) est vert ;
  requêtes uniquement paramétrées.
- **Tests :** `app/tests/Import/Api/ProductReferenceCheckerTest.php` (intégration, base de test). Les entités à
  remplir à la main (LigneVente, DroitAcces…) demandent des fixtures minimales : si l'une est trop lourde, on insère
  par DBAL dans le test (pas dans le code).

### Étape 4 — Lecture et contrôle syntaxique d'une ligne
- **Couvre :** G-2. **Fichiers :** `app/src/Import/Service/ProductRowReader.php` (pur : `ParsedImportRow` → valeurs
  typées ou message d'erreur), `app/tests/Import/Unit/ProductRowReaderTest.php`.
- **Contrôles :** `externalref`, `libelle`, `type` non vides ; `canaux` dans la liste ; entiers strictement positifs
  (`entreespayees`, `entreescreditees`, `validitejours` : `ctype_digit`, pas de `1.5`, pas de `0`, pas de signe) ;
  `periodicite` dans {mensuel, annuel} ; règles de carte du P-8 ; messages du type « ligne 7 : … ».
- **Fait quand :** le test couvre chaque erreur du G-2 (valeur hors liste, nombre non entier, non positif, créditées <
  payées, une colonne sans les autres), et un fichier sain.

### Étape 5 — `ProductImportLookup` (lectures de référence, sans écriture)
- **Couvre :** G-3, G-5, G-6. **Fichiers :** `app/src/Import/Service/ProductImportLookup.php`, tests.
- **Rôle :** `findType(code)`, `findAccountingCategory(libelle, Etablissement)` (trois issues : trouvée / introuvable /
  ambiguë), `isCodeTaken(code)`, `findKnownProduct(Etablissement, externalRef)` (référence + produit ou `null`).
- **Fait quand :** test à **deux établissements de deux groupes** : une catégorie locale de l'autre établissement
  portant le même libellé n'est pas retenue ; socle + local de même libellé → ambiguë ; code pris par un produit d'un
  autre groupe → `true` ; référence d'un autre établissement → inconnue.

### Étape 6 — `ProductRowImporter` + `ImportType::Products`
- **Couvre :** G-1, G-2, G-3, G-4, G-5, G-6 (mise à jour), G-7. **Fichiers :**
  `app/src/Import/Enum/ImportType.php` (cas `Products`, docblock mis à jour),
  `app/src/Import/Service/ProductRowImporter.php`.
- **Contenu :** `validate()` pur (unicité de `externalRef` et de `code` dans le fichier, puis Reader, type, facettes,
  catégorie, code, via Lookup) ; `apply()` (création en `Brouillon`, rattachement à l'établissement du lot,
  `LibelleRechercheProjector`, code généré ou fourni, catégorie, carte, formule, `importBatchRef`, `ImportedEntityRef` ;
  mise à jour d'un brouillon connu sans toucher type, code ni `importBatchRef`) ; `countCreated()` ; `isReferenced()`
  (statut ≠ brouillon, rattachement ≠ seul établissement du lot, `ReverseReferenceChecker`, `ProductReferenceChecker`) ;
  `revert()` (P-8). Aucune colonne « établissement » n'est lue (D41).
- **Si le fichier dépasse ~400 lignes :** sortir la construction de la carte/formule dans un `ProductAssembler` (même étape).
- **Fait quand :** les tests ci-dessous (colonne « 6 ») passent ; `RowImporterRegistry` résout `products` (test de
  registre existant étendu).

### Étape 7 — Droits `offre.creer` (après porte 0)
- **Couvre :** G-8. **Fichiers :** `app/src/Import/Port/RowPermissionsInterface.php`, `ValidateImportBatchProcessor.php`,
  `ApplyImportBatchProcessor.php`, `RevertImportBatchProcessor.php` (+ `Security` injecté dans les deux derniers),
  `ProductRowImporter` l'implémente (`['offre.creer']`).
- **Fait quand :** voir tests « 7 » ; les tests existants des trois autres types sont inchangés et verts.

### Étape 8 — Avertissements du rejeu (après porte 0)
- **Couvre :** G-6, G-9. **Fichiers :** `ProductRowImporter` implémente `RowWarningsInterface` (de #383) : produit
  publié ou archivé → « ligne N : produit déjà publié (ou archivé), ligne ignorée » ; produit hors établissement
  (P-8) ; **même message** qu'il y ait ou non un produit ailleurs. `apply()` saute ces lignes (même condition que le
  calcul des avertissements, une seule méthode privée pour les deux).
- **Fait quand :** tests « 8 » verts ; un avertissement ne change jamais le statut du lot.

### Étape 9 — Rapport après application (après porte 0)
- **Couvre :** G-5, G-9. **Fichiers :** `app/src/Import/Entity/ImportBatch.php` (`?array $report`, getter/setter,
  groupe `import_batch:read`), `app/migrations/Version<horodatage>.php` (`ALTER TABLE import_batch ADD report JSON DEFAULT NULL`
  — type exact lu dans `--dump-sql` ; horodatage postérieur à la migration de l'étape 1), `ProductRowImporter::apply()`
  pose le rapport (P-7).
- **Méthode :** `--dump-sql` avant d'écrire, absence de dérive après (comme étape 1).
- **Fait quand :** après application d'un CSV de 4 lignes, `GET /imports/{id}` rend le code final de chaque ligne
  (généré ou fourni) et le résumé (clé 0) ; un lot `customers` rend `report: null`.

### Étape 10 — Écran (après porte 0)
- **Couvre :** G-9. **Fichiers :** `frontend/src/api/importTypes.js` (nouveau, pur : `TYPES`, `COLONNES`, extraits de
  `Imports.jsx` l. 29-42, plus l'entrée `products`), `frontend/src/api/importTypes.test.js`, `frontend/src/pages/Imports.jsx`
  (importe le module ; après « Appliquer », ouvre le rapport ; rend `report` avec `formatImportWarnings` de #383, qui
  trie `ligne → message` et rend en nœud texte, jamais en HTML).
- **Texte d'aide :** « Produits : arrivent en brouillon, sans prix. Complétez tarifs et zones d'accès à l'écran du
  produit avant de publier. Droits requis : import et création d'offres. »
- **Test :** le dépôt teste le front avec `node --test` (`frontend/src/api/csv.test.js`), **pas vitest** ni
  testing-library : le test porte donc sur le module pur (`products` présent dans `TYPES`, chaque colonne obligatoire
  et facultative de G-2 dans `COLONNES.products`, ordre stable ; rendu du rapport via `formatImportWarnings`).
  Le rendu JSX lui-même reste vérifié par `npm run build` + `npm run lint` + relecture ; pas de nouvelle dépendance de test.
- **Fait quand :** `cd frontend && node --test src/api/importTypes.test.js` et `npm run build` verts.

### Étape 11 — Clôture
- **Couvre :** traçabilité, G-1..G-9. **Fichiers :** `COORDINATION/DECISIONS.md` (entrée : écriture directe vers
  Offre justifiée par D2, jamais de publication, `offre.creer` en capacité facultative), `SPEC-REPRISE-INITIALE.md` §4
  (marquer `products` fait), `bin/decisions.ligne-de-base.json` si le garde-fou l'exige.
- **Fait quand :** `./bin/garde-fous.sh` vert ; suite PHP **complète** lancée à la main
  (`./infra/test-stack.sh up <jeton>` puis `run <jeton>`, dans le worktree) ; mesure préprod des codes de type
  (P-8) notée dans le résumé CP-3 ; `/verifier-specs` puis `/point-projet`.

## 4. Tests (par étape ; fichiers dans `app/tests/Import/` ; base `ImportApiTestCase`)

| Étape | Test | Valide |
|---|---|---|
| 1 | persistance avec/sans `importBatchRef` ; absent du JSON du produit | G-4 |
| 2 | `LibelleRechercheProjector` + tests Offre existants | G-4 |
| 3 | une ligne par colonne nue (11) → `true` ; produit neuf → `false` ; test-témoin de complétude | G-7 |
| 4 | `ProductRowReaderTest` : chaque erreur G-2 | G-2 |
| 5 | `ProductImportLookupTest` : deux établissements, deux groupes | G-3, G-5, cloisonnement |
| 6 | `ProductImportTest` (API) : CSV de 4 lignes (entrée, abonnement mensuel, carte 10/11/365 j, prestation) → 4 brouillons, 1 carte, 1 formule `mensuel`, `validiteDuree` = 365 jours ; refus total si une ligne est invalide, **rien écrit** ; type inconnu / périodicité hors liste / `entreesPayees` sur une entrée → chaque ligne nommée ; colonne « établissement » du fichier ignorée (D41) ; produit rattaché au seul établissement du lot, invisible depuis l'autre (établissement du même groupe **et** établissement d'un autre groupe) ; aucun `Publie` ; catégorie introuvable → refus ; catégorie locale d'un autre établissement → refus ; code pris par un autre groupe → « code indisponible » sans nom de groupe ; deux lignes de même code / même `externalRef` → refus ; code vide → code généré, deux lots de 200 lignes sans collision | G-1..G-5 |
| 6 | `ProductRevertTest` : annulation **refusée (409)** pour chacun : vente (`LigneVente`), droit d'accès repris (`DroitAcces`), zone d'accès, tarif (`GrilleTarifaire`), panier, produit publié depuis, rattaché à un 2ᵉ établissement, + chaque colonne nue de P-4 ; annulation sans usage → produits, carte, formule, `ImportedEntityRef` et lignes de jointure disparaissent ; un produit d'un autre lot est intact ; 409 sans nom de produit | G-7 |
| 6 | `ProductReplayTest` : rejeu → brouillons mis à jour, type et code inchangés, 0 doublon ; idempotence stricte (même fichier deux fois = même catalogue) ; annuler le lot d'origine après un rejeu ne défait pas les mises à jour | G-6 |
| 7 | `ProductImportPermissionsTest` : (import.* sans `offre.creer`) → 403 à la validation (aucun lot créé), à l'application, à l'annulation, même code et même corps qu'un droit d'import manquant ; (`offre.creer` sans droit d'import) → 403 ; `offre.creer` accordé sur un **autre** établissement seulement → 403 ; les types `customers`/`subscribers`/`card_credits` ne demandent pas `offre.creer` | G-8 |
| 8 | rejeu après publication d'un produit → ce produit inchangé + avertissement nommant la ligne, lot toujours `validated`/`applied` ; recalcul à l'application ; message identique avec et sans produit homonyme ailleurs | G-6, G-9 |
| 9 | rapport : code final par ligne, résumé, clé 0 ; `report` nul pour les autres types | G-5, G-9 |
| 10 | `node --test` sur `importTypes.js` + rapport | G-9 |
| 11 | garde-fous + suite PHP complète | tous |

## 5. Couverture

| Goal | Étapes |
|---|---|
| G-1 | 6 (+ 0 pour l'ordre) |
| G-2 | 4, 6, 10 |
| G-3 | 5, 6 |
| G-4 | 1, 2, 6 |
| G-5 | 5, 6, 9 |
| G-6 | 5, 6, 8 |
| G-7 | 1, 3, 6 |
| G-8 | 7 |
| G-9 | 8, 9, 10 |

Toutes les étapes citent au moins un G-N ; aucune ne couvre un objectif absent de la spec. L'étape 11 vérifie les
neuf. Le **rapport** (P-7, colonne `import_batch.report`) est le seul ajout de modèle non nommé par la spec.

## 6. Fiches à produire (`docs/references/`)

Lues d'abord : `doctrine-orm-3.6`, `doctrine-dbal-4.4`, `doctrine-migrations-3.9`, `mariadb-11.4`, `symfony-uid-7.4`,
`phpunit-13.3`, `react-18.3`, `node-20` (couvre `node:test`, utilisé à l'étape 10). Versions lues dans le verrou :
doctrine/orm 3.6.8, doctrine/dbal 4.4.4, doctrine-bundle 3.3.1.

À demander à `documentaliste` (un lancement, doc officielle seulement) :
1. **doctrine/dbal 4.4.4** : fiche à compléter — type `dateinterval` : format de stockage écrit et relu, et validité de
   `new \DateInterval('P365D')` (P-6, déjà lu dans `DateIntervalType.php` du vendor ; la fiche actuelle est muette).
2. **doctrine/orm 3.6.8** : fiche à compléter — `ClassMetadata::getTableName()`, `getColumnName()` et
   `getFieldMapping()` (signatures et valeur rendue pour un champ `uuid` et un champ JSON), utilisés par
   `ProductReferenceChecker` pour ne pas écrire de nom de table à la main.
3. **doctrine/doctrine-bundle 3.3.1 (+ ORM 3.6)** : la commande `doctrine:schema:update --dump-sql` (existence, options,
   code de sortie) exigée par CLAUDE.md avant chaque migration ; la fiche ORM n'en parle pas.

Aucune fiche pour : `Security::isGranted('PERM', …)` et `AccessDeniedException` (déjà utilisés ailleurs :
`Vente\State\CreerVenteProcessor`, `AjoutLigneProcessor` ; voie « recopie »), API Platform (aucune ressource ni
opération ajoutée), React (le JSX ne change que par données et un appel à une fonction existante).
Si une fiche contredit P-5, P-6 ou P-4, la corriger avant CP-2.

**Arbitrage de la session (02/12/2026).** Le `documentaliste` n'est pas chargé dans cette session cloud. Les trois
API sont déjà utilisées dans le code, donc on les recopie sans fiche :
- colonnes `dateinterval` : `CarteMultiEntrees` ;
- `ClassMetadata::getColumnName()` : `Reporting/Service/SalesLinesReport.php` ;
- `--dump-sql` : rituel des migrations précédentes.

Les trois fiches restent à compléter au prochain lancement du `documentaliste`.

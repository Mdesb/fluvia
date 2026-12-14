# Plan — retrait-project-lodging-dining

**Spec :** `features/retrait-project-lodging-dining/specs/spec-retrait-project-lodging-dining.md` (CP-1, Maxime, 14/12/2026)
**Faits :** `features/retrait-project-lodging-dining/refs/faits-existant.md` (cité « faits §x »)
**Branche :** `feature/retrait-project-lodging-dining` · **Statut :** prêt pour CP-2 (porte automatique)
**Zone sensible :** base, permissions, facturation. `relecteur` + `security-reviewer` + `architecte-donnees` en mode adversarial avant le commit des étapes 1, 2 et 4.

## 0. En clair (pour le responsable produit)

On retire trois modules que personne ne vendra : Projets, Hébergement (Lodging), Restauration (Dining). Le travail se fait en huit étapes :

1. On écrit la migration qui nettoie la base (données puis tables) ; elle est la plus risquée, elle passe en premier.
2. On la teste sur des lignes réelles de chaque sorte.
3. On retire Projets (serveur et écran ensemble, sinon un garde-fou de la CI crie).
4. On retire Hébergement et Restauration (code, capacités, activités) ; Séjours (camping) reste, activable à la main.
5. On prouve de bout en bout que la facturation et le provisionnement ne cassent pas.
6. On balaie les mentions restantes.
7. On met à jour les documents et on consigne la décision.
8. Vérification finale (suite PHP, garde-fous, build, absence de dérive de schéma).

Rien n'est déployé avant la fin : la PR est fusionnée en une fois (squash), le déploiement migre **avant** de servir le nouveau code (voir D-1).

## 1. Décisions techniques

Chaque décision cite le code lu (pas de mémoire).

**D-1 — Ordre migration / code servi (lu : `infra/deploy-preprod.sh`).**
- Le script est en `set -euo pipefail` (l.8). Séquence : `composer install --no-dev` (l.~70) → `doctrine:migrations:migrate` (l.~85) → … → `cache:clear` (l.~234) → `restart php` (l.~281). L'opcache tourne en `validate_timestamps=0` (commentaire l.~252) : **FPM sert l'ancien code jusqu'au `restart php`, donc APRÈS la migration**.
- Conséquence 1, ancien code après la purge (fenêtre de quelques minutes, entre `migrate` et `restart`) : les routes de Project répondent en erreur SQL (tables absentes) ; Lodging et Dining n'ont aucune route (faits §1.1) ; les anciens enums ne trouvent plus de ligne à hydrater. Dégradation bornée à l'écran Projets, pendant la fenêtre. Acceptée.
- Conséquence 2, nouveau code avant la purge : **n'arrive pas** si la migration réussit. Si elle échoue, `set -e` arrête le script avant `restart` : l'ancien code continue de servir, sur une base éventuellement à moitié nettoyée (le DDL MariaDB n'est pas transactionnel, `docs/references/doctrine-migrations-3.9.md:52`). D'où D-2 (idempotence).
- UNVERIFIED (non bloquant, à lever à l'étape 8) : le `migrate` s'exécute avec le nouveau code sur disque mais l'ancien cache de conteneur prod (le `cache:clear` vient après). C'est le cas de tout déploiement qui supprime une classe ; la migration n'importe aucune classe de l'application (SQL + DBAL seulement), ce qui borne le risque.

**D-2 — Une seule migration, DML d'abord, DDL à la fin, idempotente.**
- Une seule migration `Version20261214100000` (à renommer au besoin pour être strictement postérieure à la dernière sur `main` après `git fetch` : la dernière lue ici est `Version20261129091000`). Deux migrations n'apportent rien : elles partent dans le même déploiement et ne sont jamais séparables (la purge sans le DROP laisse des tables orphelines, le DROP sans la purge est inoffensif mais incohérent).
- Ordre dans `up()` : (1) `DELETE` des lignes de données, (2) permissions, (3) réécriture du JSON des plans, (4) `DROP TABLE IF EXISTS` des quatre tables. Si une instruction échoue, tout ce qui précède est rejouable (`DELETE` sans effet sur zéro ligne ; `DROP TABLE IF EXISTS`), donc `migrate` relancé après correction termine le travail.
- Pas de `isTransactional()` redéfini : aucune migration du dépôt ne le fait (grep `isTransactional` : zéro), y compris celles qui contiennent des `DROP TABLE` (ex. `Version20260814160922`).
- Marqueur `@drop-voulu : <raison>` dans le docblock de la classe (`bin/garde-fou-drop-migrations.php`, `MOTIF_ANNOTATION`, l.~65). Lu : **une migration annotée est sautée en entier** (`continue` dans `dropsDansUp`), elle n'entre donc ni dans les `entrees` ni dans le plafond. **Aucun regel de `bin/drop-migrations.ligne-de-base.json`** (plafond 10 inchangé). Vérification : `php bin/garde-fou-drop-migrations.php` vert, sans `--nettoyer`.
- Toute valeur passe en paramètre (`addSql($sql, [$params])`), jamais de concaténation. Codes retirés en constantes de la classe : `project`, `lodging`, `dining` (capacités) ; `lodging`, `dining` (activités) ; modules de permission `lodging`, `dining`.

**D-3 — Purge du JSON `subscription_plan.included_capabilities` : réécriture en PHP, un `UPDATE` paramétré par plan touché (pas `JSON_REMOVE`).**
- `JSON_SEARCH` + `JSON_REMOVE` retire un élément à la fois (le chemin change après chaque retrait) et ignore les doublons ; `Plan::setIncludedCapabilities` fait `array_unique` (`Plan.php:120`) mais rien n'interdit un doublon écrit autrement. La réécriture évite les deux pièges et se teste par égalité exacte.
- Forme : dans `up()`, `$this->connection->fetchAllAssociative('SELECT id, included_capabilities FROM subscription_plan')`, filtre PHP (`array_values(array_diff(...))`, ordre des codes restants conservé), puis `addSql('UPDATE subscription_plan SET included_capabilities = ? WHERE id = ?', [json_encode($reste), $id])` pour les seuls plans modifiés. Précédent de lecture en `up()` : cinq migrations lisent la connexion (grep `fetchAllAssociative|connection->` : `Version20260815025500`, `…0816112500`, `…0816210533`, `…0818080750`, `…0826170000`) ; UNVERIFIED : je n'ai pas relu leur forme, l'implémenteur recopie la plus proche. Limite connue et acceptée : `--dry-run` lit la base réelle pour préparer les `UPDATE`.
- Un plan dont la liste devient vide garde `[]` (la colonne est `NOT NULL`, `Version20260820120931`).

**D-4 — `down()` : irréversible, avec message.** Convention du dépôt lue : `Version20260901030000.php:~80` (`throwIrreversibleMigrationException` avec un message qui dit pourquoi) et `Version20261003235655.php:80`. Message : les données supprimées sans archive (décision de Maxime du 14/12/2026) ne se reconstruisent pas ; restaurer la sauvegarde. Aucune autre migration n'est modifiée (immuables, garde `garde-fou-migrations-immuables.sh`).

**D-5 — Stay sans activité (G-3).**
- `ActivityCapabilities::of()` perd les branches `Lodging` et `Dining` (`ActivityCapabilities.php:87-93`) ; le `match` reste sans branche par défaut (règle du docblock).
- `coverageOf()` : `Stay` passe de `ByActivity` à `OwnRule` (« règle propre, jamais suggérée », même régime que `Caution`, `Marketing`). `Lodging`, `Dining` sortent de la liste `ByActivity`, `Project` de la liste `OwnRule` (l.123-125, 145).
- `testLUnionDesActivitesEstExactementLeRegimeParActivite` reste rouge/vert selon la cohérence : `Stay` n'est plus ni dans l'union de `of()` ni dans `ByActivity`, donc le test passe **sans l'affaiblir**.
- Stay reste activable : `Fonctionnalites::definir('stay', …)` accepte tout `CapaciteCode` (faits §3.3) et Stay garde son cas enum. Il reste non vendable : `peutServir()` le garde dans la liste `false` (`CatalogueCapacites.php:93-101`, décision du 16/09/2026 citée dans le commentaire) ; seuls `Lodging` et `Dining` en sortent. Aucune autre dépendance : `StayModule::dependencies() = []` (faits §7).

**D-6 — `ModuleGuardCoverageTest` : seuils inchangés.** Mesure statique (pas d'exécution possible : le worktree n'a pas de `vendor/`) : comptage des attributs d'opération (`Get`, `GetCollection`, `Post`, `Put`, `Patch`, `Delete`) dans `app/src/<Module>` : Compta 84, Stock 63, Finance 62, Musee 57, Padel 56, Boutique 51, Patinoire 34, Marketing 27, Caution 8, Stay 7, et d'autres, soit largement plus de 400 opérations de modules masqués contre un seuil de 200 (`ModuleGuardCoverageTest.php:140`) ; Project en pèse 10. Le seuil `>= 7` modules à collection (l.99) ne dépend pas de Project (Musee, Padel, Patinoire, Boutique, Compta, Stock, Finance…). **On ne touche pas aux seuils.** Seule la liste `['caution','project','marketing']` (l.78) perd `project`. Mesure réelle exigée à l'étape 3 (la suite lancée dans la pile de test) : si le test échoue sur le seuil, c'est un fait nouveau, on l'écrit au journal et on revient au plan.

**D-7 — Un garde-fou ne se « désactive » jamais : on regèle par la commande du garde-fou, qui refuse de relever** (liste en §3, étapes 3 et 4).

**D-8 — Numéro de décision.** D134 à D139 sont pris sur des branches ouvertes ; le dernier présent sur `main` est D138 (`COORDINATION/DECISIONS.md:4019`). Au commit de l'étape 7 : `git fetch origin`, puis lister `^## D[0-9]+` sur `origin/main` **et** sur les branches ouvertes (`git branch -r`, `git grep -h '^## D[0-9]' origin/<branche> -- COORDINATION/DECISIONS.md`), prendre le premier numéro libre au-dessus du plus haut (D140 au moins), l'écrire dans la décision et dans le message de commit, puis `php bin/garde-fou-numeros-de-decision.php --figer`. Si une autre branche fusionne un D140 avant la nôtre, `merge origin/main`, renuméroter ici, refiger (la ligne de base ne se fige que sur un fichier sans doublon).

**D-9 — Un seul code de retrait par module et par étape.** Un manifeste et son cas `CapaciteCode` partent dans la même étape (garde-fou n°40/41 `garde-fou-capacites-de-module.php` : vérifie les deux sens) ; Project et son écran partent ensemble (garde-fou d'écart : un appel front vers une route disparue échoue, et la sortie des 10 routes sans celle de leurs appels, ou l'inverse, fait bouger les « inatteignables » contre le plafond 521 : `frontend/scripts/garde-fou-ecart.mjs:46-52,125`).

**D-10 — Le test de migration crée lui-même les quatre tables.** Les classes de base du harnais bâtissent le schéma depuis le mapping (`app/tests/SchemaDuHarnais.php`, `DdlHorsMapping.php`) : après l'étape 3/4, les tables `project_*`/`dining_*` n'existent plus dans le harnais. Le test (étape 2) pose donc leur DDL à la main (copiée de `Version20260827150000` et `Version20260901023900`) et les supprime en `tearDown` (le harnais demande qu'un test qui change la structure le déclare, `SchemaDuHarnais.php`). Les assertions de l'étape 2 passent par SQL brut, jamais par l'ORM : le test reste valable avant et après le retrait des enums.

## 2. Étapes

Légende taille : « + » code ajouté, « − » suppression pure. Seuil de justification : 400 lignes de code ajoutées (CLAUDE.md).

### Étape 1 — Migration de purge et de DROP — G-5

- **Fichier créé :** `app/migrations/Version20261214100000.php` (nommage anglais pour les identifiants, docblock en français comme les voisines).
- **Contenu (`up()`, dans cet ordre, tout paramétré) :**
  1. `DELETE FROM fonctionnalite_etablissement WHERE capacite_code IN (?, ?, ?)` (`project`, `lodging`, `dining`) ;
  2. `DELETE FROM subscription_plan_option WHERE capability IN (?, ?, ?)` ;
  3. `DELETE FROM subscription_item WHERE capability IN (?, ?, ?)` (aucune FK entrante : `Version20260820151917`, grep `REFERENCES subscription_item` nul) ;
  4. réécriture du JSON des plans (D-3) ;
  5. `DELETE FROM website_trade_activity WHERE activity IN (?, ?)` (`lodging`, `dining`) ; un métier peut rester sans activité, c'est accepté (note dans la décision, étape 7) ;
  6. permissions : `DELETE rp FROM sec_role_permission rp INNER JOIN sec_permission p ON p.id = rp.permission_id WHERE p.module IN (?, ?)` puis `DELETE FROM sec_permission WHERE module IN (?, ?)` (`lodging`, `dining`). Forme reprise du `down()` de `Version20260826094400` (l.~95-101). Couvre les sept permissions et leurs attributions (rôles `Administrateur groupe`, `Responsable de site`, et tout rôle personnalisé qui en aurait reçu) ;
  7. `DROP TABLE IF EXISTS project_task`, `project_project`, `dining_order_line`, `dining_order` (cet ordre : FK `project_task.project_id` et `dining_order_line.dining_order_id`, faits §3.1).
- **`down()` :** `throwIrreversibleMigrationException(...)` (D-4).
- **`getDescription()` et docblock :** disent le pourquoi (décision du 14/12/2026, n° de décision à compléter à l'étape 7 par un commit de docs, **pas** en rééditant cette migration une fois commitée), l'absence d'archive, et portent `@drop-voulu : <raison>`.
- **Procédure obligatoire (CLAUDE.md) :** avant d'écrire, `doctrine:schema:update --dump-sql` dans la pile de test pour consigner la dérive existante (témoin « avant ») ; elle ne doit pas être attribuée à cette migration. La vérification « après » se fait à l'étape 8 (avant l'étape 3, le mapping décrit encore les quatre tables : une base migrée les verrait comme « à recréer », attendu).
- **Vérification :** `php -l app/migrations/Version20261214100000.php` ; `php bin/garde-fou-drop-migrations.php` (vert, sans `--nettoyer`) ; `bash bin/garde-fou-migrations-immuables.sh` (vert : fichier neuf, aucun ancien touché) ; `./bin/garde-fous.sh`.
- **Taille :** ~110 lignes ajoutées. Un commit. Revue adversariale (`architecte-donnees`, `security-reviewer`) avant commit.

### Étape 2 — Test de migration — G-5

- **Fichier créé :** `app/tests/Fonctionnalite/Api/RetraitModulesMigrationTest.php`, sur le modèle de `app/tests/Acces/Api/HeadcountMigrationTest.php` (joue `up()` sur la connexion, exécute `getSql()` avec ses paramètres et ses types). Étend `FonctionnaliteApiTestCase` (SocleFixtures : établissements, rôles). Le fichier de migration est chargé par `require_once \dirname(__DIR__, 3) . '/migrations/Version20261214100000.php'` comme dans le modèle.
- **Avant la migration (témoin positif : on mesure que les lignes existent) :** créer les quatre tables (D-10) ; insérer en SQL brut, pour chacun des trois codes retirés **et** pour un code conservé (`reservation`, `stay`) :
  - `fonctionnalite_etablissement` : une ligne `project`, `lodging`, `dining`, plus `reservation` et `stay` ;
  - `subscription_plan_option`, `subscription_item` : une ligne par code retiré, plus une `reservation` ;
  - `subscription_plan.included_capabilities` : un plan `["reservation","lodging","stay","dining","project"]`, un plan avec doublon `["dining","reservation","dining"]`, un plan sans code retiré (doit rester **identique octet pour octet**), un plan entièrement retiré (devient `[]`) ;
  - `website_trade_activity` : `lodging`, `dining`, `entry` (un métier créé par fixture ou par SQL) ;
  - permissions : les sept, accordées à `Administrateur groupe`, plus une permission d'un autre module (`stay.read`) accordée au même rôle, comme témoin conservé ;
  - une ligne dans chacune des quatre tables (parent puis enfant).
  - `assertSame` des comptes de départ (> 0) pour chaque catégorie.
- **Après `up()` :** zéro ligne pour chaque catégorie retirée ; `reservation`/`stay`/`entry`/`stay.read` **intacts** (comptes identiques) ; JSON : `["reservation","stay"]`, `["reservation"]`, plan intact identique, `[]` ; les quatre tables absentes (`createSchemaManager()->tablesExist`) ; **rejouer `up()` une seconde fois ne lève rien** (idempotence D-2).
- **`down()` :** `expectException(\Doctrine\Migrations\Exception\IrreversibleMigration::class)`.
- **Vérification :** `./infra/test-stack.sh up <jeton>` puis `./infra/test-stack.sh run <jeton> tests/Fonctionnalite/Api/RetraitModulesMigrationTest.php`. `./bin/garde-fou-vacuite-tests.php` via `./bin/garde-fous.sh` (garde de vacuité des tests).
- **Taille :** ~220 lignes ajoutées. Un commit séparé de l'étape 1 (migration + test < 400 ensemble, mais deux commits pour que la revue lise le SQL seul).

### Étape 3 — Retrait de Project, serveur et écran ensemble — G-1, G-2, G-4, G-6

Une seule étape parce que le serveur et l'écran ne peuvent pas partir séparément (D-9).

- **Supprimé (serveur) :** `app/src/Project/` entier (8 fichiers, 862 lignes) ; la ligne `src/Project/Entity` et son commentaire dans `app/config/packages/api_platform.yaml:87-91` (liste fail-hard, C9 : **même commit**).
- **Modifié (serveur) :**
  - `app/src/Fonctionnalite/Enum/CapaciteCode.php` : `case Project` (l.92) ;
  - `app/src/Fonctionnalite/Service/CatalogueCapacites.php` : descripteur `Project` (l.316) ;
  - `app/src/Fonctionnalite/Config/ActivityCapabilities.php` : `CapaciteCode::Project` dans la liste `OwnRule` (l.145) ;
  - `app/src/Securite/Entity/Utilisateur.php:202` : retire les groupes `'project_task:read', 'project:read'`.
- **Modifié (tests) :** `app/tests/Platform/Integration/ModuleGuardCoverageTest.php:78` : `['caution','marketing']` (seuils inchangés, D-6). `app/tests/Stay/Unit/PerimetreNonEcrivableTest.php` n'est pas concerné à cette étape (Project n'y figure pas).
- **Supprimé / modifié (front) :**
  - supprimé `frontend/src/pages/Projets.jsx` (458 lignes) ;
  - `frontend/src/App.jsx:31` (import) et `:549` (rendu) ; `frontend/src/editeur/EditeurApp.jsx:19`, `:200` (entrée de menu), `:337` (rendu) ; `frontend/src/components/AppShell.jsx:140` ;
  - `frontend/src/components/moduleMenu.js:16` (`projets: 'project'`) ;
  - `frontend/src/components/Icon.jsx:170-176` (dessin `projects`, utilisé seulement par ces deux entrées : à re-vérifier par grep avant de supprimer) ;
  - `frontend/src/api/client.js:1199-1208` (sept fonctions) et le commentaire l.990-1000 ; `frontend/src/components/Liste.jsx:212` : commentaire qui cite « Projets », à relire.
  - L'URL `/projets` rend la page introuvable : vérifier à la lecture de `App.jsx` que l'onglet inconnu retombe sur le comportement par défaut déjà existant (pas de nouveau code).
- **Garde-fous à regeler (commandes exactes, dans cet ordre, après les suppressions) :**
  - `node frontend/scripts/garde-fou-ecart.mjs --geler` (réécrit `frontend/scripts/ecart.ligne-de-base.json` ; refuse de relever ; le relevé `releve` baisse, le `plafond` 521 ne doit **pas** bouger ; sinon voir `git diff`) ;
  - `php bin/garde-fou-post-sans-suppression.php --sceller` (retire `Project/Entity/Project.php` de `bin/post-sans-suppression.ligne-de-base.json:134` ; refuse de monter) ;
  - `php bin/garde-fou-espacement-en-ligne.php --sceller` (retire `pages/Projets.jsx: 18` de `bin/espacement-en-ligne.ligne-de-base.json:68`, abaisse le plafond ; refuse de monter). **Lire le `git diff`** : si la commande ne retire pas l'entrée orpheline (comportement non lu : UNVERIFIED), l'ôter à la main et relancer le garde-fou sans option jusqu'au vert.
- **Tests :** (a) `ModuleGuardCoverageTest` complet (mesure réelle du seuil des 200 routes, D-6) ; (b) `tests/Fonctionnalite/Unit/ActivityCapabilitiesTest.php` : renommer `testLesVingtSixCapacitesSontToutesClassees` en `testToutesLesCapacitesSontClassees` (le « vingt-six » est déjà faux : 34 aujourd'hui, 33 ici) ; (c) **témoin positif d'absence** : dans `CatalogueCapacitesTest` (ou un test voisin existant), `assertNull($catalogue->trouve('project'))` accompagné d'`assertNotNull($catalogue->trouve('marketing'))` (le témoin prouve que `trouve()` répond quand le code existe) ; (d) front : `cd frontend && node --test src/components/` (`moduleMenu.test.js` lit les manifestes PHP et `AppShell.jsx` : doit rester vert, témoin `masked.size >= 10` : 16 − 1 = 15) et `npm run build`, `npm run verifier`, `node scripts/verifier-icones-menu.mjs` (garde n°45).
- **Vérification :** `git grep -nE "App\\\\Project|src/Project|Projets|tableauProjets|/api/projects|project_tasks" -- app/src app/config app/tests frontend/src` ne rend que des occurrences justifiées (migrations historiques exclues par le périmètre) ; **témoin positif** : la même commande sur `origin/main` en rend (`git grep ... origin/main -- ...`). `./bin/garde-fous.sh` ; suite ciblée `./infra/test-stack.sh run <jeton> tests/Platform tests/Fonctionnalite tests/Subscription`.
- **Taille :** ≈ +15 / −1500 lignes (suppression pure). Pas de justification de seuil (ajout < 400), mais un commit de ~1500 lignes supprimées : le dire dans le message (« suppression pure, serveur et front ensemble : le garde-fou d'écart l'exige »).

### Étape 4 — Retrait de Lodging et Dining, de leurs activités ; Stay reclassé — G-1, G-2, G-3, G-4, G-6

- **Supprimé :** `app/src/Lodging/` (5 fichiers, 407 lignes) ; `app/src/Dining/` (18 fichiers, 1570 lignes, dont `DataFixtures/DiningFixtures.php`) ; `app/tests/Dining/` (3 tests, 326 lignes) ; `app/tests/Lodging/` (3 tests, 276 lignes). Aucune ligne de `config/` à retirer (faits §1.1 : `Dining` hors `mapping.paths`).
- **Modifié :**
  - `app/src/Fonctionnalite/Enum/CapaciteCode.php` : `case Lodging` (l.60), `case Dining` (l.77, docblock l.70-76), commentaire l.57 ;
  - `app/src/Fonctionnalite/Enum/EstablishmentActivity.php` : `case Lodging` (l.67), `case Dining` (l.70), leurs libellés dans `label()`, docblocs (l.33-41 : la mise en garde sur la double existence de `Lodging`/`Dining` n'a plus d'objet) ;
  - `app/src/Fonctionnalite/Config/ActivityCapabilities.php` : retrait des deux branches de `of()` (l.87-93), `Lodging`, `Dining` de la liste `ByActivity` (l.123-125), **`Stay` déplacé vers `OwnRule`** (D-5) ; docblocs « neuf / vingt-six » corrigés (« sept activités ») ;
  - `app/src/Fonctionnalite/Service/CatalogueCapacites.php` : descripteurs `Lodging` (l.227) et `Dining` (l.286) ; `peutServir()` : retirer `Lodging` et `Dining` de la liste (l.93-101), **laisser `Stay`** ; docblock l.40-46 ; descripteur `Stay` (l.269-275) : le texte « hébergement, activités et repas dans une seule formule » reste vrai du module mais retirer toute allusion à Lodging/Dining ; **ne rien promettre** de plus ;
  - `app/src/Fonctionnalite/Dto/DescripteurCapacite.php:43` : exemple en commentaire ;
  - `app/src/Website/Exception/UnknownActivityException.php:22` et docblocs `Trade.php`, `TradeActivity.php`, `EditorWebsiteProvider.php:144` : « neuf » → « sept » (liste lue dans l'enum, pas recopiée) ;
  - `app/tests/Stay/Unit/PerimetreNonEcrivableTest.php:38,41` : retirer `'Lodging'`, `'Dining'` de `MODULES` et `MODULES_A_MOI` ; vérifier que le garde « au moins 5 entités » tient (Stay, Boutique, Stock, Caution : UNVERIFIED, mesuré à l'exécution) ;
  - `app/tests/Website/EditorTradeApiTest.php:116` : la liste passe à sept activités, **dérivée** de `EstablishmentActivity::cases()` (`array_map(fn ($c) => $c->value, ...)`) avec un `assertCount(7, …)` comme témoin de non-vacuité ; plus `assertStringNotContainsString('dining', $message)` et `'lodging'` (témoin d'absence adossé à la même requête qui prouve que les sept autres y sont) ;
  - `frontend/src/pages/Parametres.jsx:1883` : retirer `lodging: 'Hébergement'` (lire l'entourage : pas d'entrée `dining`/`project`, faits §4 ; relever s'il reste d'autres codes de module sans libellé : hors périmètre, ne pas corriger).
- **Tests à ajouter / adapter :**
  - `ActivityCapabilitiesTest` : ajouter `testStayResteActivableSansActivite` : `Stay` n'appartient à aucune `of($activity)`, `coverageOf(CapaciteCode::Stay) === OwnRule`, **et** `CapaciteCode::tryFrom('stay')` non nul (témoin que Stay existe) ; l'union (D-5) reste verte sans modification ;
  - `FonctionnalitesServiceTest` (ou `GestionFonctionnaliteTest`, au choix selon le cadre existant, à lire) : `definir('stay', actif)` réussit pour un établissement ; `definir('lodging')`, `definir('dining')`, `definir('project')` lèvent `InvalidArgumentException` / répondent 422 via `MettreAJourFonctionnaliteProcessor` (faits §3.3) — témoin de l'absence, adossé à la réussite de `stay` dans la même fonction ;
  - `CatalogueCapacitesTest` : `trouve('lodging')` et `trouve('dining')` nuls ; `trouve('stay')->peutServir === false` (Stay reste non vendable, témoin que `peutServir` répond) ;
  - `tests/Subscription/Integration/PublicCatalogApiTest.php` (dynamique, l.194) : relire, vert attendu.
- **Garde-fous à regeler :**
  - `php bin/garde-fou-modules-non-servables.php --nettoyer` : le garde lit la liste dans `peutServir()` ; seul `Stay` y reste, la ligne de base perd `Lodging` et `Dining` (`bin/modules-non-servables.ligne-de-base.json`). **Contrôler le `git diff`** : `Stay` doit rester `entites 2, ressources 2, frontal 12` (le retrait de Projets.jsx et de Parametres.jsx ne change pas ce compte : il lit `api/client.js` et `AppShell.jsx` sur `'stay.`/`/api/stay`). Le témoin interne qui cite `lodging: 'Hébergement'` (`garde-fou-modules-non-servables.php:~275`) est une chaîne de test : le garder, il ne lit pas `Parametres.jsx` ;
  - `php bin/garde-fou-capacites-de-module.php` : vert sans regel (vérifie manifestes ↔ `CapaciteCode` dans les deux sens, faits §5) ;
  - `php bin/garde-fou-classes-php-disparues.php` : vert (aucune citation résiduelle de `App\Lodging|Dining`, faits §1.2) ;
  - `php bin/garde-fou-numeros-de-decision.php` : inchangé à cette étape.
- **Vérification :** `git grep -nEi "App\\\\(Lodging|Dining)|CapaciteCode::(Lodging|Dining)|EstablishmentActivity::(Lodging|Dining)" -- app frontend/src` : zéro (hors migrations) ; témoin positif sur `origin/main` ; `./bin/garde-fous.sh` ; suite ciblée `tests/Fonctionnalite tests/Website tests/Stay tests/Platform tests/Subscription tests/Legal` ; `npm run build` dans `frontend/`.
- **Taille :** ≈ +60 lignes ajoutées (tests surtout) / ≈ −2900 supprimées. Commit de suppression volumineux : à signaler dans le message de commit (aucune justification de seuil requise, ajout < 400). Revue adversariale avant commit (catalogue vendu, enums, facturation).

### Étape 5 — Preuve de bout en bout : provisionnement, facturation, hydratation — G-5 (critère d'acceptation)

C'est la seule étape qui prouve la raison d'être de la migration (le « piège », spec) ; elle doit tomber **avant** l'étape 8.

- **Fichier modifié :** `app/tests/Fonctionnalite/Api/RetraitModulesMigrationTest.php` (étape 2), deux méthodes ajoutées (ou fichier `RetraitModulesApresMigrationTest.php` si la classe devient trop lourde) :
  1. **Avec purge** : après `up()` sur la base de l'étape 2 (un abonnement dont le plan portait `lodging`/`dining`/`project` et dont un item portait `dining`), appeler `ProvisioningService` (ou `Fonctionnalites::definir` pour chaque `Subscription::activeCapabilities()`, comme le fait `ProvisioningService.php:140-142`) : aucune exception, `stay`/`reservation` activés ; `OfferCatalog` ne présente ni `lodging` ni `dining` ni `project` (`OfferCatalog.php:57-64`) ; l'`ORM` charge `Trade::getActivities()` sans `ValueError` (`TradeActivity.php:51`).
  2. **Témoin du piège (sans purge)** : même base, **sans** jouer `up()`, insérer un item `dining` : `definir('dining')` lève `InvalidArgumentException`, `Doctrine` lève `ValueError` en chargeant une `TradeActivity` `lodging` — prouve que le test du point 1 n'est pas vide. Les deux ensemble donnent le témoin positif demandé pour l'assertion d'absence.
- **Facturation :** appeler `SubscriptionInvoicer` sur l'abonnement purgé (voir `tests/Subscription/Integration/SubscriptionInvoicerTest.php` pour monter le cas) : facture sans ligne pour un code retiré ; `peutServir()` n'est plus nécessaire pour les filtrer car les lignes n'existent plus (`SubscriptionInvoicer.php:156,237`).
- **Vérification :** `./infra/test-stack.sh run <jeton> tests/Fonctionnalite/Api/RetraitModulesMigrationTest.php tests/Subscription`.
- **Taille :** ~120 lignes ajoutées.

### Étape 6 — Balayage des références résiduelles — G-1

- **Fichiers (commentaires seulement, faits §1.2) :** `app/src/Crm/Enum/ActivityType.php:13`, `app/src/Crm/State/FollowUpProvider.php:25`, `app/src/Subscription/Command/SeedSellableOptionsCommand.php:104`, `app/src/Membership/MembershipModule.php:37`, `app/src/Membership/Doctrine/MembershipScopeExtension.php:46`, `app/src/Website/Port/SellableModulesSource.php:13`, `app/src/Website/Controller/WebsiteController.php:453`, `app/src/Fonctionnalite/Enum/CapabilityCoverage.php`, `bin/garde-fou-capacites-de-module.php` (docblock qui cite `lodging`), `frontend/src/api/client.js` (commentaires restants). On retire les noms de modules disparus ou on les remplace par la formulation neutre ; **aucune modification de logique**.
- **À NE PAS toucher (faits §1.2) :** `Compta` (`expenseNatureCode = 'lodging'` : nature de note de frais), `Legal` (`SalesActivity::Accommodation/Catering`, `MentionsLegales.jsx:32,36`), mots courants.
- **Audit de clôture G-1 (critère d'acceptation) :** exécuter
  `git grep -nEi "\b(lodging|dining)\b|'project'|\"project\"|App\\\\Project" -- app/src app/config app/tests frontend/src ':!app/migrations'`
  et classer **chaque** occurrence restante dans le journal de l'étape : justifiée (Compta, Legal) ou à corriger. **Témoin positif obligatoire** : la même commande sur `origin/main` doit en rendre (preuve que la recherche voit). Joindre les deux comptes dans la PR.
- **Vérification :** `./bin/garde-fous.sh` ; pas de test à ajouter (commentaires).
- **Taille :** ~30 lignes modifiées.

### Étape 7 — Gouvernance et documents — G-7

- **`CLAUDE.md` l.7** : la liste des verticales s'arrête à « sport/fitness » ; **supprimer** « et à venir camping/hôtel/restauration » sans le remplacer par une autre promesse. Vérifier la ligne « Contexte du projet » en entier ; ne pas toucher le reste (fichier de règles).
- **`COORDINATION/CARTE-MODULES.md`** : ligne `Lodging / Stay / Dining` (l.40) → ligne `Stay` seule (le chiffre et la phrase de la ligne sont à relire contre `bin/modules-non-servables.ligne-de-base.json` : Stay 2 entités, 2 ressources) ; ligne `Project` (l.127) retirée.
- **`.github/CODEOWNERS:53-54`** : retirer `/app/src/Lodging/` et `/app/src/Dining/` ; l'en-tête du bloc (l.52, « hebergement, restauration, sejour, boutique ») devient « sejour, boutique ». Aucune ligne `Project`. Hors périmètre `CODEOWNERS` : c'est une modification de périmètre demandée par la spec CP-1 validée par Maxime ; le noter dans la PR.
- **`features/restauration-en-salle/specs/spec-restauration-en-salle.md`** : ajouter en tête, sous le titre, une ligne « **État : ABANDONNÉE (14/12/2026, D<n>)** — le module Dining est retiré ; ce fichier reste comme mesure historique ». Rien d'autre n'est réécrit.
- **`COORDINATION/DECISIONS.md`** : ajouter à la fin (append-only) la décision `D<n>` (D-8) :
  - titre : « Retrait définitif de Project, Lodging et Dining (déroge à D133 pour ces trois modules ; amende D15 et D16) » ;
  - contenu : décidé par Maxime le 14/12/2026 ; code, tables, permissions, activités « Hébergement » et « Restauration » retirés ; Stay reste, sans activité ; Reservation (affectation différée, unités consommées, jauge à deux niveaux), Legal (`SalesActivity::Accommodation/Catering`) et Compta (nature `lodging`) restent ; données supprimées **sans archive** ;
  - **contreparties** : (1) perte définitive des données de ces tables, sauvegarde habituelle seule trace ; (2) historique de prix figés de `subscription_item` purgé pour ces trois codes ; (3) un métier peut se retrouver sans activité ; (4) fenêtre de quelques minutes au déploiement où l'ancien code sert une base purgée (écran Projets en erreur) ; (5) la migration est irréversible ; (6) « neuf activités de D15 » devient sept, le message d'erreur public change ;
  - **à noter au déploiement** : compter les lignes des quatre tables avant la migration (`SELECT COUNT(*)`), à consigner dans la PR (spec, UNVERIFIED levé non bloquant).
- **Ligne de base :** `php bin/garde-fou-numeros-de-decision.php --figer` puis `git diff bin/decisions.ligne-de-base.json` : **une seule entrée ajoutée**, aucune empreinte existante modifiée.
- **Vérification :** `php bin/garde-fou-numeros-de-decision.php` ; `git grep -nEi "hôtel|restauration|lodging|dining" CLAUDE.md COORDINATION/CARTE-MODULES.md .github/CODEOWNERS` : zéro (témoin positif sur `origin/main`).
- **Taille :** ~40 lignes ajoutées (docs).

### Étape 8 — Vérification finale — G-1 à G-7

- `cd app && git checkout -- config/reference.php` avant tout commit (CLAUDE.md).
- Suite PHP **complète** : `./infra/test-stack.sh up <jeton>` puis `./infra/test-stack.sh run <jeton>` ; consigner le compte de tests et les échecs d'environnement connus ; la CI ne la lance pas.
- Absence de dérive (spec G-5 : « aucune dérive après `doctrine:schema:update --dump-sql` ») : `bin/verifier-derive-schema.sh <jeton>` bâtit une base **par les migrations** (y compris la nôtre) puis demande à Doctrine ce qu'il changerait ; comparer à la mesure « avant » de l'étape 1 : **aucune instruction `project_*`, `dining_*`, aucun écart nouveau**. C'est aussi le premier test réel de la migration jouée sur une base construite (et de D-1 sur la forme du SQL).
- `./bin/garde-fous.sh` entier (les 54 garde-fous, dont le banc d'essai) ; compte des échecs comparé à `main`.
- Front : `cd frontend && npm run build && npm run verifier && node --test src/components/ src/api/` ; `node scripts/verifier-icones-menu.mjs`.
- `/verifier-specs` (code ↔ spec), puis revue adversariale `relecteur` + `security-reviewer` + `architecte-donnees` sur le diff complet.
- Hors CI, au moment du déploiement préprod (pas de l'étape) : `./infra/deploy-preprod.sh` ; contrôler après coup `SELECT COUNT(*)` sur `fonctionnalite_etablissement WHERE capacite_code IN ('project','lodging','dining')`, `sec_permission WHERE module IN ('lodging','dining')`, `SHOW TABLES LIKE 'dining%'`/`'project%'` (zéro, **avec** `SHOW TABLES LIKE 'stay%'` non vide comme témoin), puis une page publique de catalogue qui rend 200 (la préprod n'a que ce que le script y met).
- **Taille :** aucune.

## 3. Garde-fous : récapitulatif des regels (commande exacte)

| Garde-fou | Entrée à changer | Commande | Étape |
|---|---|---|---|
| Écart client/serveur (frontend) | `frontend/scripts/ecart.ligne-de-base.json` (`releve`) | `node frontend/scripts/garde-fou-ecart.mjs --geler` | 3 |
| Créations irréversibles (`post-sans-suppression`) | `Project/Entity/Project.php` (l.134) | `php bin/garde-fou-post-sans-suppression.php --sceller` | 3 |
| Espacement en ligne | `pages/Projets.jsx` (l.68) | `php bin/garde-fou-espacement-en-ligne.php --sceller` (contrôler le diff) | 3 |
| Modules non servables | entrées `Lodging`, `Dining` | `php bin/garde-fou-modules-non-servables.php --nettoyer` | 4 |
| Numéros de décision | nouvelle entrée `D<n>` | `php bin/garde-fou-numeros-de-decision.php --figer` | 7 |
| Suppressions en migration (n°13) | **aucun regel** (migration annotée, sautée) | `php bin/garde-fou-drop-migrations.php` (sans `--nettoyer`) | 1 |
| Capacités de module (n°40/41), classes disparues (n°58) | aucun regel | lancer, vert | 3, 4 |
| Dérive de schéma | script manuel, pas une ligne de base | `bin/verifier-derive-schema.sh <jeton>` | 8 |

Règle : une commande qui **monte** un plafond ou une ligne (elles refusent) est un signal d'arrêt, pas un obstacle à contourner.

## 4. Tests : synthèse

| Étape | Tests |
|---|---|
| 1 | `php -l`, garde n°13, garde migrations immuables |
| 2 | `RetraitModulesMigrationTest` (lignes de chaque sorte, témoins conservés, idempotence, `down()` irréversible) |
| 3 | `ModuleGuardCoverageTest` (seuil mesuré), `ActivityCapabilitiesTest` (renommé), `CatalogueCapacitesTest` (`project` absent, `marketing` présent), `moduleMenu.test.js`, build front, garde d'écart |
| 4 | `ActivityCapabilitiesTest` (+ Stay sans activité), `FonctionnalitesServiceTest`/`GestionFonctionnaliteTest` (Stay activable, trois codes refusés), `CatalogueCapacitesTest`, `EditorTradeApiTest` (sept activités dérivées + témoin), `PerimetreNonEcrivableTest`, garde `modules-non-servables` |
| 5 | `RetraitModulesMigrationTest` : provisionnement, facturation, hydratation `TradeActivity`, + témoin du piège sans purge |
| 6 | grep d'audit avec témoin sur `origin/main` |
| 7 | garde n°46 des numéros de décision |
| 8 | suite complète, 54 garde-fous, `verifier-derive-schema.sh`, build front |

## 5. Couverture Goal → étapes

| Goal | Étapes |
|---|---|
| G-1 Code retiré | 3 (Project), 4 (Lodging, Dining), 6 (balayage et audit) |
| G-2 Capacités retirées | 3 (`Project`), 4 (`Lodging`, `Dining`) |
| G-3 Activités retirées, Stay activable | 4 (enum, `ActivityCapabilities`, Stay en `OwnRule`, tests) |
| G-4 Écran Projets retiré | 3 (page, menus, routage, icône, client API) ; 4 (libellé `lodging` de `Parametres.jsx`) |
| G-5 Données purgées | 1 (migration), 2 (test de migration), 5 (provisionnement/facturation/hydratation), 8 (dérive) |
| G-6 Garde-fous regelés, tests ajustés | 3 (écart, post-sans-suppression, espacement, `ModuleGuardCoverageTest`), 4 (modules-non-servables, `EditorTradeApiTest`, `ActivityCapabilitiesTest`, `PerimetreNonEcrivableTest`), 8 |
| G-7 Gouvernance et docs | 7 |

Aucune étape ne couvre un objectif absent de la spec.

## 6. Fiches à produire

**Aucune nouvelle fiche n'est demandée** : le plan n'emploie que des API déjà utilisées dans le dépôt, avec les versions des verrous : Doctrine Migrations 3.9.7 (`composer.lock:2386`, fiche `docs/references/doctrine-migrations-3.9.md`), Doctrine DBAL 4.4 (fiche `doctrine-dbal-4.4.md`), Doctrine ORM 3.6.8 (fiche `doctrine-orm-3.6.md`), MariaDB 11.4 (fiche `mariadb-11.4.md`), PHPUnit 13.3 (fiche `phpunit-13.3.md`). `documentaliste` n'est **pas disponible** dans cette session.

Deux points sur lesquels les fiches sont muettes (lues : `doctrine-migrations-3.9.md` ne mentionne ni `throwIrreversibleMigrationException` ni le comportement du DDL à la validation implicite — elle marque elle-même « À VÉRIFIER » l.52). Ils sont couverts par le code existant, pas par une fiche :
- `throwIrreversibleMigrationException(string)` : signature recopiée de `app/migrations/Version20260901030000.php:~80` et `Version20261003235655.php:80` (VERIFIED dans le code) ;
- `DROP TABLE IF EXISTS` et validation implicite sous MariaDB : le test d'idempotence de l'étape 2 et le `verifier-derive-schema.sh` de l'étape 8 en sont le témoin mesuré.

Si la session veut quand même la fiche : question précise pour `documentaliste` : « Doctrine Migrations 3.9.7 : signature de `AbstractMigration::throwIrreversibleMigrationException` et comportement de `transactional` quand une migration contient des instructions DDL sous MariaDB 11.4 ». Non bloquant pour CP-2.

## 7. Risques et points UNVERIFIED

1. **Données réelles inconnues** (spec : non bloquant, décision sans archive). Un comptage avant le déploiement est consigné dans la PR.
2. **Migration à moitié jouée** si une instruction échoue : DDL non transactionnel ; contenu par D-2 (rejouable) et D-1 (`set -e` arrête avant `restart`).
3. **Fenêtre ancien code / base purgée** entre `migrate` et `restart php` : écran Projets en erreur quelques minutes (D-1).
4. **Ancien cache de conteneur au moment du `migrate`** (D-1) : UNVERIFIED, à lever par `verifier-derive-schema.sh` (qui joue la migration) et au déploiement préprod.
5. **Seuil `>= 200` routes** : estimation statique très large (> 400), à confirmer par la suite à l'étape 3 (UNVERIFIED mesure réelle).
6. **`PerimetreNonEcrivableTest`** « au moins 5 entités » après retrait de Dining : UNVERIFIED, mesuré à l'étape 4.
7. **`garde-fou-espacement-en-ligne --sceller` face à une entrée orpheline** : UNVERIFIED, contrôle du diff prévu.
8. **Forme exacte de la lecture en `up()`** des cinq migrations précédentes non relue ici : à recopier de la plus proche.
9. **Numéro de décision** : D140 au moins, à fixer au commit (D-8) ; une collision avec une autre branche impose un `merge origin/main` et un refigement.
10. **Un métier sans activité** après la purge de `website_trade_activity` : accepté, consigné dans la décision ; pas de correction de données.

# Faits sur l'existant — retrait de Project, Lodging, Dining

Établi le 14/12/2026, worktree `retrait-modules` (HEAD 0325e443). Lecture seule.
Légende : **V** = VERIFIED (lu moi-même, source citée) ; **U** = UNVERIFIED (hypothèse, à lever).
Limite d'outillage : le worktree n'a pas de `app/vendor` ; aucun test PHP n'a été lancé. Les lectures de vendor viennent du clone principal `/home/user/fluvia/app/vendor` (doctrine/orm 3.6.8 = `composer.lock:2490`).

## 1. Code PHP à retirer

### 1.1 Dossiers (V : `find`, `wc`)
- `app/src/Project` : 8 fichiers, 862 lignes. Entity `Project` (table `project_project`), `ProjectTask` (table `project_task`), Enum `ProjectStatus`/`TaskStatus`, `Doctrine/ProjectScopeExtension`, `State/ProjectBoardProvider`, `State/ProjectEstablishmentStampProcessor`, `ProjectModule`.
- `app/src/Lodging` : 5 fichiers, 407 lignes. `LodgingModule` + 4 classes de domaine pur (`LodgingPeriod`, `NightlyRates`, `OccupancyCalendar`, `UnitOccupancy`). **Aucune entité, aucune table, aucune ressource API.**
- `app/src/Dining` : 18 fichiers, 1570 lignes. `DiningModule`, Entity `DiningOrder` (`dining_order`) et `DiningOrderLine` (`dining_order_line`), 2 enums, `Domain/` (CourseRef, DiningBill, KitchenDispatch), `Security/DiningScopeGuard`, `Doctrine/DiningScopeExtension`, 6 processors `State/`, `DataFixtures/DiningFixtures`.
- Total src : 31 fichiers, 2839 lignes.
- V : aucun `Command/`, `EventListener/`, `Message/`, `ScheduledTask` dans ces trois dossiers (liste de fichiers ci-dessus). Aucune entrée de planification, de messenger ou de route ne les cite : `grep` sur `app/config/**` ne donne que `api_platform.yaml:91`.
- V : `DiningOrder` n'a **pas** d'`#[ApiResource]` (`DiningOrder.php:29`, docblock : « le bloc `#[ApiResource]` attend l'écran ») et `src/Dining/Entity` n'est pas dans `mapping.paths`. Dining n'expose donc aucune route. Les 6 processors ne sont rattachés à aucune opération.
- V : `Project` expose 10 opérations API Platform : `Project.php:57-75` (GetCollection, Get, Post, Patch, GetCollection `/projets/tableau`), `ProjectTask.php:39-52` (GetCollection, Get, Post, Patch, Delete). Sécurité par `personnel.lire` / `personnel.gerer` / `organisation.gerer`, **pas** de permission `project.*`.

### 1.2 Références hors des dossiers (par namespace : aucune ; par valeur : voir ci-dessous)
- V : `grep 'App\\(Project|Lodging|Dining)\\'` hors dossiers et hors `tests/{Dining,Lodging}` : zéro résultat dans `app/src`, `app/config`, `app/tests`, `bin`. Aucun autre module n'importe une classe de ces trois.
- V : la seule dépendance de classe sortante est `DiningFixtures` → `App\DataFixtures\SocleFixtures`, `Securite\Entity\Permission/Role`.
- **À modifier (V, lignes lues) :**
  - `app/config/packages/api_platform.yaml:87-91` : commentaire + ligne `src/Project/Entity` dans `mapping.paths`. **Liste fail-hard (C9, `api_platform.yaml:56-59`)** : la ligne doit partir dans le MÊME commit que le dossier, sinon le conteneur ne se construit pas.
  - `app/src/Fonctionnalite/Enum/CapaciteCode.php` : `case Lodging` (l.60), `case Dining` (l.77, docblock 70-76), `case Project` (l.92) + commentaires qui citent `lodging`/`stay` (l.57). 34 cas aujourd'hui (`grep -c`), 31 après.
  - `app/src/Fonctionnalite/Enum/EstablishmentActivity.php` : `case Lodging` (l.67), `case Dining` (l.70), leurs libellés (match de `label()`), docblocs (l.33-41).
  - `app/src/Fonctionnalite/Config/ActivityCapabilities.php` : `of()` l.87-93 (Lodging → [Lodging, Stay] ; Dining → [Dining]), `coverageOf()` l.123-125 (ByActivity) et l.145 (`Project` en OwnRule) ; docblock « vingt-six capacités ».
  - `app/src/Fonctionnalite/Service/CatalogueCapacites.php` : descripteurs Lodging (l.227), Dining (l.286), Project (l.316) ; `peutServir()` l.93-101 (Lodging, Dining listés, Stay aussi) ; docblock l.40-46.
  - `app/src/Fonctionnalite/Dto/DescripteurCapacite.php:43` : commentaire d'exemple (`lodging 0 entité…`).
  - `app/src/Securite/Entity/Utilisateur.php:202` : groupes de sérialisation `'project_task:read', 'project:read'` dans l'attribut `#[Groups]` de la ligne citée (petit nettoyage, pas bloquant).
  - Commentaires seulement (V, grep) : `Crm/Enum/ActivityType.php:13`, `Crm/State/FollowUpProvider.php:25` (« module Project »), `Subscription/Command/SeedSellableOptionsCommand.php:104`, `Membership/MembershipModule.php:37`, `Membership/Doctrine/MembershipScopeExtension.php:46`, `Website/Port/SellableModulesSource.php:13`, `Website/Controller/WebsiteController.php:453`, `Fonctionnalite/Enum/CapabilityCoverage.php`.
- `ModuleGuard` / `ModuleRegistry` : **rien à modifier**. V : `ModuleGuard::CORE_MODULES` (l.40) et `CORE_CAPABILITIES` (l.47) ne citent aucun des trois. L'appartenance d'une classe à un module se lit au registre par namespace (`ModuleGuard.php:20-30`) ; les manifestes sont découverts par tag `platform.module` (`ModuleRegistry.php`). Aucune dépendance de manifeste ne nomme `project`/`lodging`/`dining` (grep `'(project|lodging|dining)'` : seulement les 3 manifestes).
- Fausse piste (V) : `expenseNatureCode = 'lodging'` dans `tests/Compta/Api/ExpenseAccountMappingApiTest.php:44` et `tests/Compta/Unit/ExpenseAccountMappingGuardTest.php:71-80` est une nature de note de frais, sans lien avec le module. **À ne pas toucher.** Idem `Legal/Enum/SalesActivity` (`Accommodation`, `Catering`) et `frontend/src/pages/MentionsLegales.jsx:32,36` : régimes juridiques de rétractation, hors module (U : à confirmer avec Maxime que Legal reste).
- Faux positifs de grep « project » : `Projection*`, `getProjectDir`, « le projet » (sens dépôt) : sans lien.

## 2. Tests

### 2.1 À supprimer (V)
- `app/tests/Dining/Unit/{DiningBillTest,DiningOrderLineTest,KitchenDispatchTest}.php` : 326 lignes.
- `app/tests/Lodging/Unit/{LodgingPeriodTest,NightlyRatesTest,OccupancyCalendarTest}.php` : 276 lignes.
- Aucun test PHP de `Project` (V : grep `api/projects|project_tasks|ProjectStatus|TaskStatus` dans `tests` : rien). Aucun `DiningScopeExtensionTest` malgré le docblock `DiningScopeExtension.php:29` qui le cite (V : absent).

### 2.2 À modifier (V)
- `app/tests/Stay/Unit/PerimetreNonEcrivableTest.php:38,41` : `MODULES = ['Stay','Lodging','Dining',…]` et `MODULES_A_MOI`. La découverte glob les dossiers `src/<Module>/Entity` : un dossier absent est silencieusement ignoré (`glob() ?: []`), donc **ne casse pas** ; à nettoyer quand même. Le garde « au moins 5 entités » (l.~60) reste tenable avec Stay+Boutique+Stock+Caution (U : compte exact non lancé).
- `app/tests/Platform/Integration/ModuleGuardCoverageTest.php:78` : `foreach (['caution','project','marketing'] …)` → **casse** (`assertTrue(has('project'))`). Retirer `project`. Seuils témoins : `>=7` modules à collection (l.99), `>=200` routes (l.140). Retrait de 10 opérations Project : marge UNVERIFIED (le compte réel n'a pas pu être lancé, pas de vendor).
- `app/tests/Website/EditorTradeApiTest.php:116` : exige que le message d'erreur cite les neuf activités dont `'lodging','dining'` → **casse** si `EstablishmentActivity` perd ces cas.
- `app/tests/Fonctionnalite/Unit/ActivityCapabilitiesTest.php` : itère `CapaciteCode::cases()` / `EstablishmentActivity::cases()` dynamiquement (V l.36-70) ; le nom `testLesVingtSixCapacitesSontToutesClassees` devient faux (34 → 31 ; le « vingt-six » est déjà périmé). `testLUnionDesActivitesEstExactementLeRegimeParActivite` exige que l'union de `of()` = capacités classées ByActivity : **si `EstablishmentActivity::Lodging` disparaît, `Stay` n'a plus d'activité et doit être reclassé (OwnRule) ou rattaché à une autre activité**, sinon ce test est rouge.
- `app/tests/Platform/Unit/ModuleRegistryTest.php`, `MeActiveModulesTest.php:62`, `CatalogueCapacitesTest.php:64` : dynamiques, ne comptent pas ces modules (V grep). `tests/Subscription/Integration/PublicCatalogApiTest.php:194` : `CapaciteCode::tryFrom` dynamique.
- U : tests Sport/Acces/Reservation/etc. qui matchaient mon grep large (« projection ») : faux positifs, pas lus un par un.

## 3. Base de données

### 3.1 Tables et clés étrangères (V : mapping + migrations)
| Table | Créée par | Colonnes FK sortantes | Entrantes |
|---|---|---|---|
| `project_project` | `Version20260827150000` | `establishment_id` → `org_etablissement` (FK_B9ADDC8B8565851), `owner_id` → `sec_utilisateur` (FK_B9ADDC8B7E3C61F9) | `project_task.project_id` |
| `project_task` | idem | `project_id` → `project_project` (FK_6BEF133D166D1F9C), `assignee_id` → `sec_utilisateur` (FK_6BEF133D59EC7D60) | aucune |
| `dining_order` | `Version20260901023900` | `establishment_id` → `org_etablissement` (FK_DINING_ORDER_ETAB, RESTRICT) | `dining_order_line.dining_order_id` |
| `dining_order_line` | idem | `establishment_id` (FK_DINING_LINE_ETAB), `dining_order_id` (FK_DINING_LINE_ORDER, ON DELETE CASCADE) | aucune |
- Lodging : **aucune table**.
- V : aucune table d'un autre module ne pointe vers ces 4 tables (grep `targetEntity` : seuls `Etablissement` et `Utilisateur` sont ciblés par elles ; aucune entité hors dossier ne cible `Project`, `ProjectTask`, `DiningOrder*`). Les drops sont donc autonomes ; ordre : `project_task` avant `project_project`, `dining_order_line` avant `dining_order` (comme leurs `down()`).
- U : contenu des tables en préprod/prod (lignes réelles ?). Question à Maxime / `ssh` préprod : `SELECT COUNT(*)` sur les 4 tables. `dining_order` porte des additions (`settled_at`) : si des lignes existent, la question de conservation comptable se pose (NF525 : la table ne passe pas par la chaîne scellée — U, non vérifié que Dining n'écrit jamais de vente ; `DiningBill` est un calcul de domaine pur, V lecture de la liste de fichiers, pas de lien `Vente`).
- Migrations existantes : **immuables** (`bin/garde-fou-migrations-immuables.sh`, V en-tête). Les migrations `Version20260826094400`, `Version20260827150000`, `Version20260901021200`, `Version20260901023900` restent. Le lot 2 ajoute une migration neuve, écrite à la main, avec l'annotation `@drop-voulu : <raison>` dans le fichier (garde-fou n°13, `bin/garde-fou-drop-migrations.php:42-50`) ; ligne de base `bin/drop-migrations.ligne-de-base.json` : `scelle.plafond: 10`, à examiner (U : si le garde compte aussi les `@drop-voulu` annotés ou seulement les non annotés).
- Garde-fou `verifier-derive-schema.sh` (bin) : U, non lu ; à lancer après lot 2 (CLAUDE.md : « vérifie l'absence de dérive après »).

### 3.2 Permissions (V : migrations, manifestes)
- `lodging.read`, `lodging.write`, `lodging.manage_rates` : créées par `Version20260826094400` (lignes `sec_permission (id, module='lodging', action)`), accordées par `INSERT IGNORE … sec_role_permission` aux rôles **par nom** : `Administrateur groupe`, `Responsable de site`. `down()` supprime `sec_role_permission` puis `sec_permission WHERE module='lodging'` : à reprendre dans le lot 2.
- `dining.read`, `dining.write`, `dining.fire`, `dining.void` : `Version20260901021200`, mêmes deux rôles. Fixture `DiningFixtures.php:43-56` les accorde en plus à `Administrateur groupe` (idempotent).
- **`project.*` : n'existe pas.** `ProjectModule::permissions()` retourne `[]` (`ProjectModule.php:~46`). Project est gardé par `personnel.*` et `organisation.gerer` (cœur) : **aucune permission à supprimer pour Project**.
- Rôle modèle « Administrateur d'établissement » (provisionnement, `ProvisioningService::ADMIN_ROLE_TEMPLATE` l.60) : porte le joker `*.*` + `securite.gerer` (`Version20260824233000.php:45-75`), **pas** de `lodging.*`/`dining.*` nommés. V : grep `lodging|dining` dans `Platform/Command/InstallPlatformCommand.php`, `Subscription/Service/ProvisioningService.php`, `Securite/DataFixtures/L7Fixtures.php` : zéro. Seul `DiningFixtures` pose des permissions dining nommées dans les fixtures.
- Rôles personnalisés copiés d'un modèle (`InstallPlatformCommand.php:148-150`) ne portent des `dining.*` que s'ils en ont reçu explicitement (U : base de prod non lisible).
- Seule jointure vers `sec_permission` : `sec_role_permission` (`Role.php:72-73`, ManyToMany). V : aucune autre entité ne cible `Permission`.

### 3.3 Activation de capacité : table, colonne, comportement orphelin
- V : table `fonctionnalite_etablissement`, colonne `capacite_code` VARCHAR(60) **texte libre** (`FonctionnaliteEtablissement.php:36,76`). Aucune contrainte enum en base, aucune FK vers un catalogue. `CapaciteCode.php:11` : « aucune migration requise ».
- **Qu'arrive-t-il si la ligne reste (`lodging`/`dining`/`project`) et que le case enum disparaît ? V par lecture :**
  - Hydratation : **pas d'erreur**, la colonne est une string (pas de `enumType`). Lectures : `Fonctionnalites::actives()` renvoie la chaîne brute (`Fonctionnalites.php:41`) ; `etat()` itère le catalogue, l'orpheline est ignorée (l.60-66) ; `ModuleGuard::isOnAnywhere` filtre par code (`ModuleGuard.php:149`) mais le module n'existe plus au registre. `MeController.php:88` expose `capacitesActives` brut : les codes orphelins sont transmis au front (U : le front ignore-t-il les codes inconnus ? `modulesActifs` vient du registre, `MeActiveModulesTest:62` vérifie que le sien est dans le registre).
  - Écriture : `Fonctionnalites::definir()` lève `InvalidArgumentException` pour un code inconnu (`Fonctionnalites.php:~93`) ; `MettreAJourFonctionnaliteProcessor.php:44-46` répond 422.
  - **Risque réel V : provisionnement.** `ProvisioningService.php:140-142` appelle `definir()` pour chaque capacité de `Subscription::activeCapabilities()` (plan + items). Un abonnement dont un item/plan porte `lodging`/`dining`/`project` fera **échouer** le provisionnement (exception).
  - **Risque réel V : facturation d'abonnement.** Les garde-fous « non vendable » font `$this->capacites->trouve($code)?->peutServir === false` (`OfferCatalog.php:64`, `SubscriptionInvoicer.php:156,237`). Avec le cas enum supprimé, `trouve()` rend `null`, donc `null === false` est faux : l'option **n'est plus filtrée**, elle redevient vendable/facturable. Or `SeedSellableOptionsCommand` désactive (`active=false`) mais ne supprime pas ces options, et `OfferCatalog.php:57-63` note que la ligne reste `active=1` pour certaines (« encore `active = 1` en base »). Donc : retirer le code **sans** supprimer/purger d'abord les lignes `subscription_plan_option` (colonne `capability`, UNIQUE, `PlanOption.php:25,36`), `subscription_item.capability` (`SubscriptionItem.php:38`, prix figés par abonné) et `subscription_plan.included_capabilities` (JSON, `Plan.php:56`) peut remettre en vente un module disparu ou faire sauter la facture. `PublicPlansProvider.php:44-47` masque une formule incohérente (try/catch) plutôt que d'échouer.
  - U : y a-t-il des lignes `lodging`/`dining`/`project` dans `fonctionnalite_etablissement`, `subscription_plan_option`, `subscription_item`, `subscription_plan` en préprod/prod ? D133 dit « rien n'est effacé, les données restent » (`DECISIONS.md:4001-4003`).
- **Colonne enum Doctrine : `website_trade_activity.activity`** (`TradeActivity.php:51`, `enumType: EstablishmentActivity::class`, VARCHAR(32)). V : Doctrine ORM 3.6.8 hydrate avec `$enumType::from($value)` (`vendor/doctrine/orm/src/Mapping/ReflectionEnumProperty.php:76`) : une ligne `lodging` ou `dining` après suppression du cas lève `ValueError` **au chargement** de `Trade->getActivities()` (éditeur de métiers, site public). Supprimer `EstablishmentActivity::Lodging/Dining` avant d'avoir **purgé ou migré** ces lignes casse l'éditeur de site vitrine. U : existence de telles lignes (le seed `SeedTradesCommand`/`TradeFallback` n'utilise ni Lodging ni Dining, V grep ; elles ne peuvent venir que de l'éditeur `TradeEditor.php:207`).
- **Ordre induit (V) :** (a) purge/migration des données d'activation et de `website_trade_activity` ; (b) suppression des cas enum ; ou, en un seul lot, une migration `DELETE`/`UPDATE` déployée avant le code (le déploiement migre-t-il avant de servir ? U, lire `infra/deploy-preprod.sh`).

## 4. Frontend (V)
- Page `frontend/src/pages/Projets.jsx` : 458 lignes (import `App.jsx:31`, rendu `App.jsx:549` ; import `editeur/EditeurApp.jsx:19`, rendu `EditeurApp.jsx:337`).
- Menus : `AppShell.jsx:140` et `editeur/EditeurApp.jsx:200` (entrée `projets`, icône `projects`, perms `personnel.lire`…).
- `components/moduleMenu.js:16` : `projets: 'project'` ; `components/Icon.jsx:170-176` : dessin `projects` (utilisé seulement par les deux entrées de menu, grep).
- `api/client.js:1199-1208` : `tableauProjets`, `creerProjet`, `majProjet`, `tachesProjet`, `creerTacheProjet`, `majTacheProjet`, `supprimerTacheProjet` ; commentaire l.994-1000 (+ l.990 mention « module Projets »). 8 appels vers `/api/projects`, `/api/project_tasks`, `/api/projets/tableau`.
- `pages/Parametres.jsx:1883` : `lodging: 'Hébergement'` dans la table de libellés des modules (pas de ligne `dining`, `project`, `stay` visible à cet endroit : U, table lue en partie seulement).
- Lodging et Dining : aucun écran, aucun appel API (V : grep `lodging|dining|Hébergement|Restauration` dans `frontend/src` : seulement `Parametres.jsx:1883`, `MentionsLegales.jsx:32,36` (juridique), `Groupes.jsx:11` (commentaire), `Clients.jsx:86` « Restauration… » = défusion, faux positif).
- Tests node : `src/components/moduleMenu.test.js` lit les manifestes PHP et `AppShell.jsx` dynamiquement (V l.1-60) ; la table `MODULE_OF_MENU_ENTRY` doit perdre `projets` en même temps que l'entrée de menu (sinon le test inverse échoue, U non lancé). Témoin `masked.size >= 10` : 16 modules masqués aujourd'hui (V, liste manifestes) − 3 = 13, OK. `coreCapabilities.test.js` : pas de citation (V grep).
- Garde-fous front : `scripts/ecart.ligne-de-base.json` : `plafond` = 521 compare **seulement** `inatteignables` (`garde-fou-ecart.mjs:46-52,125`). Les 10 opérations Project sont atteignables (8 appelées) donc le plafond ne bouge pas, mais `releve` (exposees 1200, parPrefixe `project` 4, `projects` 2, `projets` 1) est périmé : regeler avec `node frontend/scripts/garde-fou-ecart.mjs --geler` (refuse de relever, V). **Un appel front vers une route disparue échoue** (`appelsSansServeur`, l.80-95) : serveur et front doivent partir dans le même lot. `bin/espacement-en-ligne.ligne-de-base.json:68` : `"pages/Projets.jsx": 18` à retirer (U : le garde-fou refuse-t-il une entrée devenue orpheline ? à lire).
- `frontend/scripts/verifier-icones-menu.mjs` (n°45) : vérifie les entrées de menu → dessins ; retirer le dessin `projects` en même temps que les 2 entrées.

## 5. Garde-fous `bin/` à regeler ou vérifier (V sauf mention)
- `bin/modules-non-servables.ligne-de-base.json` : entrées `Lodging` (0/0/0) et `Dining` (2/1/0). `bin/garde-fou-modules-non-servables.php` mesure des dossiers (`is_dir`, l.124) ; le comportement face à un module de la base dont le dossier a disparu est U (lire l.110-200). Témoin intégré qui cite `lodging: 'Hébergement'` (l.275-276, test négatif d'un libellé) : texte de test, à garder ou renommer. Remarque : la base dit Dining `ressources: 1` alors que `DiningOrder` n'a pas d'`#[ApiResource]` (V) : mesure à re-comprendre (U).
- `bin/post-sans-suppression.ligne-de-base.json:134` : `"Project/Entity/Project.php"` (entité exposée avec POST mais sans DELETE ; ProjectTask a un Delete). À retirer.
- `bin/espacement-en-ligne.ligne-de-base.json:68` : `pages/Projets.jsx`.
- `bin/garde-fou-capacites-de-module.php` (n°40/41) : vérifie `capability()` de chaque manifeste ↔ `CapaciteCode` dans les deux sens (V docblock l.1-40). Retirer manifeste ET cas enum ensemble ; seul un docblock cite `lodging`.
- `bin/garde-fou-classes-php-disparues.php` (n°58) : refusera toute citation résiduelle d'un nom `App\Project|Lodging|Dining\…` (V : il lit `app/` code et YAML de config) : aucune citation hors des dossiers (V §1.2), OK.
- `bin/garde-fou-taches-planifiees-fantomes.php`, `evenements-orphelins`, `cloisonnement`, `couverture-perimetre`, `etablissement-ecrivable`, `entite-rattachable`, `liaisons-objet`, `relations-nues`, `defauts-mapping`, `nullable-non-nul`, `validation-avant-processeur`, `references-libres` : V, grep `-i` de `lodging|dining|Project/` dans toutes les lignes de base `bin/*.json`/`*.txt` ne trouve que les 3 fichiers ci-dessus. Aucune de ces lignes de base ne cite les entités Dining/Project ; un compteur global peut néanmoins baisser (ex. `relations-nues.plafond.txt`, `etablissement-ecrivable` : U, à relancer `./bin/garde-fous.sh`).
- RG-PLAT-06 (événements du catalogue) : les 3 manifestes déclarent `eventsEmitted/Consumed = []` (V), donc rien à retirer de `COORDINATION/CONTRACT/catalogue-evenements.md` pour eux (U : cette doc cite « project/lodging/dining » dans un contexte différent ? le fichier apparaît dans la liste du grep large ; ligne non lue).
- `./bin/garde-fous.sh` n'a pas été lancé (pas de vendor / pas de conteneur).

## 6. Docs et gouvernance
- `CLAUDE.md:7` : « … sport/fitness, **et à venir camping/hôtel/restauration** » (V). À réviser (camping reste via Stay : à reformuler, pas supprimer ; U : décision de Maxime sur le texte).
- `COORDINATION/CARTE-MODULES.md:40` (ligne `Lodging / Stay / Dining`, 0 opérations atteignables) et `:127` (ligne `Project`). V.
- `.github/CODEOWNERS:53-54` : `/app/src/Lodging/` et `/app/src/Dining/` (bloc « claude-F · hébergement, restauration, séjour, boutique », l.52). Aucune ligne `Project`. Stay (l.55), Boutique, Stock, Caution restent. V.
- `COORDINATION/DECISIONS.md` (append-only, V) :
  - **D15** (l.238) « Un établissement compose des activités ; `Metier` disparaît » : fonde les neuf types dont hébergement et restauration (« les deux seuls vrais manques »).
  - **D16** (l.269) « Réserver est un acte unique, paramétré » : fonde le module Lodging (« couche mince ») et le concept de séjour (Stay) ; ses 3 manques de modèle (unités consommées, réservation par type + affectation différée, capacité à deux niveaux) ont été implémentés **dans Reservation** (`JaugeCreneauGuard`, `AssignResourceProcessor`, `Reservation.unitesConsommees`) : ce n'est PAS du code Lodging/Dining et rien n'impose de le retirer (U : Maxime veut-il le garder ?).
  - **D133** (l.3989) : liste Lodging, Dining, Project parmi les modules « masqués » éteints au déploiement ; « rien n'est effacé » (l.4001-4003). Le retrait définitif **déroge** à cette ligne.
  - Les identifiants **ACT-2 (hébergement), ACT-3 (séjour, migration `Version20260824181500`), ACT-4 (restauration)** ne sont PAS dans DECISIONS.md (V : grep) ; ils vivent dans `COORDINATION/ORDRES/claude-F.md`, `RAPPORTS/claude-F.md`, `FLOTTE.md`, `MESSAGES.md` (archives retirées de la coordination) et dans les docblocs des classes à supprimer. D31/D48 mentionnent le périmètre claude-F (`D48` : propriétaires, l.1463).
  - Aucune décision ne fonde le module Project par un numéro (V grep : aucune entrée D... ne le cite hors D133). Création : « recentrage PR 2 », manifeste posé 20/10/2026 (`ProjectModule.php` docblock) ; migration `Version20260827150000` ; CARTE-MODULES l.127.
  - Dernier numéro de décision : **D138** (V, l.4019, après D133, avec saut D134-D137 absents du fichier : U). La décision de retrait prendra donc le **D139** au minimum, `bin/garde-fou-numeros-de-decision.php` contrôle la numérotation (ligne de base `bin/decisions.ligne-de-base.json`).
- `features/restauration-en-salle/specs/spec-restauration-en-salle.md` (V) : spec **REPORTÉE le 07/09/2026** (« le branchement à la caisse — de l'argent et du NF525 ») ; c'est la mesure qui décrit Dining. À marquer abandonnée. Autres features qui citent `lodging`/`dining` (V grep) : `features/referentiel-metiers/{specs,plans}`, `features/abonnement/plans/plan-abonnement-socle-lot0.md:87` (historiques, append-only de fait).
- `specs/**` et `COORDINATION/{RAPPORTS,ORDRES,…}` : ~25 + ~35 mentions (comptage grep large, non trié, U) ; archives, pas à réécrire.
- `docs/audits/2026-09-14-audit-complet.md:151,161` : cite `LodgingModule.php:39` (audit daté, ne se réécrit pas). `docs/etat-projet.md` : régénéré par `/point-projet`. `docs/juridique/registre-traitements.md` : « Hébergement » = hébergement du SaaS, faux positif.
- Aide utilisateur `app/docs/aide/**` (V : liste des dossiers) : aucune aide pour Projets, Lodging, Dining (grep vide).
- Autres surfaces avec mentions (comptées, non lues : U) : `cahier-des-charges.html` (5), `cahier-detaille.html` (9), `backlog.html` (3), `recap-visuel.html` (3), `analyse-existant` (15), `README.md` (1), `infra` (9 : faux positifs `COMPOSE_PROJECT` au moins pour nf525-key-guard.sh, V).
- Vitrine publique `vitrine/` : 0 mention (V). Mais le **site public lit le catalogue** : descripteurs « Hébergement » / « Restauration » (« Module en construction ») sont affichés par `CatalogueCapacites` via `SellableModulesSource` (V : `WebsiteController.php:453` note que ces options n'ont aucune option active) ; ils disparaissent avec les cas enum.

## 7. Stay (Camping) : dépend-il de Lodging/Dining ?
- Code : **non** (V). `grep -iE 'lodging|dining'` dans `app/src/Stay` : zéro résultat ; aucun `use App\Lodging|App\Dining` ; `StayModule::dependencies()` = `[]` (V, grep l.68-70).
- Données : **non** (V). `stay_stay`, `stay_charge` (`Version20260824181500`) : aucune FK vers `dining_*`. Aucune chaîne `'dining'`/`'lodging'` dans Stay.
- Liens indirects à traiter :
  1. `ActivityCapabilities::of(EstablishmentActivity::Lodging)` = [Lodging, Stay] (`ActivityCapabilities.php:87-90`) : **c'est le seul chemin qui allume Stay**. Supprimer l'activité `Lodging` sans reclasser Stay rendra Stay jamais suggéré, et le test d'union (§2.2) rouge. Décision de produit nécessaire (voir questions).
  2. Texte du descripteur Stay (`CatalogueCapacites.php:269-275`) : « hébergement, activités et repas dans une seule formule » : formulation à relire.
  3. `PerimetreNonEcrivableTest` (§2.2) et fixtures `ScreenWalkthroughFixtures` (utilise `Stay`/`StayCharge`, pas Dining : V).
  4. Commentaires dans Dining qui citent Stay (patrons `StayScopeGuard`) disparaissent avec Dining ; sens inverse : aucun.
  5. `StayCharge` : U, ses `source` ne référencent pas de commande Dining (non lu en détail ; grep « dining » nul).

## 8. Fixtures, installation, provisionnement
- `app/src/Dining/DataFixtures/DiningFixtures.php` (dans le dossier à supprimer) : pose `dining.*` + 2 additions + 1 ligne (`ADD-TEST-A/B`). Aucun test ne la référence (V grep `DiningFixtures` : seulement son propre fichier). Dépend de `SocleFixtures`.
- Il n'existe **aucune** fixture Lodging ni Project (V : pas de `DataFixtures` dans ces dossiers).
- `InstallPlatformCommand` / `ProvisioningService` : ne citent aucune des trois permissions ni capacités (V grep). **Mais** `ProvisioningService.php:140-142` active les capacités des abonnements via `Fonctionnalites::definir()` → exception si un abonnement garde `lodging`/`dining`/`project` (voir §3.3). Les tests `tests/Subscription/Integration/ProvisioningServiceTest.php`, `TrialFunnelTest.php`, `SubscriptionFunnelTest.php` ne citent pas ces codes (V grep).
- Rôles modèles qui portent ces permissions : `Administrateur groupe` et `Responsable de site` (migrations, par nom) ; `Administrateur groupe` aussi par `DiningFixtures`. Le modèle `Administrateur d'établissement` utilise le joker et n'est pas concerné.
- `app/config/reference.php` : régénéré par la suite de tests (CLAUDE.md) ; V : aucune occurrence des trois noms dedans (`grep -c` = 0). Rien à faire sauf `git checkout --` avant commit.

## 9. Synthèse

### 9.1 Taille du retrait (V sauf mention)
- Suppression pure : `src/Project` + `Lodging` + `Dining` = 31 fichiers / 2839 lignes ; `tests/Dining` + `tests/Lodging` = 6 fichiers / 602 lignes ; `frontend/src/pages/Projets.jsx` = 458 lignes. Total ≈ 38 fichiers, ≈ 3900 lignes supprimées.
- Modifications : ~12 fichiers PHP (enums, config d'activités, catalogue, `api_platform.yaml`, `Utilisateur.php`, 4 tests, commentaires), ~7 fichiers front (App, AppShell, EditeurApp, moduleMenu, Icon, client.js, Parametres), 4 lignes de base `bin/` + 1 ligne de base front (`--geler`), docs : CLAUDE.md, CARTE-MODULES, CODEOWNERS, DECISIONS (nouvelle entrée), 1 spec à marquer abandonnée.
- Lot 2 : 1 migration neuve (DROP de 4 tables, DELETE de 7 permissions + rattachements, purge des lignes d'activation, éventuellement options/items d'abonnement).

### 9.2 Risques
1. **Données orphelines qui cassent à l'exécution** (V) : `website_trade_activity` (`ValueError` Doctrine à l'hydratation si `lodging`/`dining` y est), provisionnement d'abonnements (`definir()` lève), et **ré-ouverture de vente** (`peutServir === false` devient faux quand `trouve()` rend `null` : `OfferCatalog:64`, `SubscriptionInvoicer:156,237`).
2. **Liste `mapping.paths` fail-hard** : retrait de la ligne `Project/Entity` dans le même commit (V).
3. **Reclassement de Stay** si l'activité `Lodging` disparaît (V : test d'union rouge sinon).
4. **Front et serveur Project dans le même lot** (garde `appelsSansServeur`, V).
5. **Migrations immuables** : on ne supprime ni n'édite les 4 anciennes ; la base neuve crée puis supprime les tables (V garde n°50). Le garde n°13 exige `@drop-voulu`.
6. **Dining potentiellement porteur de données comptables** (additions réglées) : conservation à décider avant DROP (U, dépend du contenu réel).
7. **Tests qui cassent** : `ModuleGuardCoverageTest:78`, `EditorTradeApiTest:116`, `ActivityCapabilitiesTest` (selon le choix sur Stay) (V). Marge du seuil `>=200` routes non mesurée (U).
8. **Garde-fou `modules-non-servables`** : comportement quand le dossier a disparu non lu (U).
9. D133 dit « rien n'est effacé » : le retrait définitif est la décision qui le remplace sur ces trois modules.

### 9.3 Ordre recommandé des lots
- **Lot 0 (diagnostic, sans code)** : compter les lignes réelles en préprod (et prod si elle existe) dans `project_*`, `dining_*`, `fonctionnalite_etablissement` (`capacite_code IN (…)`), `subscription_plan_option`, `subscription_item`, `subscription_plan` (JSON), `website_trade_activity` (`activity IN ('lodging','dining')`), `sec_role_permission` des 7 permissions.
- **Lot 1 (code)** : supprimer les 3 dossiers, leurs tests, la ligne `api_platform.yaml`, l'écran + client API + menus Project, les cas enum, descripteurs et classements, les lignes de base, les docs ; **y compris** une migration de données légère (Lot 1 inclut `DELETE` des lignes d'activation/options pour ces 3 codes et `DELETE`/migration de `website_trade_activity` pour `lodging`/`dining`, déployée **avant ou avec** le code). Pourquoi : retirer les cas d'enum tant que des lignes restent casse l'éditeur de métiers (V) et rouvre la vente (V). Les tables et permissions peuvent rester un temps (elles ne sont plus mappées : le garde-fou de dérive de schéma et `doctrine:schema:update` les verront comme « à supprimer » — U à mesurer ; c'est le seul point qui pousse à fusionner les lots 1 et 2).
- **Lot 2 (base)** : migration manuelle `@drop-voulu` : `DROP` des 4 tables (ordre §3.1), `DELETE` `sec_role_permission` puis `sec_permission` pour `lodging` et `dining` (reprise des `down()` des deux migrations de permissions). Vérifier l'absence de dérive après.
- Alternative si Maxime veut un seul chemin sûr : lot 1' = purge des données d'activation (migration), lot 1'' = code, lot 2 = DROP.

### 9.4 Questions ouvertes pour Maxime (une à la fois, à choix multiple)
1. **Stay sans activité Lodging** : (a) supprimer l'activité `Lodging` de `EstablishmentActivity` et classer `Stay` « règle propre » (jamais suggéré, activable à la main) ; (b) garder l'activité `Lodging` pour porter Stay (« Hébergement/camping ») et ne retirer que la capacité `Lodging` ; (c) autre rattachement. Cela change aussi « les neuf activités de D15 » (message d'erreur public, `EditorTradeApiTest`). Même question pour `Dining` : l'activité « Restauration » disparaît-elle (D15) ?
2. **Données** : s'il existe des lignes (additions, projets, activations, options vendues, abonnés), on les supprime sans archive, on les exporte d'abord, ou on bloque le retrait ? (dépend du Lot 0)
3. **Un ou deux lots pour les données d'activation** : accepte-t-on de purger `subscription_plan_option`/`subscription_item` des 3 codes (perte de l'historique de prix figés pour d'éventuels abonnés) ou conserve-t-on une liste « codes retirés » pour que la facturation continue à les ignorer ?
4. **CLAUDE.md:7** : reformuler « à venir camping/hôtel/restauration » en gardant camping (Stay) seul, ou retirer toute mention d'extension ?
5. **Reservation** (réservation par type, affectation différée, `unitesConsommees`, jauge à deux niveaux, D16) : ces capacités génériques restent-elles (recommandé : oui, ce n'est pas du code Lodging) ?
6. **Legal** (`SalesActivity::Accommodation/Catering`, `MentionsLegales.jsx:32,36`) : conservé ? (régimes de rétractation, indépendants du module)
7. **`features/restauration-en-salle`** : marquer « ABANDONNÉE » dans le fichier (append-only) plutôt que supprimer ?
8. **Décision** : un nouveau D139 « Retrait définitif de Project, Lodging, Dining (remplace D133 sur ces trois modules ; D15/D16 amendées) » sera-t-il rédigé par l'équipe ou par Maxime ?
9. **Project** : l'écran n'utilise que des droits du cœur (`personnel.*`, `organisation.gerer`) : aucune permission à retirer, confirmé ; mais l'entrée de menu « Projets » et les tables de données y sont-elles bien à supprimer sans reprise vers `Crm`/`Personnel` ?

## 10. UNVERIFIED consolidés (à lever avant la spec)
- Contenu réel des tables et colonnes listées en §3 (préprod/prod).
- Ordre migration/déploiement exact (`infra/deploy-preprod.sh` non lu).
- Comportement de `garde-fou-modules-non-servables.php`, `verifier-derive-schema.sh`, `garde-fou-drop-migrations.php` (plafond 10, annotation) face à la disparition/drop : non lus en entier.
- Marges des seuils de `ModuleGuardCoverageTest` (`>=200` routes, `>=7` collections) après retrait de 10 opérations.
- Aucun test PHP ni node lancé (pas de vendor dans le worktree) : les « casse / ne casse pas » de §2 sont issus de lecture.
- Lignes restantes des tables de libellés `Parametres.jsx` autour de la ligne 1883 (autres entrées `project`, `stay`, `dining`).

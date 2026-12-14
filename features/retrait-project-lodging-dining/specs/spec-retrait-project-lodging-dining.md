# Spec — retrait-project-lodging-dining

**Statut :** en revue (CP-1 à valider par Maxime)
**Auteur :** Claude Code, sur décisions de Maxime du 14/12/2026
**Date :** 2026-12-14
**Faits :** `refs/faits-existant.md` (inventaire du 14/12/2026, sur `main` après #384)

## Contexte & problème

Le recentrage (D133, 20/10/2026) a éteint en préprod seize modules « masqués » en promettant que rien n'était
effacé. Trois d'entre eux n'ont pas d'avenir dans le produit : **Project** (projets et tâches internes),
**Lodging** (hôtellerie) et **Dining** (restauration en salle). Maxime décide le 14/12/2026 de les
**abandonner définitivement** : leur code, leurs tables, leurs permissions et toute annonce de ces périmètres
disparaissent. Ce retrait déroge à D133 sur ces trois modules et amende D15 (les activités) et D16
(l'hébergement en couche mince).

Ce que l'inventaire établit (VERIFIED, `refs/faits-existant.md`) :
- **Lodging** : manifeste et 4 classes de domaine ; aucune table, aucune route, aucun écran.
- **Dining** : 2 entités (`dining_order`, `dining_order_line`), aucune route exposée, aucun écran.
- **Project** : 2 entités (`project_project`, `project_task`), 10 opérations API (gardées par `personnel.*` et
  `organisation.gerer`), un écran « Projets ». Aucune permission `project.*` n'existe.
- Aucune table d'un autre module ne pointe vers ces 4 tables ; aucune classe de ces modules n'est importée ailleurs.
- **Le piège** : retirer les cas d'enum (`CapaciteCode`, `EstablishmentActivity`) alors que la base cite encore
  ces codes rend les options d'abonnement de ces modules à nouveau vendables et facturables, fait échouer le
  provisionnement d'un abonnement qui les porte, et casse l'hydratation de `website_trade_activity`. La purge des
  données et le retrait du code vont donc **ensemble**.
- Stay (camping) ne dépend ni de Lodging ni de Dining, sauf par l'activité « Hébergement » qui le propose.

## Objectifs (Goals)

- **G-1 — Code retiré.** Les dossiers `app/src/Project`, `app/src/Lodging`, `app/src/Dining`, leurs tests, leurs
  fixtures et la ligne `src/Project/Entity` d'`api_platform.yaml` disparaissent. Aucune référence par namespace
  ni par valeur (`'project'`, `'lodging'`, `'dining'`, `lodging.*`, `dining.*`) ne subsiste dans `app/`, hors
  migrations historiques (immuables).
- **G-2 — Capacités retirées.** Les cas `Project`, `Lodging`, `Dining` de `CapaciteCode` disparaissent, avec leurs
  descripteurs et classements (`ActivityCapabilities`, `CatalogueCapacites`, `ModuleGuard`).
- **G-3 — Activités retirées.** Les activités d'établissement **« Hébergement » et « Restauration »** disparaissent
  de `EstablishmentActivity` (décision de Maxime). Stay ne se propose plus par une activité : il reste une capacité
  qu'on active à l'écran des fonctionnalités, comme un module sans activité.
- **G-4 — Écran Projets retiré.** Page, entrée de menu (`AppShell`, `EditeurApp`), routage, icône, table de menu et
  appels API du front ; le libellé `lodging` de `Parametres.jsx`. Serveur et front de Project partent ensemble.
- **G-5 — Données purgées, sans archive** (décision de Maxime), par une migration écrite à la main, dans la même
  livraison que le code :
  - lignes d'activation `fonctionnalite_etablissement` des trois codes ;
  - options et abonnements : `subscription_plan_option`, `subscription_item`, et les trois codes retirés du JSON
    `subscription_plan.included_capabilities` (décision « purger ») ;
  - activités `website_trade_activity` « Hébergement » et « Restauration » ;
  - permissions `lodging.read`, `lodging.write`, `lodging.manage_rates`, `dining.read`, `dining.write`,
    `dining.fire`, `dining.void` et leurs attributions de rôles ;
  - tables `project_task`, `project_project`, `dining_order_line`, `dining_order` supprimées (dans cet ordre),
    marquées `@drop-voulu` pour le garde-fou des DROP.
  Requêtes paramétrées ; aucune dérive après `doctrine:schema:update --dump-sql`.
- **G-6 — Garde-fous regelés.** Les lignes de base qui citent ces modules (`modules-non-servables`,
  `post-sans-suppression`, `espacement-en-ligne`, relevé de l'écart client/serveur) sont mises à jour ; les tests
  transverses qui les énumèrent (`ModuleGuardCoverageTest`, `EditorTradeApiTest`, `ActivityCapabilitiesTest`) sont
  ajustés, pas désactivés.
- **G-7 — Gouvernance et docs.**
  - `CLAUDE.md` : la liste des verticales s'arrête à « sport/fitness », **sans extension annoncée**.
  - `COORDINATION/CARTE-MODULES.md` et `.github/CODEOWNERS` : entrées retirées.
  - `features/restauration-en-salle` marquée « ABANDONNÉE (14/12/2026, D-retrait) », pas supprimée.
  - Nouvelle décision dans `DECISIONS.md` (numéro libre au moment du commit, D140 au moins : D134 à D139 sont pris
    sur des branches ouvertes) : retrait définitif, déroge à D133 pour ces trois modules, amende D15 et D16, avec
    ses contreparties. Numéro figé dans la ligne de base.

## Hors périmètre

- **Stay (camping)** reste, entier.
- Les **capacités génériques de réservation** (affectation différée, unités consommées, jauge à deux niveaux)
  restent : d'autres modules s'en servent.
- **Legal** garde ses régimes `SalesActivity::Accommodation` et `Catering` (règles de rétractation génériques).
- Les **migrations historiques** qui ont créé ces tables et permissions ne sont ni modifiées ni supprimées.
- Les **autres modules masqués** de D133 ne sont pas touchés.
- Aucun export ni archive des données supprimées (décision de Maxime) ; seule la sauvegarde habituelle de la base
  en garde trace.

## Parcours utilisateur / UX

- L'entrée « Projets » disparaît du menu de l'application et de l'éditeur ; son URL rend la page introuvable.
- Les activités « Hébergement » et « Restauration » disparaissent de l'éditeur des métiers.
- Les options « Hébergement », « Restauration » et « Projets » disparaissent du catalogue des abonnements et des
  factures à venir.

## Contraintes & décisions techniques connues

- Migration écrite à la main (CLAUDE.md), `--dump-sql` avant et après ; `@drop-voulu` sur les DROP.
- La purge précède ou accompagne le retrait des enums, jamais l'inverse (piège établi par l'inventaire).
- Zone sensible (base, permissions, facturation) : `relecteur` + `security-reviewer` + `architecte-donnees` en
  mode adversarial avant commit.
- Suite PHP complète avant de rendre ; la CI ne la lance pas.

## Points UNVERIFIED

- [x] Contenu réel des tables en préprod et prod : **non mesuré, non bloquant** — Maxime choisit de supprimer sans
  archive (14/12/2026). Le comptage reste souhaitable au déploiement, pour le noter.
- [ ] Ordre migration / déploiement de `infra/deploy-preprod.sh` (la migration doit passer avant le nouveau code
  servi) : à vérifier au plan, non bloquant pour CP-1.
- [ ] Marge de `ModuleGuardCoverageTest` (≥ 200 routes) après le retrait des 10 opérations de Project : à mesurer
  au plan.

## Critères d'acceptation

- G-1 : `git grep` des trois namespaces et des valeurs `project`/`lodging`/`dining` (capacités, permissions) dans
  `app/src`, `app/config`, `app/tests`, `frontend/src` ne rend que des occurrences justifiées (migrations
  historiques, Legal, mots courants), avec un témoin positif : la même recherche sur `main` en trouve.
- G-2/G-3 : tests unitaires des enums et d'`ActivityCapabilities` à jour ; un test vérifie que Stay reste activable.
- G-4 : build front vert ; le garde-fou d'écart client/serveur ne voit aucun appel vers une route disparue.
- G-5 : test de migration sur une base qui contient une ligne de chaque sorte (activation, option, item, JSON
  inclus, activité, permission accordée, ligne de table) : après migration, tout a disparu, les autres codes sont
  intacts (témoin), et le provisionnement d'un abonnement réussit.
- G-6 : `./bin/garde-fous.sh` sans nouvel échec (hors les échecs d'environnement connus) ; CI verte.
- G-7 : la décision est figée ; `CLAUDE.md`, la carte des modules et `CODEOWNERS` ne citent plus ces modules.

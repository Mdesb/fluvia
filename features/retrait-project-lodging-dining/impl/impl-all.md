# Suivi d'implémentation — <nom-fonctionnalite>

**État :** build <!-- discovery → spec → plan → build → review → done -->
**Branche :** feature/<nom>
**Spec :** features/<nom>/specs/spec-<nom>.md
**Plan :** features/<nom>/plans/plan-<nom>.md

## Checkpoints

- [x] **CP-1** — spec validée par l'humain (14/12/2026, Maxime)
- [x] **CP-2** — plan validé par l'humain (date + qui) — porte automatique : plan du 14/12/2026, fiches à produire : aucune.
- [ ] **CP-3** — revue avant merge (date + qui)

## Étapes (reprises du plan)

<!-- Coche au fur et à mesure. Ne modifie jamais une étape déjà « fait » : crée une nouvelle étape. -->

- [x] Étape 1 — Migration de purge et de DROP `Version20261214100000` (couvre G-5)
- [x] Étape 2 — `RetraitModulesMigrationTest` (couvre G-5)
- [x] Étape 3 — Retrait de Project, serveur et écran (G-1, G-2, G-4, G-6) — non commitée

## Journal de Session

<!-- Décisions prises en cours de route, écarts constatés, changements d'avis. Append-only. -->

- 14/12/2026, étapes 1-2 (non commitées, revue adversariale `architecte-donnees`/`security-reviewer` à faire avant commit). Migration `app/migrations/Version20261214100000.php` (écrite à la main, `@drop-voulu` en docblock de classe, plafond 10 inchangé), test `app/tests/Fonctionnalite/Api/RetraitModulesMigrationTest.php` : 3 tests, 67 assertions, verts ; mutation (retrait de `dining` des codes purgés) détectée.
- Écart : le test étend `App\Tests\Fonctionnalite\FonctionnaliteApiTestCase` (le fichier est dans `tests/Fonctionnalite/`, pas `Api/`). Le test fait « table rase » des catégories qu'il mesure avant de poser ses lignes (les fixtures y posent déjà des activations). Les 4 tables sont recréées (DDL des migrations d'origine) puis supprimées en `tearDown`.
- Écart : mesure « avant » de `doctrine:schema:update --dump-sql` non consignée (la base de test est bâtie depuis le mapping, donc sans dérive par construction) ; la mesure utile est `bin/verifier-derive-schema.sh` à l'étape 8.
- `./bin/garde-fous.sh` sur cette machine : 3 échecs sur 57, tous d'environnement (PHP hôte 8.3.6 : « Manifeste vs catalogue » exige PHP >= 8.4.1, « Appels du frontal dans le vide » ne peut pas lire `debug:router` sans vendor/console hôte, « Filtres déclarés » n'a contrôlé aucune propriété) ; à relancer dans un environnement PHP 8.4.
- 14/12/2026, étape 3 (non commitée). Suppression de `app/src/Project/` (8 fichiers) et `Projets.jsx` ; 26 fichiers, +18 / -1371. Suites : `tests/Fonctionnalite tests/Platform tests/Subscription tests/Website tests/FixturesIdempotentesTest.php` 399 OK ; `tests/Crm tests/Securite` + migration 206 OK ; build Vite, `npm run verifier`, icônes du menu, `node --test src/components/*.test.js` (17) verts. `ModuleGuardCoverageTest` : mesure réelle 301 routes de modules masqués (seuil 200 inchangé), contre « > 400 » estimé au plan (D-6) : l'estimation statique comptait trop large, le seuil tient avec 101 de marge.
- Écart au plan (lignes de base) : `garde-fou-ecart --geler` et les `--sceller` de `espacement-en-ligne` / `post-sans-suppression` ne sont PAS passés tels quels : les trois lignes de base étaient déjà périmées sur `main` (écart : 501 inatteignables au HEAD de l'étape 2 contre 521 gelé ; espacement : 657 mesuré contre 678 ; post-sans-suppression : entrées Membership/Musee/Reporting déplacées), donc les commandes auraient embarqué la dérive d'autres chantiers. Retraits à la main, limités à Project : `Project/Entity/Project.php` (post-sans-suppression), `pages/Projets.jsx: 18` + plafond 678 -> 660 (somme des entrées, espacement). Écart : non regelé (498 mesuré, plafond 521 conservé, vert avec 23 de marge ; Project fait passer 501 -> 498).
- `./bin/garde-fous.sh` : 3 échecs sur 62, nommés : « Manifeste vs catalogue (RG-PLAT-06) », « Filtres déclarés », « Appels du frontal dans le vide (n°33) » (instrument mort, 0 route lue) ; tous dus au PHP 8.3.6 de l'hôte, aucun nouveau. « Capacités de module (n°41) » vert (33 capacités = 34 - 1). `garde-fou-vacuite-tests` vert (dette 45, plafond 46).
- Hors liste du plan, laissé : commentaires citant `Project` dans `Crm/Enum/ActivityType.php`, `Crm/State/FollowUpProvider.php`, `tests/Crm/Api/RelanceTest.php`, `ModuleGuardCoverageTest.php:72` ; `AppShell.jsx: 1` dans la ligne de base d'espacement (entrée peut-être orpheline, plafond non recalculé) ; clé `projects` dans `parPrefixe` d'`ecart.ligne-de-base.json` -> à l'étape 6 / au prochain regel de l'écart.

## Journal de Rétropropagation

<!-- Rempli par /verifier-specs : date, écart trouvé, décision prise, fichier spec modifié. -->
- Revue adversariale étapes 1-2 (14/12/2026, architecte-donnees + security-reviewer) : aucun critique. Corrigé : le `tearDown` du test laissait la base sans les 4 tables pour la suite du processus (`FixturesIdempotentesTest` rouge en `--order-by=reverse`, mesuré) → il recrée les tables tant que les entités sont mappées ; la réécriture de `included_capabilities` ignore casse et espaces comme la collation des DELETE (témoin ` Dining `). Mesuré : migration + `tests/Dining` + fixtures en ordre inverse, 23 OK ; `tests/Fonctionnalite` + `tests/Subscription` + `tests/Dining` + fixtures, 218 OK.
- Noté, non corrigé : `atz_operation_sensible.module_action` n'est pas purgée (aucun code n'en crée pour ces modules, pas de clé étrangère) ; l'étape 2 ne doit pas être déployée sans l'étape 4 (même PR) ; un abonnement en cours perd la ligne retirée dès le mois non encore facturé, les factures émises ne bougent pas.
- Revue adversariale étape 3 (relecteur, 14/12/2026) : aucun bloquant. Corrigé : commentaire orphelin d'`AppShell.jsx` sur les projets. Reportés à l'étape 6 : commentaires qui citent Project dans `Crm/Enum/ActivityType.php`, `Crm/State/FollowUpProvider.php`, `tests/Crm/Api/RelanceTest.php`, `ModuleGuardCoverageTest.php:72`, `Liste.jsx` (« l'assigné d'une tâche »). Écart assumé : `ecart.ligne-de-base.json` non regelé (son relevé était déjà périmé par d'autres chantiers sur main : `--geler` aurait embarqué leur dérive) ; plafond 521 gardé, mesure 498. Constat préexistant : un hash d'onglet inconnu (`#projets`, puis `#hebergement`…) ouvre une zone vide, sans repli sur la caisse — à traiter à l'étape 4 ou à signaler. Le garde-fou n°33 (appels du frontal vers une route disparue) reste à relancer en PHP 8.4 avant CP-3.

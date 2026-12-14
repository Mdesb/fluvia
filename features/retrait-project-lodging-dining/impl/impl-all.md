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

## Journal de Session

<!-- Décisions prises en cours de route, écarts constatés, changements d'avis. Append-only. -->

- 14/12/2026, étapes 1-2 (non commitées, revue adversariale `architecte-donnees`/`security-reviewer` à faire avant commit). Migration `app/migrations/Version20261214100000.php` (écrite à la main, `@drop-voulu` en docblock de classe, plafond 10 inchangé), test `app/tests/Fonctionnalite/Api/RetraitModulesMigrationTest.php` : 3 tests, 67 assertions, verts ; mutation (retrait de `dining` des codes purgés) détectée.
- Écart : le test étend `App\Tests\Fonctionnalite\FonctionnaliteApiTestCase` (le fichier est dans `tests/Fonctionnalite/`, pas `Api/`). Le test fait « table rase » des catégories qu'il mesure avant de poser ses lignes (les fixtures y posent déjà des activations). Les 4 tables sont recréées (DDL des migrations d'origine) puis supprimées en `tearDown`.
- Écart : mesure « avant » de `doctrine:schema:update --dump-sql` non consignée (la base de test est bâtie depuis le mapping, donc sans dérive par construction) ; la mesure utile est `bin/verifier-derive-schema.sh` à l'étape 8.
- `./bin/garde-fous.sh` sur cette machine : 3 échecs sur 57, tous d'environnement (PHP hôte 8.3.6 : « Manifeste vs catalogue » exige PHP >= 8.4.1, « Appels du frontal dans le vide » ne peut pas lire `debug:router` sans vendor/console hôte, « Filtres déclarés » n'a contrôlé aucune propriété) ; à relancer dans un environnement PHP 8.4.

## Journal de Rétropropagation

<!-- Rempli par /verifier-specs : date, écart trouvé, décision prise, fichier spec modifié. -->
- Revue adversariale étapes 1-2 (14/12/2026, architecte-donnees + security-reviewer) : aucun critique. Corrigé : le `tearDown` du test laissait la base sans les 4 tables pour la suite du processus (`FixturesIdempotentesTest` rouge en `--order-by=reverse`, mesuré) → il recrée les tables tant que les entités sont mappées ; la réécriture de `included_capabilities` ignore casse et espaces comme la collation des DELETE (témoin ` Dining `). Mesuré : migration + `tests/Dining` + fixtures en ordre inverse, 23 OK ; `tests/Fonctionnalite` + `tests/Subscription` + `tests/Dining` + fixtures, 218 OK.
- Noté, non corrigé : `atz_operation_sensible.module_action` n'est pas purgée (aucun code n'en crée pour ces modules, pas de clé étrangère) ; l'étape 2 ne doit pas être déployée sans l'étape 4 (même PR) ; un abonnement en cours perd la ligne retirée dès le mois non encore facturé, les factures émises ne bougent pas.

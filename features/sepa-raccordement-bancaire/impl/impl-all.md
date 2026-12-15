# Suivi d'implémentation — sepa-raccordement-bancaire

**État :** build <!-- discovery → spec → plan → build → review → done -->
**Branche :** feature/sepa-raccordement-bancaire
**Spec :** features/sepa-raccordement-bancaire/specs/spec-sepa-raccordement-bancaire.md
**Plan :** features/sepa-raccordement-bancaire/plans/plan-sepa-raccordement-bancaire.md

## Checkpoints

- [x] **CP-1** — spec validée par l'humain (15/12/2026, Maxime) ; U-1/U-2 avant le plan du lot 2, U-3 par l'architecte avant le plan du lot 1
- [x] **CP-2** — porte automatique : plan du lot 1 du 15/12/2026 (19 étapes, 5 migrations), questions Q-A à Q-D tranchées par Maxime ; fiches à produire : ISO 20022 pain.002/camt.054 (conditionne les étapes 11-13) et une précision php-8.4 (DOMDocument sans entités ni réseau)
- [ ] **CP-3** — revue avant merge (date + qui)

## Étapes (reprises du plan)

<!-- Coche au fur et à mesure. Ne modifie jamais une étape déjà « fait » : crée une nouvelle étape. -->

- [ ] Étape 1 — <objectif> (couvre G-…)
- [ ] Étape 2 — <objectif> (couvre G-…)

## Journal de Session

<!-- Décisions prises en cours de route, écarts constatés, changements d'avis. Append-only. -->
- 15/12/2026, étapes 0 et 1. Étape 0 : D141 consignée (D139 laissée à la PR #385, dernière sur main : D140), figée dans `bin/decisions.ligne-de-base.json` (garde-fou n°46 vert) : D112 levée pour le raccordement SEPA seul (le bouchon carte reste), U-3 tranché (extourne, pas d'avoir), états P1, encaissement à la confirmation, réglage de recouvrement de l'établissement qui l'emporte avec défaut « après 1er échec », reprise des remises `transmise`. Étape 1 : `StatutRemiseSepa` étendu, `SepaLineStatus` (nouveau), `StatutEcheanceSepa::Transmise`, colonnes de `sepa_remise` et `sepa_ligne_remise`, migration M1 `Version20261216090000`, test `StatutsRemiseMigrationTest` (32 assertions). `tests/Sepa` 86, `tests/Sport` 109, `tests/Membership` 41, `tests/Facturation` 128 verts. Dérive de schéma (copie du script à `memory_limit=1G`, l'original meurt à 128 Mo) : 132 instructions, identique à main, aucune sur `sepa*`.
- Écarts : l'enum de ligne s'appelle `SepaLineStatus` (D5, garde-fou de nommage anglais) ; `down()` remet aussi les statuts de remise aux anciennes valeurs (sans quoi `down()`/`up()` perdait la reprise) ; FK et index de `validee_par_id` aux noms de Doctrine (sinon dérive) ; `reprise_historique TINYINT` comme émis par Doctrine.
- Étape 0, préprod (déduction, pas mesure) : `SEPA_TRANSMISSION_SIMULEE` absent d'`infra/`, le stub collecteur lève un 503 en préprod et en prod, donc aucune remise n'a pu y être réellement transmise. Requêtes en lecture seule à lancer par Maxime sur le VPS (préprod, et prod si elle existe) : (1) `SELECT statut, COUNT(*), SUM(reference_transmission LIKE 'SIMULATION-%') FROM sepa_remise GROUP BY statut;` (2) `SELECT COUNT(*) FROM sepa_rejet j JOIN sepa_ligne_remise l ON l.id=j.ligne_id JOIN sepa_remise r ON r.id=l.remise_id WHERE r.statut='transmise';` (3) `SELECT COUNT(*) FROM sepa_remise WHERE statut='generee' AND contenu_xml IS NOT NULL;`. Une remise `transmise` dont la référence ne commence pas par `SIMULATION-` impose l'arrêt avant tout déploiement.
- Ne pas déployer M1 seule : tant que l'étape 5 n'est pas faite, `GenerationRemiseHandler` passe encore les remises à `transmise` à la génération. `PaymentScheduleCalculator.php:93` filtre sur `Transmise` : à relire à l'étape 5.
- Revue adversariale `architecte-donnees` des étapes 0-1 (15/12/2026) : NEEDS FIXES, corrigé. B1 (bloquant) : `PaymentScheduleCalculator` excluait seulement `transmise` ; les remises reprises en `confirmee` (encaissement déjà au grand livre), `annulee` et `echec_envoi` seraient entrées au prévisionnel (double comptage) -> il exclut maintenant `confirmee`, `annulee`, `echec_envoi` ; test `PaymentScheduleProviderTest::testSeulesLesRemisesNonEncaisseesEntrentAuPrevisionnel`, vérifié rouge sur l'ancien filtre. C2 : badge `confirmee` en `good`, `transmise` en `warn` (`PrelevementsSepa.jsx`), libellé `echec_envoi` ajouté à `vocabulaire.js`. C4 : M1 prend la plus ancienne `date_rejet` de la ligne pour `rejetee_le` et remet `confirmee_le` à NULL ; le passage à `rejetee` vaut pour toute ligne qui a un rejet, reprise ou non. C5 : test de migration sous `finally` (le harnais TRUNCATE les données mais ne remet jamais le DDL), témoin sur les échéances, mapping de `down()` testé pour `validee`, `echec_envoi`, `annulee`. C3 : `down()` documenté sûr seulement avant l'étape 5. Consignés sans code : C1 (M1 jamais déployée seule avant l'étape 5), C6 (DDL MariaDB non transactionnel : une migration interrompue ne se rejoue pas telle quelle).
- Mesures après correctifs : `tests/Sepa` 86, `tests/Finance` 140, `tests/Sport` 109, migration + prévisionnel 4 tests / 56 assertions, vacuité et drop-migrations verts, build Vite vert ; garde-fous 3/62 (PHP 8.3, connus). Piège : le garde-fou n°16 lit mal un objet dans un `className` en gabarit, écrire des ternaires.

## Journal de Rétropropagation

<!-- Rempli par /verifier-specs : date, écart trouvé, décision prise, fichier spec modifié. -->
- 14/12/2026, découverte Q1 (Maxime) : voie « les deux selon l'exploitant » — un prestataire de prélèvement pour les exploitants privés, la banque (ou le circuit du Trésor public) pour les régies. D112 considérée levée par la demande de Maxime du 14/12 (à consigner dans la spec et en décision).
- 14/12/2026, découverte Q2 (Maxime) : les deux voies (prestataire privé, banque/Trésor régies) construites en parallèle, sur un socle commun (cycle des états, rejets, encaissement à la confirmation).
- 14/12/2026, découverte Q3 (Maxime) : pas de prestataire unique. « Selon le client, il faut pouvoir raccorder ça, et possiblement avec sa banque » : le raccordement se choisit par exploitant (établissement), parmi plusieurs connecteurs (prestataires ou banque de l'exploitant). Conséquence : architecture à connecteurs configurables par établissement, derrière les ports CollecteurSepaInterface / RetourSepaInterface.
- 14/12/2026, découverte Q4 (Maxime) : premier lot = les quatre connecteurs : banque en EBICS, un prestataire (à choisir après comparaison sur documentations officielles), import/export de fichiers (pain.008 sortant, pain.002/camt.054 entrant), circuit du Trésor public pour les régies (existence et forme à vérifier).
- 14/12/2026, découverte Q5 (Maxime) : à un rejet, l'abonnement passe « impayé » et l'accès est bloqué immédiatement, jusqu'à régularisation à l'accueil.
- 14/12/2026, découverte Q6 (Maxime) : remise préparée automatiquement à la date de prélèvement de l'établissement, validée par l'exploitant en un clic avant envoi ; alerte si non validée à J-1.
- 14/12/2026, découverte Q7 (Maxime) : premier prestataire = Stripe (Connect, direct charges, ICS et mandats de l'exploitant conservés). À faire confirmer par Stripe avant CP-1 ou en UNVERIFIED de la spec : import de mandats sur compte connecté avec ICS propre, entité et régulateur en France, éligibilité des régies.
- 14/12/2026, découverte Q8 (Maxime) : régies = connecteur fichiers (Fluvia produit le pain.008, le régisseur le dépose à la DGFiP, importe pain.002/camt.054 dans Fluvia qui applique les rejets) ; EBICS si la régie a un compte dans une banque classique. « Circuit du Trésor public » automatique abandonné : aucun canal automatisé ni environnement de test trouvé.
- 14/12/2026, découverte Q9 (Maxime) : monter Fluvia en PHP 8.5 pour utiliser ebics-api/ebics-client-php >= 3.1 (exige php ^8.5). Montée de version = chantier séparé, préalable au lot EBICS.
- 14/12/2026 : chantier séparé #396 ouvert (montée PHP 8.5, préalable au lot EBICS). Spec rédigée, en revue pour CP-1 (3 UNVERIFIED bloquants : import de mandats Stripe sur compte connecté, entité Stripe France, NF525 et extourne).
- 15/12/2026, questions du plan (Maxime) : Q-A confirmation de l'encaissement à la main par l'exploitant (relevé vu), un camt.054 qui contient les crédits confirme seul, pas de confirmation automatique par délai ; Q-B deux gestes pour le connecteur fichiers, « Valider » puis « J'ai déposé le fichier » ; Q-C le réglage de recouvrement de l'établissement l'emporte, son défaut passe à « coupure immédiate » pour un rejet SEPA (la décision Q5 devient le défaut, l'exploitant peut choisir d'attendre) ; Q-D rejet hors abonnement (no-show, repli carte) = impayé seul, aucun accès coupé au lot 1. Q-E reste UNVERIFIED (crédits dans le camt.054 RDD, à demander à la banque d'un exploitant pilote).

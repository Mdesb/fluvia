# Suivi d'implémentation — sepa-raccordement-bancaire

**État :** discovery <!-- discovery → spec → plan → build → review → done -->
**Branche :** feature/sepa-raccordement-bancaire
**Spec :** features/sepa-raccordement-bancaire/specs/spec-sepa-raccordement-bancaire.md
**Plan :** features/sepa-raccordement-bancaire/plans/plan-sepa-raccordement-bancaire.md

## Checkpoints

- [ ] **CP-1** — spec validée par l'humain (date + qui)
- [ ] **CP-2** — plan validé par l'humain (date + qui)
- [ ] **CP-3** — revue avant merge (date + qui)

## Étapes (reprises du plan)

<!-- Coche au fur et à mesure. Ne modifie jamais une étape déjà « fait » : crée une nouvelle étape. -->

- [ ] Étape 1 — <objectif> (couvre G-…)
- [ ] Étape 2 — <objectif> (couvre G-…)

## Journal de Session

<!-- Décisions prises en cours de route, écarts constatés, changements d'avis. Append-only. -->

## Journal de Rétropropagation

<!-- Rempli par /verifier-specs : date, écart trouvé, décision prise, fichier spec modifié. -->
- 14/12/2026, découverte Q1 (Maxime) : voie « les deux selon l'exploitant » — un prestataire de prélèvement pour les exploitants privés, la banque (ou le circuit du Trésor public) pour les régies. D112 considérée levée par la demande de Maxime du 14/12 (à consigner dans la spec et en décision).
- 14/12/2026, découverte Q2 (Maxime) : les deux voies (prestataire privé, banque/Trésor régies) construites en parallèle, sur un socle commun (cycle des états, rejets, encaissement à la confirmation).
- 14/12/2026, découverte Q3 (Maxime) : pas de prestataire unique. « Selon le client, il faut pouvoir raccorder ça, et possiblement avec sa banque » : le raccordement se choisit par exploitant (établissement), parmi plusieurs connecteurs (prestataires ou banque de l'exploitant). Conséquence : architecture à connecteurs configurables par établissement, derrière les ports CollecteurSepaInterface / RetourSepaInterface.
- 14/12/2026, découverte Q4 (Maxime) : premier lot = les quatre connecteurs : banque en EBICS, un prestataire (à choisir après comparaison sur documentations officielles), import/export de fichiers (pain.008 sortant, pain.002/camt.054 entrant), circuit du Trésor public pour les régies (existence et forme à vérifier).
- 14/12/2026, découverte Q5 (Maxime) : à un rejet, l'abonnement passe « impayé » et l'accès est bloqué immédiatement, jusqu'à régularisation à l'accueil.
- 14/12/2026, découverte Q6 (Maxime) : remise préparée automatiquement à la date de prélèvement de l'établissement, validée par l'exploitant en un clic avant envoi ; alerte si non validée à J-1.

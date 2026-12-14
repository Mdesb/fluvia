# Faits sur l'existant — sepa-raccordement-bancaire (Issue #387)

Base : worktree sepa-reel, HEAD 0637e752. Chemins relatifs au dépôt. V = VERIFIED (lu), U = UNVERIFIED.

## 1. Chaîne actuelle
- V Échéancier : `Membership/Entity/EcheanceSepa.php`, statuts `StatutEcheanceSepa` (AVenir, Prelevee, Rejetee, Gelee, Annulee). Source des dues : `Membership/Sepa/SportEcheanceSepaSource.php` (+ `ReservationEcheanceSepaSource`, `CardFallbackDebtSource`) agrégées par `Sepa/Service/CompositeEcheanceSepaSource`.
- V Génération : `Sepa/Service/GenerationRemiseHandler.php` (generer(), l.~58-215). Garde devise EUR, `ConfigCreancierSepa` requise, exclut mandats non actifs et échéances sans préavis (PAY-2), résout FRST/RCUR, écrit XML `Pain008Generator` (pain.008.001.02, l.32), flush en `Generee`, PUIS appelle `collecteur->transmettre()` (l.203) -> statut `Transmise`, PUIS `source->marquerCollectees()` (échéances `Prelevee`) et dispatch `EcheancesCollecteesEvent`.
- V `Membership/Service/GenererRemiseSepaHandler.php` n'est qu'un wrapper (Sport). Seuls appelants du handler : `Sepa/State/GenererRemiseSepaProcessor` (POST `/sepa/remises/generer`, perm `sepa.generer_remise` ou `compta.gerer`, RemiseSepa.php:38-42), `SepaFixtures`, wrapper Membership.
- V AUCUNE commande planifiée ne génère de remise : liste `TACHES_AUTORISEES` de `infra/ordonnanceur.sh:222` ne contient que `sepa:echeances:facturer` (facture, pas remise) et `sepa:preavis:annoncer`. La génération est donc un clic exploitant. (Spec abonnement l.29 : « piloter la récurrence SEPA automatique » hors périmètre.)
- V Téléchargement : `Sepa/Controller/TelechargerPain008Controller.php` GET `/sepa/remises/{id}/pain008`, perm `sepa.lire`/`compta.lire`, contrôle établissement actif = celui de la remise.
- V Stub collecteur `Sepa/Adapter/CollecteurSepaStubAdapter.php` : par défaut LÈVE `ServiceUnavailableHttpException` (503) ; ne rend `SIMULATION-<hash>` que si `SEPA_TRANSMISSION_SIMULEE=1`. `app/.env:280` = 0 ; `app/.env.test:51` = 1. Aucun `SEPA_TRANSMISSION_SIMULEE` dans `infra/` (=> préprod/prod en refus). Conséquence V : en prod, « Générer une remise » laisse une remise `Generee` avec XML mais renvoie 503, échéances non marquées.
- V Stub retour `RetourSepaStubAdapter` : `relever()` rend uniquement des retours injectés en test. **`RetourSepaInterface::relever()` n'a aucun appelant dans `app/src`** (grep : seulement port, stub, DTO, tests). Aucune commande/worker/écran ne lit des retours.
- V Câblage : `app/config/services.yaml:265-276` (alias vers stubs, public).
- V Défaut structurel à corriger au raccordement : l'échéance passe `Prelevee` et l'événement `EcheancesCollecteesEvent` part à la TRANSMISSION, pas à la confirmation (GenerationRemiseHandler ~l.205-243, commentaire l.210-232 le reconnaît). Compteur `nbCollectesReussies` volontairement plus incrémenté (donc tout part en FRST) ; « RESTE A FAIRE : incrémenter à la confirmation, décrémenter sur rejet, les deux ensemble » (l.~226).
- V `Sepa/Command/RemettreCompteursCollecteCommand` remet les compteurs à 0 (rattrapage).
- V Aucun Messenger/queue utilisé pour SEPA ; Messenger existe pour travail sortant (`config/packages/messenger.yaml`, D7-bis) — U s'il est exploité en prod.

## 2. Rejet aujourd'hui
- V `Sepa/Dto/RetourSepaDto` : endToEndId, mndtId, codeMotif, libelleMotif, montantCentimes, dateReception.
- V Voie 1 `POST /sepa/rejets` = `Sepa/State/DeclarerRejetSepaProcessor` (saisie manuelle, perm `sepa.declarer_rejet`, contrôle périmètre sur la remise visée l.~196-210). Crée `RejetSepa`, puis `MoteurRecouvrementHandler::detecterRejet` avec type redevable `crm.client` (l.~38, 142-155), idempotent par (origine, client). V : il NE passe PAS l'`EcheanceSepa` à `Rejetee` ; NE touche PAS `nbCollectesReussies`. V : type `crm.client` n'a aucun port => aucun accès coupé, et le listener de statut `Membership.Impaye` ne réagit qu'au type `AbonnementFitnessRedevablePort::TYPE` (`SynchroniserImpayeFitnessListener` l.~35-36) => **un rejet saisi via l'écran ne suspend/marque pas l'abonnement**.
- V Voie 2 `POST /sport/echeances/{id}/simuler-rejet` = `Membership/State/SimulerRejetProcessor` : met l'échéance `Rejetee`, appelle le moteur avec type fitness => `Membership.statut=Impaye`, projection compta `enregistrerImpaye`. Son docblock cite une méthode inexistante (`relerverRetours()`).
- V `Recouvrement/Service/MoteurRecouvrementHandler` : crée `IncidentImpaye` (Representation ou Recouvrement), `RepresentationSepa` programmée à +N jours selon `PolitiqueRecouvrement`, dispatch `IncidentImpayeDetecteEvent`, blocage d'accès selon `momentRefusAcces`. Résultat de représentation = saisie manuelle (`EnregistrerResultatRepresentationProcessor`). V : rien ne REPRÉSENTE réellement un débit (aucun générateur de remise de représentation trouvé) — U à confirmer par la spec (grep `RepresentationSepa` : uniquement Recouvrement).
- V `RevenueRecovery` (`RecoveryEngine`, trigger `PaymentFailed`/`PaymentIncidentReopened`, `RecoveryTriggerType.php`) : relances multi-canal ; U le lien exact rejet SEPA -> RecoveryCase (non lu en détail ; `IncidentImpayeDetecteEvent` n'est écouté que par `SportModule`, `LegacyEventBridge`, `SynchroniserImpayeFitnessListener`).
- V Compta : `Membership/Compta/Adapter/MouvementComptableSepaQueueAdapter` écrit `MouvementComptableSepa` en file append-only, « sans écrire dans EcritureComptable » (raccordement GL « à faire »). L'encaissement 512/411 réel passe par `Facturation/EventListener/SettleInstallmentInvoiceOnCollecteListener` (sur `EcheancesCollecteesEvent`, moyen `prelevement`, `ReglementFactureHandler`). V : donc encaissement comptable écrit à la transmission ; un rejet ultérieur ne l'extourne pas (aucun code d'extourne lu — U à vérifier : `SettleInvoiceOnIncidentResolvedListener`).
- U NF525 : aucun code NF525 dans `Sepa/`, `Membership/`, `Recouvrement/` (grep). Le scellement passe par `Facturation`/`ReglementFactureHandler` (clé `NF525_FACTURATION_SEAL_KEY`, infra/deploy-prod.sh:144). Impact exact d'un rejet sur la chaîne : non établi.

## 3. Mandats et IBAN
- V `Sepa/Entity/MandatSepa` : `rum` unique global (uniq_sepa_mandat_rum), `ibanToken` (HMAC, `TokenisationIbanHmacAdapter`, clé `SEPA_IBAN_HMAC_KEY`), `iban4Derniers`, `ibanChiffre` (libsodium secretbox, `ChiffreurIban`, clé `SEPA_IBAN_KEY`, l.1-62), BIC, statut, `etablissement` + `client` NOT NULL. Aucun de ces champs sensibles n'est exposé en API (docblock l.27-32).
- V Déchiffrement de l'IBAN débiteur nécessaire pour le pain.008 (Pain008Generator).
- V ICS : `ConfigCreancierSepa` (une par établissement : UniqueConstraint `uniq_config_creancier_etablissement`, l.38), champs `ics`, nom, IBAN créancier chiffré/tokenisé, BIC, `variante` (`Regie` = Cdtr collectivité + UltmtCdtr régie ; `Prive` = Cdtr l'entité, `VarianteCreancierSepa`).
- V Cloisonnement : `Sepa/Doctrine/PerimetreSepaExtension` couvre ConfigCreancier, Mandat, Remise, Ligne (via remise), Rejet ; écritures par ID recalculent le périmètre sur l'objet visé (Declarer rejet, Telecharger).
- V Clés env présentes en préprod/prod (`infra/compose.preprod.yaml:49,61`, `infra/deploy-prod.sh:144`). Valeurs non lues (secrets).

## 4. Qui est le créancier
- V Modèle actuel : chaque établissement porte SON ICS et SON IBAN créancier (une `ConfigCreancierSepa` par établissement). La remise est générée par établissement.
- V D12 : l'éditeur (Fluvia) est lui-même un `Etablissement` avec module SEPA pour ses propres abonnements (DECISIONS.md:101-108).
- U Aucune décision ni code n'indique que Fluvia encaisse pour compte de tiers (pas d'ICS plateforme unique, pas de sous-comptes). Le choix banque directe/EBICS vs PSP dépend de : chaque exploitant a-t-il son contrat bancaire + ICS (régie : le comptable public peut imposer ses circuits, PES/PayFiP) ? -> à demander à Maxime.

## 5. Docs / décisions / Issues
- V BLOQUEURS-EXTERNES.md:13 E-2 « Transmission SEPA réelle (EBICS/SFTP) » ; bloquant = contrat bancaire + ICS réel ; propriétaire Maxime ; stub en place ; « aucun » impact sur mandats/remises/rejets/pain.008.
- V CARTE-MODULES.md:49 : Sepa « ne peut pas partir : aucun prestataire d'envoi » ; « aucun parseur pain.002 ».
- V DECISIONS.md D10 (SEPA seul au lancement, carte plus tard, formulaire de paiement hébergé par le prestataire), D19 (externe : on construit contre le port, livré avec simulation), D43 (l.~1218-1222 : rejet manuel faute de lecteur ; « le prestataire bancaire commande … la lecture automatique des retours »), D112 (l.3464) : **bouchons SEPA et PSP carte restent, « se décident avec le premier client qui réclame … le prélèvement réel »** ; D115 préavis 14 j par défaut ; CARTE-MODULES « 18 simulacres sur 25 adaptateurs » (DECISIONS.md:3202).
- V Aucune mention EBICS/GoCardless/Slimpay/Mollie/Stripe dans `features/` ni `docs/` (grep). Aucun choix de prestataire consigné.
- V Issue #387 (ouverte, assignée Mdesb) : cycle SDD complet, découpage prévu « cadrage (banque/protocole), envoi, retours, remontée métier » ; déclenchée par comparatif concurrents du 14/12/2026, pas par un client daté (cf. D112).
- V Issue #339 : PayFiP (régies) + PSP CB — carte/paiement en ligne, distinct du prélèvement ; cible 15/02/2027, mise en service CAMVS 01/04/2027 si marché attribué. Un choix de PSP pourrait être mutualisé (U).
- V Issue #101 : libellés (« mandat SEPA » -> langage client) ; sans lien avec le raccordement, seulement le vocabulaire UI.
- V Specs : `features/abonnement/specs/spec-abonnement-transverse.md` (recâblage Sepa/Recouvrement « de concert », renommage Membership en cours) ; `features/caisse-abonnement/specs/spec-caisse-abonnement.md` G-2/G-3 (1er mois au comptoir, mandat capté par lien, échéances suivantes SEPA ; « correctifs SEPA (remise auto) → lots dédiés »).

## 6. Écran `frontend/src/pages/Sepa.jsx`
- V Page de 38 lignes, délègue à `components/PrelevementsSepa.jsx` (1578 l.). Onglets : mandats, remises, rejets, créancier.
- V Peut : créer/révoquer mandat, déclarer config créancier (ICS), « Générer une remise » (POST /api/sepa/remises/generer), télécharger le pain.008 (fetch authentifié), « Rejet reçu » (saisie manuelle d'un rejet sur une ligne), voir impayé ouvert/déjà ouvert. Texte de l'écran : « remises envoyées à la banque » (Sepa.jsx:30) alors que rien n'est envoyé (V, cf. §1) ; PrelevementsSepa.jsx:479 rappelle que transmettre n'est pas collecter.
- U Rendu exact de l'erreur 503 de génération en prod : non lu.

## 7. Fiches `docs/references/`
- V Existantes : doctrine dbal/orm/migrations, mariadb 11.4, symfony-uid, phpunit 13.3, php 8.4, react 18.3, node 20, web-fetch-blob. **Aucune** fiche Symfony (HttpClient/Messenger/Scheduler), API Platform, ni banque/EBICS/PSP/pain.002/CAMT.
- Fiche manquante : symfony/http-client (version à lire dans composer.lock) — appels API prestataire, signature/webhook.
- Fiche manquante : symfony/messenger (version composer.lock) — envoi asynchrone/retry.
- Fiche manquante : prestataire/protocole retenu (EBICS 3.0 H005 ou API PSP) — authentification, formats retours, webhooks, délais ; à produire après arbitrage.
- Fiche manquante : ISO 20022 pain.002.001.03 / camt.054 (statuts, codes motif) — spécification officielle des parseurs.
- Fiche manquante : Symfony Scheduler ou cron (`infra/ordonnanceur.sh`, déjà utilisé : recopiable sans fiche).

## Risques / contradictions
1. Texte UI et échéances « Prelevee » + écriture d'encaissement 512/411 à la transmission, avant toute confirmation bancaire : avec une vraie banque, on comptabiliserait comme encaissés des prélèvements non aboutis. Modèle d'états à refondre (Transmise -> Acceptée/Rejetée -> Collectée).
2. Rejet manuel (`crm.client`) ne rend pas l'échéance `Rejetee`, ne bascule pas l'abonnement : incohérent avec la voie simulation. Le rejet réel devra choisir une seule voie.
3. D112 : décision de ne pas raccorder « sans client daté ». #387 la relance sur base d'un comparatif concurrentiel : à confirmer par Maxime comme levée de D112.
4. Compteur FRST/RCUR : raccordement doit incrémenter à la confirmation et décrémenter sur rejet ensemble (commentaire handler).
5. Le port `transmettre(RemiseSepa): string` est synchrone et sans notion d'accusé/retour asynchrone ; `relever(depuis)` est un polling sans curseur ni idempotence. À reprendre.
6. Multi-tenant : retours bancaires doivent être rattachés par endToEndId/mndtId (RUM unique global) à une remise de l'établissement du compte réceptionné ; une clé API/compte partagé entre établissements casserait le cloisonnement.
7. Migrations à la main requises pour tout nouveau champ (statuts, curseur, journal de fichiers).

## Questions à trancher par la spec (classées)
A. Cadrage banque (bloquant)
 1. Qui est le créancier : chaque exploitant (son ICS, son compte) ou Fluvia pour compte de tiers (statut d'établissement de paiement/agrément à vérifier) ?
 2. Voie : EBICS/SFTP direct par exploitant, agrégateur bancaire, ou prestataire de prélèvement (GoCardless/Slimpay/Mollie/Stripe) qui remplace pain.008 ? Impact : on garde ou non le mandat/pain.008 maison ; commission ; l'IBAN reste-t-il stocké chez nous ?
 3. Régies publiques : même circuit que le privé (PayFiP/DGFiP, comptable public) ? Périmètre : privé seul d'abord ?
 4. Y a-t-il un client/banque daté (D112) ? Environnement bac à sable disponible ?
B. États et argent
 5. Nouveau cycle de statuts remise/ligne/échéance ; quand une échéance est « Prelevee » (J+N sans rejet ? crédit camt.054 ?) ; quand écrire 512/411 ; extourne sur rejet tardif (R-transaction, retour jusqu'à 8 semaines/13 mois).
 6. Compteur FRST/RCUR incrément/décrément.
C. Retours
 7. Format lu (pain.002, camt.054/053, ou webhooks PSP) ; fréquence (polling cron ou push) ; idempotence ; rapprochement par endToEndId ; retours inconnus/hors périmètre.
D. Remontée métier
 8. Rejet réel : quelle voie unique, impact sur abonnement (Impaye/suspension/accès) ; unifier avec `crm.client` ; branchement relances `RevenueRecovery` ; représentation automatique d'un débit ?
 9. Automatisation de la génération + envoi (commande planifiée) vs clic exploitant ; contrôle de validation avant envoi (double validation, plafond).
E. Sécurité/ops
 10. Stockage des clés/certificats EBICS ou jetons PSP (par établissement, chiffrés, hors dépôt) ; rotation ; journal d'audit des transmissions ; NF525 : traçabilité d'un rejet sur facture scellée.
 11. Écran : statuts réels, relance d'envoi, import manuel d'un fichier retour en secours.

## UNVERIFIED bloquants
- U1 Choix créancier/voie bancaire (questions 1-3) : décision de Maxime, aucune trace dans le dépôt.
- U2 Disponibilité d'un contrat bancaire/ICS réels ou d'un compte bac à sable prestataire (E-2).
- U3 Levée de D112 (« attendre un client daté »).
- U4 Effet réel d'un rejet sur la facture/écriture déjà soldée (extourne) et sur la chaîne NF525 : code non lu en détail.
- U5 Lien RevenueRecovery <-> rejet SEPA et existence d'un mécanisme de représentation automatique.
- U6 Fiches manquantes ci-dessus (documentaliste, une fois le protocole choisi).

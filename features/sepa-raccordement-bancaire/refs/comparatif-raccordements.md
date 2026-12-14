# Comparatif des raccordements SEPA Core (prélèvements récurrents)

Recherche du 14/12/2026, en lecture seule. Sources : documentations officielles des prestataires, du CFONB, de l'EPC, de la DGFiP (collectivites-locales.gouv.fr), et Packagist (registre officiel Composer) pour les bibliothèques PHP.

- **VERIFIED** : lu sur la page officielle citée, ce jour.
- **UNVERIFIED** : non lu en entier sur une page officielle (page inaccessible, vu seulement en extrait de recherche, ou déduit). Une UNVERIFIED bloque toute décision qui en dépend.

Contexte rappelé : chaque établissement a déjà son ICS et son IBAN créancier ; Fluvia génère les RUM et un pain.008.

---

## 1. Les quatre prestataires

### Tableau comparatif

| Critère | Stripe (SEPA Direct Debit) | GoCardless | Slimpay | Mollie |
|---|---|---|---|---|
| **ICS de l'exploitant** | Oui. Par défaut c'est l'ICS de Stripe ; l'exploitant peut configurer **son propre Creditor ID** (entreprise basée dans l'UE). On ne peut plus le changer dans le Dashboard après des prélèvements réels. [1] VERIFIED | Oui ou non, selon l'offre. Par défaut, un ICS partagé GoCardless. Avec GoCardless Pro, un **ICS unique attribué par GoCardless** [6]. La création d'un *scheme identifier* par API est réservée aux clients « GoCardless Embed » [5]. VERIFIED. Utiliser l'ICS **délivré par la banque** de l'exploitant : UNVERIFIED (rien de publié) | Le modèle Slimpay identifie un mandat par le couple ICS + RUM [12]. Que l'exploitant garde son propre ICS : UNVERIFIED (non documenté) | Mollie a son propre Creditor ID (`NL08ZZZ502057730000`) [16]. UNVERIFIED (page d'aide en 403, vue en extrait seulement). Aucun champ documenté pour l'ICS du marchand. Utiliser l'ICS de l'exploitant : UNVERIFIED, probablement non |
| **Import des mandats existants** | Oui. Import par CSV via le processus de migration de données (demande au support). La `mandate_reference` d'origine est conservée. Le client est informé, il n'a **rien à re-signer**. [2][3] VERIFIED. Import sur un compte connecté Connect : UNVERIFIED | Oui. API *Mandate Import*, à faire activer sur le compte. Pour SEPA, on fournit l'ICS, le nom et la RUM d'origine. « Customers do not need to take any action » ; la RUM **peut changer**, et il faut alors prévenir le client si le schéma l'exige. [4] VERIFIED | Oui. Relation `create-mandates` avec `reference` (RUM) et `dateSigned`. À faire activer par Slimpay, sur les comptes de recette et de production uniquement. [10][11] VERIFIED | Pas de procédure d'import documentée pour SEPA (le guide d'import ne couvre que les cartes). L'API `Create mandate` accepte `consumerAccount`, `signatureDate` et `mandateReference`. [14][15] VERIFIED. Valeur d'un mandat recréé sous l'ICS Mollie : UNVERIFIED |
| **Modèle plateforme (SaaS multi-exploitants)** | Stripe Connect : capacité `sepa_debit_payments` par compte connecté. En **direct charges**, c'est le Creditor ID du compte connecté qui s'applique. En destination charges, il faut un mandat distinct par compte connecté (`on_behalf_of`), et on ne peut pas cloner les mandats. [1] VERIFIED | OAuth partenaire (`read_write` / `read_only`) et `app_fee` jusqu'à 50 % du paiement. Création de clients et de mandats restreinte tant que les pages de paiement du partenaire ne sont pas approuvées. [7] VERIFIED | UNVERIFIED (aucune page « partenaire » trouvée) | Mollie Connect : OAuth, onboarding KYB, *application fees*. En « Connect for Platforms », le marchand encaisse en son nom. [17] VERIFIED |
| **Bac à sable** | Mode test, avec des IBAN de test qui simulent le succès, l'échec, l'échec différé, la révocation de mandat et la contestation. [18] VERIFIED | `api-sandbox.gocardless.com` et `connect-sandbox.gocardless.com` [5][7] VERIFIED | Préprod `api.preprod.slimpay.com`. Les rejets se simulent par le nom (`ISSUE-SEPA-REJ-AM04`…). [9][13] VERIFIED | `testmode`, y compris avec un jeton OAuth [15] VERIFIED |
| **Remontée des rejets** | Webhooks `charge.failed`, `charge.dispute.created`, `mandate.updated`. `failure_code` **normalisé** par Stripe (`insufficient_funds`, `debit_not_authorized`…), pas le code ISO brut. La plupart des échecs arrivent sous 6 jours ouvrés. [1] VERIFIED | Webhooks d'événements avec `details.cause` (normalisé) et `details.reason_code` (le **code ISO reçu de la banque**, AM04 par exemple). [8] VERIFIED (extraits de la doc officielle) | **Pas de webhook** pour les incidents : soit on interroge l'API (`search-payment-issues`, puis `ack-payment-issue`), soit on reçoit un fichier REJ quotidien (SFTP ou back-office), l'un ou l'autre. Types REJ, RET, REB ; code ISO sur 4 caractères. [12][13] VERIFIED | Webhook appelé pour chaque paiement, échecs compris. Codes ISO documentés (AC01, AC04, AC06, AM04, MD01, MD06, MD07, MS02, MS03, SL01). [19][20] VERIFIED (extraits de l'aide officielle) |
| **Pré-notification et présentation** | Stripe envoie les notifications par défaut, et toujours si on utilise son ICS. Si on utilise son propre ICS, on peut couper les e-mails Stripe et notifier soi-même au plus tard **2 jours calendaires** avant. Soumission le jour même (limite 10:30 CET) ; succès et fonds à **T+6 ouvrés**. [1] VERIFIED | Notifications envoyées par GoCardless, sauf si l'organisation envoie les siennes. `charge_date` ≥ `next_possible_charge_date` du mandat [21] VERIFIED. Délai J-1 / J-2 depuis 09/2024 : UNVERIFIED (page de support redirigée vers une connexion) | `executionDate` à `null` pour la date au plus tôt [9]. Délai minimal : UNVERIFIED | Pas de règle imposée ; Mollie suggère de « prévenir quelques jours avant » [20]. Rejet possible jusqu'à 5 jours ouvrés après l'échéance [19]. VERIFIED |
| **Frais publics (France)** | 0,35 € par paiement réussi ; 3,50 € par échec ; 15 € par contestation [22] VERIFIED | Standard 1 % + 0,20 € HT (plafond 2 €) ; Advanced 1,25 % + 0,20 € ; Pro 1,4 % + 0,20 €. Option nom sur relevé +50 €/mois. [23] VERIFIED. Les plafonds sont rattachés aux offres par l'ordre de la liste : UNVERIFIED. Frais d'échec : non publiés | **Non publiés** (sur devis). UNVERIFIED | Prélèvement SEPA 0,35 € [24] VERIFIED. Frais de contestation : montant non publié |
| **Présence et agrément** | Plafond de 10 000 € par transaction et, au départ, 10 000 € par semaine pour un nouveau compte [1] VERIFIED. Entité et régulateur pour la France : UNVERIFIED (page des licences en 404) | GoCardless SAS (Paris, RCS 834 422 180), agréée par l'**ACPR**, CIB 17118 [25] VERIFIED | SlimPay SA (Paris, RCS 518 991 336), établissement de paiement agréé **ACPR**, CIB 16348 V [26] VERIFIED | Mollie B.V. (Pays-Bas), établissement de monnaie électronique agréé par la DNB [27]. UNVERIFIED (vu en extrait de recherche seulement) |

### Points clés

- **Seul Stripe documente à la fois** l'utilisation de l'ICS propre de l'exploitant et la conservation de la RUM d'origine à l'import, sans re-signature [1][3].
- **GoCardless** fournit le code ISO brut (pratique pour réutiliser une table des codes motif). En revanche, utiliser un ICS délivré par la banque n'est pas documenté hors Embed, et la RUM peut changer à l'import [4][5].
- **Slimpay** est français et agréé ACPR, et conserve RUM et date de signature à l'import. Mais il n'a pas de webhook pour les incidents, ne publie pas ses tarifs et ne dit rien sur l'ICS.
- **Mollie** semble imposer son propre ICS, sans import SEPA documenté. C'est le moins adapté à l'exigence « garder son ICS et ses mandats ».

---

## 2. EBICS (raccordement direct banque, avec le pain.008 de Fluvia)

**Version**

- La spécification EBICS en vigueur est la **V 3.0.2**, valable depuis le 30/12/2022 [28]. VERIFIED
- Le CFONB publie pour la France un « corpus EBICS 3.0 », dont la table de correspondance **v1.2 File Format → BTF** [29][30]. VERIFIED
- Date de fin d'EBICS 2.5 en France : UNVERIFIED. Seule une date suisse a été vue (Raiffeisen, 13/11/2026), et ce n'est pas une source française.

**EBICS T ou TS** (guide CFONB v2.1.5) [31], VERIFIED

- **EBICS T** : les données sont scellées, et l'**ordre d'exécution passe par un canal distinct**. Le CFONB recommande la signature disjointe par un service web sécurisé de la banque, et non plus le fax, depuis le 31/12/2016 [32].
- **EBICS TS** : la signature électronique **vaut ordre d'exécution**. Le certificat de signature personnelle est **obligatoirement émis par une AC reconnue par la banque, sur support physique**.

**Ce qu'il faut côté créancier** [31], VERIFIED

- Un **contrat EBICS avec la banque** : HostID, PartnerID et UserIDs, avec les droits par flux et le niveau de signature.
- **Trois certificats par utilisateur** : authentification, chiffrement et signature. Ils peuvent être auto-signés en EBICS T (renouvellement au plus tous les 5 ans).
- **Initialisation par INI et HIA** :
  - certificats auto-signés : un courrier contenant les empreintes, signé par une personne habilitée ;
  - certificats d'AC : rapprochement entre le contrat et la chaîne de certification.
- Récupération des clés de la banque par **HPB**.

**Ordres BTF (EBICS 3.0)** — table CFONB v1.2 [30], VERIFIED

| Flux | Ordre | Service | Scope | Option | MsgName |
|---|---|---|---|---|---|
| Remise de prélèvements SEPA | BTU | SDD | GLB | COR (CORE), B2B, URG ; sans option = tout schéma | pain.008 |
| Compte rendu d'exécution (rejets à l'intégration) | BTD | PSR (ou SDD1/SDD2/SDD3 pour un PSR propre aux SDD) | FR | — | pain.002 |
| Relevé des SDD impayés (après échéance) | BTD | **RDD** (à préférer pour les SDD) ou RSD | FR | COR/B2B ; BOOK (comptabilisés) ou PDNG (en attente) | camt.054 (ou cfonb240) |
| Accusé de réception protocolaire | ordre dédié **HAC** (pas de BTF) | — | — | — | — |

- **Mode test** : paramètre `<Parameter><Name>TEST</Name><Value>TRUE</Value>` dans `BTUOrderParams` [30]. VERIFIED. Que chaque banque l'accepte, ou ait un serveur de recette : UNVERIFIED, à demander banque par banque.
- Le CFONB publie aussi une « Proposition de scénarios de test EBICS » (v1.0, 2009) [29]. VERIFIED

**Bibliothèques PHP** (lues sur Packagist et sur leur README GitHub)

- **`ebics-api/ebics-client-php`** [33][34]
  - Licence MIT. Gère EBICS 2.4, 2.5 et 3.0, avec les ordres INI, HIA, HPB, BTU, BTD, FUL, FDL et HAC. VERIFIED
  - Maintenue : versions 3.0.2 (11/2025) à 3.2.1 (27/08/2026). VERIFIED
  - ⚠ **Les versions 3.1.0 et suivantes exigent `php ^8.5`.** Fluvia tourne sous PHP 8.4, donc seules les versions **3.0.x** (`php ^8.1`, dernière 3.0.3 du 12/02/2026) sont installables. VERIFIED
  - Une offre « Premium » payante (microservice) existe à côté. VERIFIED
- **`cube43/ebics-client`** [35]
  - Licence MIT, EBICS 2.4, 2.5 et 3.0, compatible PHP 8.1 à 8.4 (0.13.1 du 08/10/2026). VERIFIED
  - Le README ne liste que **INI, HIA, HPB et FDL**, donc pas BTU ni BTD. Insuffisant pour remettre un pain.008 en EBICS 3.0, sauf évolution. VERIFIED

---

## 3. Régies publiques et collectivités

**Collectivité, mode « ordonnateur et comptable »**

- La collectivité émet des **titres de recette avec prélèvement** et les transmet à son **comptable public**, qui les prend en charge dans **Hélios** [36]. VERIFIED
- Les ordonnateurs qui utilisent le **PES V2** ont déjà des prélèvements au format SEPA [36]. VERIFIED
- Formats [36], VERIFIED :
  - titres individuels : module PES Titres ;
  - titres collectifs : **PES ORMC** ;
  - saisie directe : applications DVP et TPGroupe/SEPA.
- C'est le comptable (DGFiP) qui présente les prélèvements à la banque, pas l'ordonnateur. Le dépôt du PES V2 se fait **sur le portail de la DGFiP ou par un tiers de télétransmission homologué** [37]. VERIFIED
- Le mot « PES Prélèvement » n'apparaît pas tel quel sur les pages lues.
- Un ICS est requis pour adhérer au prélèvement (guide PayFiP) : UNVERIFIED (PDF en 404, vu en extrait).

**Régie de recettes**

- L'acte constitutif doit prévoir le prélèvement parmi les modes d'encaissement [38]. VERIFIED
- Le régisseur a un **compte DFT** (dépôt de fonds au Trésor), dont l'ouverture est prévue dans l'acte de création de la régie [38]. VERIFIED
- La FAQ officielle dit que le régisseur « doit alors être en mesure de **confectionner lui-même les fichiers de prélèvement** et disposer d'un numéro national d'émetteur… à demander au comptable » [38]. VERIFIED, avec une réserve : le « numéro national d'émetteur » est une notion d'avant SEPA, donc la page semble datée. Son équivalent SEPA (ICS) et la procédure actuelle sont UNVERIFIED.
- Canal de remise pour un titulaire de compte DFT : la DGFiP propose **DVPWeb** (« dématérialisation des virements et prélèvements »), une application web accessible par le portail PIGP. Elle est conseillée pour les fichiers de moins de 500 opérations [39]. VERIFIED

**Un logiciel tiers peut-il déposer ?**

- Pour le PES V2, oui, par un **tiers de télétransmission homologué** ; le logiciel Fluvia produirait le flux [37]. VERIFIED
- Pour un pain.008 de régie DFT, aucune voie machine à machine (EBICS ou API vers la DGFiP) n'est documentée sur les pages lues. Le dépôt passe par un humain dans DVPWeb. UNVERIFIED pour toute autre voie.
- Un PSP privé qui verserait les fonds sur un compte DFT : UNVERIFIED (non documenté).

**Environnement de test**

- Aucun environnement de test DGFiP (PES ou DVPWeb) n'est documenté sur les pages lues. UNVERIFIED

---

## 4. Formats retour : pain.002 ou camt.054

| Étape | Message | Source |
|---|---|---|
| **Rejet** (avant règlement, R-transaction « Reject ») | **pain.002.001.10**, statut `RJCT`, message d'origine `pain.008`, LocalInstrument `CORE` | EPC SDD Core C2PSP IG 2025 v1.0, §2.3.1 [40] VERIFIED |
| **Retours, remboursements, contestations** (après règlement) | Hors des guides client-banque de l'EPC (« DS-06 … covered separately »). **En France : camt.054**, service RDD ou RSD (ou cfonb240) | [40][30] VERIFIED |

Conséquence : pour couvrir tous les cas, Fluvia doit lire **les deux formats**.

- Le **pain.002** couvre les rejets lors de l'intégration de la remise.
- Le **camt.054 RDD** couvre les impayés après échéance.
- Le format réellement fourni (camt.054 ou cfonb240) dépend de chaque banque. Il est à demander pour chaque établissement. UNVERIFIED

**Règles du schéma** (EPC SDD Core Rulebook 2025 v1.0, applicable depuis le 05/10/2025) [41], VERIFIED

- Pré-notification au plus tard **14 jours calendaires** avant l'échéance, sauf autre délai convenu.
- La banque du débiteur doit recevoir le prélèvement **au plus tard à J-1 ouvré interbancaire**, et pas plus de 14 jours avant.
- Retours réglés au plus tard **5 jours ouvrés** après le règlement.
- Remboursement sans motif pendant **8 semaines** ; prélèvement non autorisé contestable jusqu'à **13 mois**.

---

## 5. Recommandation : premier prestataire

**Stripe, en Connect avec des _direct charges_**, sous réserve de lever les inconnues U1 à U3 avant le CP-1.

1. **C'est le seul qui documente** à la fois l'ICS propre de l'exploitant et l'import des mandats avec la même RUM, sans re-signature [1][3]. C'est l'exigence n°1, puisque chaque établissement a déjà son ICS et ses mandats.
2. **Il est conçu pour un SaaS multi-exploitants** : en direct charges, l'ICS et le nom affichés sont ceux du compte connecté [1], ce qui colle au cloisonnement par établissement.
3. **C'est le moins cher pour un abonnement de loisirs** : 0,35 € fixe, contre 1 % + 0,20 € chez GoCardless (soit 0,60 € pour 40 €) [22][23]. Le tarif et les frais d'échec sont publics.
4. **Le bac à sable simule tous les cas utiles** (échec différé, révocation, contestation) [18].

**Contreparties, à assumer ou vérifier**

- Les codes d'échec sont **normalisés par Stripe** : on ne voit pas le code ISO brut. Fluvia aura besoin d'une table de correspondance distincte de celle des retours bancaires.
- Plafond de 10 000 € par semaine pour un compte neuf [1].
- L'ICS ne peut plus être changé dans le Dashboard après les premiers prélèvements réels [1].

**Alternatives**

- **GoCardless** est l'alternative si on veut les codes ISO bruts et un acteur agréé ACPR. Mais la question de l'ICS bancaire propre doit être tranchée par écrit avec eux avant tout choix.
- **Pour les régies publiques, aucun PSP n'est démontré compatible.** Le chemin documenté passe par le comptable public (PES V2 et Hélios) ou par DVPWeb. Cela plaide pour garder, à côté du PSP, la génération pain.008 et PES déjà présente dans Fluvia.
- **EBICS direct** ne serait qu'un second chantier pour les exploitants privés qui le demandent. Il impose un contrat par banque et la lib `ebics-client-php` **3.0.x**, à cause de PHP 8.4.

---

## 6. Inconnues (UNVERIFIED, bloquantes selon les règles du projet)

| # | Inconnue | À qui demander |
|---|---|---|
| U1 | Stripe : import de mandats SEPA **sur un compte connecté** Connect avec son propre Creditor ID, et RUM conservée | Support ou ventes Stripe |
| U2 | Stripe : entité et régulateur pour un marchand français (page des licences en 404) | stripe.com/legal |
| U3 | Stripe : éligibilité d'une **régie ou d'une entité publique**, et versement possible sur un compte DFT | Stripe, et DGFiP (comptable assignataire) |
| U4 | GoCardless : usage d'un **ICS délivré par la banque** de l'exploitant hors Embed ; dans quels cas la RUM change à l'import ; délais J-1 et J-2 actuels | GoCardless |
| U5 | Slimpay : ICS du marchand possible ou non, tarifs, modèle partenaire ou plateforme | Slimpay |
| U6 | Mollie : confirmation de l'ICS imposé (page d'aide en 403), import SEPA, frais de contestation, agrément (vu en extrait seulement) | Mollie |
| U7 | EBICS : date de fin d'EBICS 2.5 en France ; disponibilité d'un serveur de recette ou du mode TEST dans chaque banque des exploitants ; format retour (camt.054 ou cfonb240) | Chaque banque, CFONB |
| U8 | Régies : équivalent SEPA du « numéro national d'émetteur » (ICS) pour un régisseur DFT ; existence d'un canal machine à machine (EBICS ou API) pour déposer un pain.008 depuis un compte DFT ; environnement de test DGFiP | Comptable public, DRFiP |
| U9 | Collectivités : un ICS est-il requis pour le prélèvement par titres (guide PayFiP introuvable) ? La DGFiP propose-t-elle une plateforme de test PES V2 ? | DGFiP, collectivites-locales.gouv.fr |

---

## Sources

1. Stripe — SEPA Direct Debit : https://docs.stripe.com/payments/sepa-debit
2. Stripe — Migrating SEPA mandates : https://support.stripe.com/questions/migrating-sepa-direct-debit-mandates-from-another-payment-provider-to-stripe
3. Stripe — Import payment method data (SEPA) : https://docs.stripe.com/get-started/data-migrations/payment-method-imports?payment-methods=sepa
4. GoCardless — Importing Mandates : https://docs.gocardless.com/docs/collect-payments/setting-up-mandates/importing-mandates
5. GoCardless — Scheme Identifier / API reference : https://docs.gocardless.com/docs/api-reference/scheme-identifier ; https://docs.gocardless.com/api-reference/
6. GoCardless — Identifiant créancier : https://gocardless.com/fr/guides/sepa/identifiant-creancier
7. GoCardless — OAuth reference : https://docs.gocardless.com/docs/api-reference/oauth-reference
8. GoCardless — Payment events / Success+ : https://docs.gocardless.com/docs/api-reference/events/payment
9. Slimpay — Developer Center / Payments : https://dev.slimpay.com/ ; https://dev.slimpay.com/hapi/guide/payments
10. Slimpay — Migration : https://dev.slimpay.com/hapi/guide/migration
11. Slimpay — Mandates reference : https://dev.slimpay.com/hapi/reference/mandates
12. Slimpay — Payment issues (fichier) : https://dev.slimpay.com/file/payment-issues ; SEPA : https://www.slimpay.com/sepa-direct-debit-sepa-transfer/
13. Slimpay — Handle payment issues : https://dev.slimpay.com/hapi/guide/payments/handle-payment-issues
14. Mollie — Importing card mandates : https://docs.mollie.com/docs/importing-card-mandates
15. Mollie — Create mandate : https://docs.mollie.com/reference/create-mandate
16. Mollie — Creditor Identifier : https://help.mollie.com/hc/en-us/articles/115001921985
17. Mollie — Connect overview : https://docs.mollie.com/docs/connect-overview
18. Stripe — Accept a SEPA DD payment (IBAN de test) : https://docs.stripe.com/payments/sepa-debit/accept-a-payment?payment-ui=elements
19. Mollie — Why did my SEPA DD fail : https://help.mollie.com/hc/en-us/articles/115000309865-Why-did-my-SEPA-direct-debit-payment-fail
20. Mollie — Recurring payments : https://docs.mollie.com/docs/recurring-payments
21. GoCardless — Payment : https://docs.gocardless.com/docs/api-reference/payment
22. Stripe — Tarifs moyens de paiement locaux : https://stripe.com/fr/pricing/local-payment-methods
23. GoCardless — Tarifs : https://gocardless.com/fr-fr/tarifs/
24. Mollie — Tarifs : https://www.mollie.com/fr/pricing
25. GoCardless — Mentions légales : https://gocardless.com/fr-fr/legal/
26. Slimpay — Legal notice : https://www.slimpay.com/legal-notice/
27. Mollie — Impressum : https://www.mollie.com/legal/impressum
28. EBICS — Specification : https://www.ebics.org/en/technical-information/ebics-specification
29. CFONB — Protocole EBICS : https://www.cfonb.org/protocole-de-communication-ebics/protocole-de-communication-ebics
30. CFONB — Table de correspondance File Format → BTF v1.2 : https://www.cfonb.org/sites/default/files/documents/Tables%20de%20correspondance%20File%20Format%20vers%20BTF-Business%20Transaction%20Format%20%28EBICS%20v3.0%20et%20suivantes%29%20.pdf
31. CFONB — Guide de mise en œuvre EBICS v2.1.5 : https://www.cfonb.org/files/fichiers/20141029101016_6_10_EBICS_IG_CFONB_VF_2_1_5_2014_06_23.pdf
32. CFONB — Renforcement de la sécurité EBICS : https://www.cfonb.org/protocole-de-communication-ebics/renforcement-de-la-securite-du-protocole-ebics
33. Packagist — ebics-api/ebics-client-php : https://repo.packagist.org/p2/ebics-api/ebics-client-php.json
34. GitHub — ebics-api/ebics-client-php : https://github.com/ebics-api/ebics-client-php
35. GitHub / Packagist — cube43/ebics-client : https://github.com/cube43/ebics-client ; https://repo.packagist.org/p2/cube43/ebics-client.json
36. Collectivités locales — Migration du prélèvement : https://www.collectivites-locales.gouv.fr/les-operations-necessaires-la-migration-du-prelevement
37. Collectivités locales — M57 tome III protocoles informatiques 2026 : https://www.collectivites-locales.gouv.fr/files/files/2.%20G%C3%A9rer%20les%20finances%20publiques%20locales/1.%20Le%20budget/3.%20Instructions%20budg%C3%A9taires%20et%20comptables/Le%20r%C3%A9f%C3%A9rentiel%20M57/2026/M57%20tome%20III%20protocoles%20informatiques%202026.pdf
38. Collectivités locales — FAQ régies : https://www.collectivites-locales.gouv.fr/FAQ/regies-davances-et-de-recettes-foire-aux-questions
39. Collectivités locales — Compte DFT : https://www.collectivites-locales.gouv.fr/le-compte-de-depots-de-fonds-au-tresor-un-outil-efficace-pour-securiser-et-optimiser-le
40. EPC — SDD Core C2PSP IG 2025 v1.0 : https://www.europeanpaymentscouncil.eu/sites/default/files/kb/file/2024-11/EPC130-08%20SDD%20Core%20C2PSP%20IG%202025%20V1.0%20.pdf
41. EPC — SDD Core Rulebook 2025 v1.0 : https://www.europeanpaymentscouncil.eu/sites/default/files/kb/file/2024-11/EPC016-06%202025%20SDD%20Core%20Rulebook%20version%201.0.pdf

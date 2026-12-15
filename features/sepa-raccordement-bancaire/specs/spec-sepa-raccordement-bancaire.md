# Spec — sepa-raccordement-bancaire

**Statut :** validée (CP-1, Maxime, 15/12/2026) — U-1 et U-2 (Stripe) à lever avant le plan du lot 2 ; U-3 (NF525 et extourne) tranché par l'architecte avant le plan du lot 1
**Auteur :** Claude Code, sur les arbitrages de Maxime (découverte du 14/12/2026, Q1 à Q9 au journal `impl/impl-all.md`)
**Date :** 2026-12-14
**Issue :** #387 — **PR :** #395
**Faits :** `refs/faits-existant.md` (inventaire de l'existant) · `refs/comparatif-raccordements.md` (prestataires, EBICS, régies, formats — sources officielles)

## Contexte & problème

Fluvia sait gérer des mandats, préparer un échéancier et générer un fichier de prélèvement pain.008, mais **rien ne part réellement à la banque et rien n'en revient** :

- l'envoi passe par un adaptateur factice qui refuse en préprod/prod (503) — `CollecteurSepaStubAdapter`, `services.yaml:265-276` ;
- les retours ne sont jamais lus — `RetourSepaInterface::relever()` n'a aucun appelant ;
- **l'encaissement est compté à la transmission, pas à la confirmation** : l'échéance passe « prélevée » et l'écriture 512/411 est passée dès l'envoi (`GenerationRemiseHandler` l.~203-243, `SettleInstallmentInvoiceOnCollecteListener`), sans extourne en cas de rejet ;
- deux voies de rejet aux effets différents : la saisie à l'écran (`DeclarerRejetSepaProcessor`) ouvre un impayé sans toucher l'échéance ni l'abonnement ni l'accès ; seule la simulation fitness (`SimulerRejetProcessor`) marque l'abonnement « impayé » ;
- le compteur `nbCollectesReussies` n'est plus tenu : tout part en FRST.

Chaque établissement porte déjà **son propre** identifiant de créancier (ICS) et son compte créancier (`ConfigCreancierSepa`, une par établissement, variante `Regie` ou `Prive`). Les deux concurrents étudiés (Eversports, Sportigo) prélèvent réellement : c'est le cœur de l'abonnement récurrent.

**Décision D112 levée.** D112 gardait les bouchons SEPA « jusqu'au premier client qui réclame le prélèvement réel ». Maxime lève cette condition le 14/12/2026 : le raccordement se fait sans attendre un client daté. À consigner en décision (DECISIONS.md) avec ce chantier.

## Objectifs (Goals)

**Socle commun (tous connecteurs)**

- **G-1 — L'argent est compté quand la banque l'a confirmé.** Une remise transmise n'est pas encaissée. L'échéance reste « transmise » jusqu'au retour bancaire ; elle passe « prélevée » et l'encaissement comptable (512/411) s'écrit **à la confirmation** seulement. Un rejet, même tardif (après échéance, camt.054), **extourne** l'encaissement déjà écrit. Le compteur de prélèvements réussis du mandat s'incrémente à la confirmation et se décrémente au rejet, pour que la séquence FRST/RCUR soit juste.
- **G-2 — Un raccordement par établissement.** Chaque établissement choisit son connecteur : **fichiers** (défaut), **Stripe**, ou **banque en EBICS**. Le choix, les identifiants et les clés sont propres à l'établissement, jamais partagés entre établissements, jamais dans le dépôt, chiffrés au repos et jamais renvoyés par l'API. Changer de connecteur n'est possible que sans remise en cours.
- **G-3 — Remise préparée seule, validée par un humain.** À la date de prélèvement de l'établissement, Fluvia prépare la remise (lignes, montants, total). L'exploitant la voit et la **valide en un clic** ; rien ne part sans validation. Sans validation à J-1 de la date limite de présentation, une alerte part aux personnes habilitées. Une remise non validée n'est jamais envoyée d'office.
- **G-4 — Une seule voie de rejet, quel que soit le canal.** Qu'il vienne d'un fichier importé, de Stripe, d'EBICS ou d'une saisie à l'écran, un rejet produit **les mêmes effets** : échéance « rejetée », abonnement « impayé », **accès bloqué immédiatement** jusqu'à régularisation à l'accueil, encaissement extourné (G-1), incident de recouvrement ouvert avec le motif bancaire. La simulation fitness rejoint cette voie. Le même retour reçu deux fois ne produit ses effets qu'une fois.

**Connecteurs**

- **G-5 — Connecteur fichiers (défaut, et voie des régies).** L'exploitant télécharge le pain.008 validé (existant) et le dépose lui-même (banque ou DGFiP). Il **importe** ensuite dans Fluvia le fichier de retours de sa banque : **pain.002** (rejets avant règlement) et **camt.054** (impayés après échéance). Fluvia rapproche chaque retour de sa ligne par la référence de bout en bout (endToEndId) et le mandat, applique G-1/G-4, et rend un rapport ligne par ligne (appliqué / déjà appliqué / inconnu / refusé). Un fichier d'un autre établissement est refusé.
- **G-6 — Connecteur Stripe (privé).** L'exploitant raccorde son propre compte Stripe à Fluvia (Stripe Connect, frais directs sur le compte de l'exploitant). Ses mandats existants y sont importés en gardant leur référence (RUM) et son ICS. À la validation (G-3), Fluvia crée les prélèvements chez Stripe ; les confirmations et rejets reviennent par notifications signées de Stripe et passent par G-1/G-4. Les motifs de rejet Stripe sont traduits dans les motifs de Fluvia.
- **G-7 — Connecteur EBICS (banque de l'exploitant, privé ou régie).** Fluvia dépose la remise validée à la banque de l'exploitant par EBICS (ordre BTU, service SDD) et relève les retours (BTD : pain.002 et camt.054), qui passent par le même lecteur que G-5. L'initialisation (certificats, INI/HIA, clés de la banque) est guidée à l'écran ; le mode test de la banque est utilisable. **Préalable : Fluvia en PHP 8.5** (#396), la bibliothèque `ebics-api/ebics-client-php` ≥ 3.1 l'exigeant.

**Écran et traçabilité**

- **G-8 — L'exploitant voit l'état réel.** L'écran Prélèvements montre pour chaque remise son état réel (préparée, validée, transmise, confirmée en partie ou en totalité, rejets), permet de valider, de relancer un envoi échoué, d'importer un fichier de retours, et de configurer son connecteur. Le texte qui annonce aujourd'hui « remises envoyées à la banque » ne dit plus rien de faux.
- **G-9 — Tout se trace.** Chaque validation, envoi, retour appliqué ou refusé, changement de connecteur et extourne est journalisé (qui, quand, quoi), dans le périmètre de l'établissement.

## Hors périmètre

- Paiement par carte en ligne et PayFiP (#339) — même si Stripe pourrait plus tard servir aux deux.
- GoCardless, Slimpay, Mollie : connecteurs possibles plus tard, derrière les mêmes ports.
- Raccordement automatique à la DGFiP : aucun canal automatisé ni environnement de test n'a été trouvé (comparatif §3). Les régies passent par G-5, ou G-7 si leur compte est dans une banque classique.
- **La montée en PHP 8.5** elle-même : chantier #396, préalable au lot EBICS.
- La représentation **automatique** d'un prélèvement rejeté : l'accès est coupé et l'impayé ouvert (G-4) ; la régularisation se fait à l'accueil. La représentation programmée existante reste en saisie manuelle.
- Les relances multicanal (`RevenueRecovery`) au-delà de ce qu'elles font déjà sur un incident d'impayé.
- Le prélèvement interentreprises (SEPA B2B) : SEPA Core seulement.

## Parcours utilisateur / UX

Écran Prélèvements existant (`PrelevementsSepa.jsx`), enrichi — maquettes à faire valider par `/concevoir-ui` avant le lot écran :

1. **Raccordement** (onglet Créancier) : choix du connecteur (fichiers / Stripe / EBICS) ; Stripe : bouton « Raccorder mon compte Stripe » puis retour dans Fluvia ; EBICS : identifiants de la banque, génération des certificats, lettre d'initialisation à signer, état « en attente de la banque » puis « actif ».
2. **Remise du mois** : bandeau « Remise du JJ/MM prête : N prélèvements, X € — Valider l'envoi » ; détail ligne par ligne ; après validation, état « transmise » puis « confirmée » / « N rejets ».
3. **Retours** (connecteur fichiers) : « Importer un fichier de retours » → rapport ligne par ligne.
4. **Rejet** : la ligne passe « rejetée » avec le motif ; l'abonné apparaît « impayé — accès bloqué » ; à l'accueil, la régularisation débloque l'accès.
5. Cas d'erreur : envoi refusé par la banque ou Stripe (message clair, bouton « Relancer ») ; fichier illisible ou d'un autre établissement (refus, rien appliqué) ; connecteur non configuré (la remise reste téléchargeable).

## Contraintes & décisions techniques connues

- Ports existants à garder : `CollecteurSepaInterface` (envoi) et `RetourSepaInterface` (retours) ; le connecteur de l'établissement est résolu par établissement, pas par un alias global. Les adaptateurs factices restent pour les tests.
- pain.008.001.02 généré par `Pain008Generator` (existant) ; retours à lire : pain.002 (version à fixer sur la fiche) et camt.054 (CFONB, service RDD). Ordres EBICS : BTU SDD GLB/COR (remise), BTD PSR (pain.002), BTD RDD (camt.054) — table CFONB v1.2.
- IBAN débiteurs déjà chiffrés (`SEPA_IBAN_KEY`) et tokenisés ; mêmes exigences pour les secrets de connecteur (jetons Stripe, clés et certificats EBICS) : par établissement, chiffrés, hors dépôt, jamais exposés.
- Cloisonnement : `PerimetreSepaExtension` et contrôle par ID sur l'objet visé — à étendre aux nouvelles entités (configuration de connecteur, imports de retours, journal).
- Notifications Stripe : signature vérifiée, idempotence par identifiant d'événement, rattachement au compte connecté de l'établissement.
- Écritures comptables d'encaissement et d'extourne : par la chaîne existante (`ReglementFactureHandler`, facturation scellée) — aucune écriture hors de cette chaîne.
- Migrations écrites à la main ; requêtes paramétrées.
- Aucune API tierce de mémoire : fiches `docs/references/` à produire (symfony/http-client, symfony/messenger si envoi asynchrone, Stripe SEPA Debit + Connect + webhooks, ebics-client-php, ISO 20022 pain.002/camt.054).

## Points UNVERIFIED (bloquants pour CP-1)

- [ ] **U-1 Stripe, import de mandats sur un compte connecté avec l'ICS de l'exploitant** — documenté pour un compte Stripe, non confirmé pour un compte connecté en Connect. À faire confirmer par Stripe (ou à lever par le bac à sable). Si non : G-6 retombe sur l'ICS de Stripe et une re-signature des mandats → décision de Maxime.
- [ ] **U-2 Stripe, entité et régulateur pour la France** (page des licences inaccessible lors du relevé).
- [ ] **U-3 NF525 et extourne** : l'effet d'une extourne d'encaissement sur une facture d'échéance déjà réglée et scellée n'est pas établi (aucun code NF525 dans Sepa/Membership/Recouvrement). À trancher par l'architecte avec la chaîne Facturation avant le plan ; si une extourne est impossible sans avoir, G-1 devient « avoir + nouvelle échéance due ».

Non bloquants (à lever pendant la construction) :

- U-4 Contrat EBICS de test auprès d'une banque (E-2, BLOQUEURS-EXTERNES) — nécessaire au témoin réel de G-7, pas à sa construction.
- U-5 Format exact des retours fournis aux régies par la DGFiP (DVPWeb) — G-5 lit pain.002 et camt.054 ; un autre format serait un ajout.
- U-6 Lien exact entre un incident d'impayé et `RevenueRecovery`.

## Critères d'acceptation

- **G-1** : une remise transmise ne crée aucune écriture d'encaissement ; un retour de confirmation la crée ; un rejet après confirmation l'extourne. Test : FRST puis RCUR sur un mandat après une confirmation ; retour à FRST si l'unique prélèvement réussi est rejeté.
- **G-2** : deux établissements avec deux connecteurs différents ; aucun ne voit ni n'utilise la configuration de l'autre (test de cloisonnement, garde-fous verts) ; aucun secret dans une réponse d'API (test) ni dans le dépôt (garde-fou secrets).
- **G-3** : la tâche planifiée prépare la remise à la bonne date ; sans validation, rien n'est transmis (test) et l'alerte J-1 part ; avec validation, transmission.
- **G-4** : pour chacun des quatre canaux (fichier, Stripe, EBICS, saisie), un rejet produit échéance rejetée + abonnement impayé + accès refusé au contrôle d'accès + extourne + incident ; un retour rejoué n'a aucun effet supplémentaire.
- **G-5** : import d'un pain.002 et d'un camt.054 d'exemple (jeux tirés des guides officiels) → rapport ligne par ligne exact ; fichier d'un autre établissement refusé sans effet.
- **G-6** : en bac à sable Stripe, raccordement d'un compte, import d'un mandat, prélèvement réussi (confirmation appliquée) et prélèvement en échec (rejet appliqué) de bout en bout ; notification à signature invalide refusée.
- **G-7** : contre l'environnement de test EBICS d'une banque (ou, à défaut, un serveur EBICS de test documenté), dépôt BTU accepté et relevé BTD lu ; sans contrat de test, le témoin reste ouvert et G-7 n'est pas déclaré livré.
- **G-8** : chaque état de remise est visible et exact ; l'écran ne dit plus « envoyées à la banque » avant transmission réelle.
- **G-9** : chaque action listée produit une entrée de journal dans le bon établissement.

## Découpage proposé (chaque lot vert et fusionnable seul)

1. **Lot 1 — Socle et fichiers** : G-1, G-3, G-4, G-5, G-8 (part fichiers), G-9. Corrige le défaut d'encaissement et unifie les rejets ; utile tout de suite à tous, régies comprises.
2. **Lot 2 — Stripe** : G-2, G-6, G-8 (part Stripe). Démarre en parallèle du lot 1 une fois le modèle d'états du socle figé au plan.
3. **Lot 3 — EBICS** : G-7, après #396 (PHP 8.5).

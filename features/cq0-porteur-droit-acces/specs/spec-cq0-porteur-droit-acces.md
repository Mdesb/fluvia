# Spec — cq0-porteur-droit-acces

**Statut :** validée (CP-1, Maxime, 29/11/2026)
**Auteur :** Claude Code, pour Maxime
**Date :** 2026-11-29
**Issue :** #364 (option D3-B de la PR #356)

## Contexte & problème

La reprise initiale (PR #356) crée des cartes d'abonnement et des cartes à entrées qui ne sont
rattachées à personne : `DroitAcces` ne porte aucun porteur (VERIFIED,
`app/src/Acces/Entity/DroitAcces.php`) et le docblock de `AccessRightRowImporter` renvoie à CQ-0.
Au guichet, le seul lien carte → client passe par la vente d'origine (`DroitAcces.billetSupportRef`
→ `BilletSupport` → `Vente.client`, VERIFIED, `RechercheSupportParSupport::clientPourSupport`). Une
carte reprise n'a pas de vente : la recherche par n° de carte ne la retrouve jamais, et la fiche
client n'affiche aucune carte (aucun appel en ce sens dans `frontend/src/pages/Clients.jsx`,
VERIFIED).

Pour la CAMVS (mise en service visée le 01/04/2027), l'agent doit voir sur la fiche d'un abonné ses
cartes reprises. D24 (DECISIONS.md, pt 3) fixe le cadre : le rattachement est **facultatif au
niveau du modèle** ; la carte d'entrées piscine reste volontiers au porteur.

Arbitrages de Maxime (29/11/2026) :
- le porteur est la **fiche client** (`Client`), pas le bénéficiaire ;
- une référence client introuvable à l'import **n'empêche pas** la reprise : la carte est importée
  au porteur, et la ligne est signalée ;
- la fiche client montre les cartes **de tout le groupe** ;
- la vente au guichet à un client identifié pose le lien **dès maintenant**, sans rétro-population.

## Objectifs (Goals)

- **G-1 — Un droit d'accès peut avoir un porteur.** `DroitAcces` gagne un porteur facultatif : un
  `Client`. Invariant serveur : le client appartient au **groupe** de l'établissement du droit.
  Sans porteur, rien ne change (carte au porteur, comme aujourd'hui).
- **G-2 — L'import des cartes rattache.** Les types `subscribers` et `card_credits` acceptent une
  colonne facultative `clientExternalRef` :
  - vide ou absente → carte au porteur ;
  - renseignée et trouvée parmi les clients **du groupe** de l'établissement du lot (par
    `Client.externalRef`, unique par groupe) → carte rattachée ;
  - renseignée et introuvable ou ambiguë dans le groupe (jamais reprise, anonymisée ou fusionnée,
    ou désignant plusieurs clients du groupe — E1) → la carte est **quand même
    importée, au porteur**, et la ligne est **signalée en avertissement** dans le rapport de
    validation et après application. L'avertissement ne bloque ni la validation ni l'application.
    Le message ne dit rien d'un client d'un autre groupe.
- **G-3 — L'annulation reste exacte.** Annuler un lot de cartes retire ses cartes et donc leurs
  liens. Annuler un lot de **clients** est refusé (409, message clair) tant qu'un droit d'accès a
  pour porteur un client de ce lot ; annuler d'abord le lot de cartes lève le refus.
- **G-4 — La vente au guichet pose le lien.** Une vente à un client identifié qui crée un droit
  d'accès lui donne ce client pour porteur. Une vente anonyme ne pose rien. Les ventes passées ne
  sont pas reprises.
- **G-5 — La fiche client montre ses cartes.** Un bloc « Cartes et titres » liste les droits dont
  le client est porteur, **sur tout le groupe** : n° de support, produit, établissement, validité
  (début, fin), crédit restant pour une carte à entrées, état (actif, échu, bloqué). Seuls
  figurent les droits des établissements où l'utilisateur a le droit de lire le contrôle d'accès ;
  les autres ne sont ni listés ni comptés (aucune fuite d'existence). État vide explicite.
- **G-6 — Rattacher ou détacher à la main.** Depuis la fiche client, un agent autorisé saisit un
  n° de carte pour la rattacher à ce client (cas des cartes reprises au porteur), ou détache une
  carte rattachée. Refus si la carte est d'un établissement hors de son périmètre, si elle a déjà
  un autre porteur (détacher d'abord), ou si elle n'existe pas — sans dire où elle existe. Chaque
  geste est tracé au journal d'audit.
- **G-7 — La recherche par n° de carte trouve les cartes rattachées.** La recherche de client par
  « N° de carte » et la vérification `POST /clients/{id}/rattacher-support` regardent d'abord le
  porteur du droit, puis, à défaut, la vente d'origine.
- **G-8 — RGPD.** L'export des données d'une personne liste ses cartes. L'anonymisation laisse le
  lien vers la fiche anonymisée (historique). Le registre des traitements (T1, T4) mentionne le
  lien.
- **G-9 — Rien ne sort.** Le porteur n'est exposé ni au terminal (snapshot), ni à l'API partenaire,
  ni dans les passages ; ajouter ou retirer un porteur ne change aucune décision d'accès et ne fait
  pas avancer la version de projection des terminaux.

## Ajustements découverts en construction (rétropropagation du 29/11/2026)

Validés par Maxime à la vérification spec ↔ code. Ils complètent les objectifs ci-dessus.

- **E1 (G-2)** — Le message d'avertissement est « ligne N : client REF introuvable ou ambigu dans le
  groupe, carte reprise au porteur ».
- **E2 (G-2)** — La référence se résout par `Client.externalRef` **ou**, pour un client repris par un
  lot `customers`, par la clé d'origine conservée dans `ImportedEntityRef`, cherchée dans tous les
  établissements du groupe du lot. VERIFIED : `CustomerRowImporter` ne pose pas `Client.externalRef`.
  Une clé qui désigne deux clients différents du groupe est ambiguë et ne rattache personne.
- **E3 (G-4)** — Le porteur est posé à la **première** projection du billet, une fois l'appairage
  réussi. Une recharge ne le pose pas de nouveau : elle ne ré-attache pas une carte détachée à la main
  et ne donne pas au payeur d'une recharge une carte qui n'est pas la sienne. Un refus de l'entité
  (client d'un autre groupe) ne bloque jamais la vente.
- **E4 (G-6)** — Rattacher une carte à une fiche anonymisée ou fusionnée est refusé (422). Rattacher
  de nouveau la même carte au même client est idempotent (200, un seul audit).
- **E5 (G-7)** — Le porteur n'est retrouvé par n° de carte que si l'appelant a `acces.lire` sur
  l'établissement du droit ; sinon la recherche retombe sur la vente d'origine, sans rien dire de la
  carte. Un appairage révoqué ne désigne plus personne. `rattacher-support` répond 404, comme pour un
  support inconnu, quand le client trouvé est hors du groupe de la fiche.
- **E6 (G-4)** — Les cartes et bracelets physiques vendus ne créent pas de droit à la vente : aucun
  porteur n'est posé à ce moment ; le rattachement manuel (G-6) les relie.
- **E7 (G-6)** — Rattacher exige `crm.modifier`, `acces.appairer` **et** `acces.lire` sur
  l'établissement de la carte, et une carte à l'appairage actif ; détacher exige `crm.modifier` et
  `acces.appairer`.
- **E8 (G-3)** — Le message du 409 ne nomme ni la carte ni son établissement ; il dit d'annuler
  d'abord les lots de cartes concernés.
- **E9 (G-2)** — Les avertissements sont recalculés à l'application ; le lot garde ceux de l'instant
  d'application.

## Hors périmètre

- Le **bénéficiaire** (membre de famille) comme porteur, et le rattachement obligatoire des cartes
  de séances nominatives (CQ-6).
- La **rétro-population** des cartes déjà vendues au guichet.
- Les abonnements à prélèvement SEPA (`Membership`), les types `products`, `tariffs`, `staff`,
  le format XLSX.
- Toute modification de la décision d'accès au tourniquet.

## Parcours utilisateur / UX

**Reprise initiale.** Les colonnes attendues des deux types affichent `clientExternalRef
(facultatif)`. Le rapport de validation sépare les **erreurs** (bloquantes, rouge) des
**avertissements** (« ligne 12 : client CLI-0042 introuvable ou ambigu dans le groupe, carte reprise au porteur »). Après
application, le lot garde ses avertissements, consultables.

**Fiche client.** Bloc « Cartes et titres » sous les abonnements : un tableau (n°, produit,
établissement, validité, crédit, état). Bouton « Rattacher une carte » (champ n° de carte,
validation, message d'erreur en ligne) et action « Détacher » par ligne, avec confirmation. Bloc
masqué si le module contrôle d'accès est éteint ; actions masquées sans le droit.

## Contraintes & décisions techniques connues

- **Zone sensible** : cloisonnement multi-tenant, données personnelles, crédits. Relecture et
  sécurité en mode adversarial.
- **Asymétrie de cloisonnement** (VERIFIED) : `DroitAcces` est cloisonné par établissement
  (`PerimetreAccesExtension`), `Client` par groupe (`PerimetreCrmExtension`). La lecture de G-5
  passe par le filtre d'établissement du droit, jamais par le seul client.
- **Forme du lien** : au plan. Si ce n'est pas une association Doctrine, `ReverseReferenceChecker`
  ne la voit pas (son docblock le dit) et G-3 exige un contrôle explicite.
- D2 (modules par événements) : le plan dit comment Acces connaît un client sans couplage direct,
  ou justifie l'exception (précédent : `Membership.payeur`).
- Migration **écrite à la main** (`--dump-sql` avant, absence de dérive après), colonne nullable,
  index sur le porteur.
- Le cadre d'import n'a pas d'avertissements aujourd'hui (`validate()` rend `ligne => message`,
  `ImportBatch.errors`, VERIFIED) : G-2 en ajoute la notion.
- Droits : rattacher et détacher exigent `acces.appairer` sur l'établissement de la carte **et**
  `crm.modifier` ; lire le bloc exige `crm.lire` et `acces.lire` par établissement.

## Points UNVERIFIED (bloquants pour CP-1)

- [x] Aucun. Les droits de G-6 (`acces.appairer` + `crm.modifier`) sont confirmés au CP-1 ; voir E7.

## Critères d'acceptation

- G-1 : un droit créé avec un client d'un autre groupe est refusé côté serveur (test).
- G-2 : un lot de trois lignes (client trouvé, colonne vide, client introuvable) s'applique ; trois
  cartes ; une seule rattachée ; un avertissement nommant la ligne 3 ; un client d'un autre groupe
  portant la même référence n'est pas rattaché (test de cloisonnement à deux groupes).
- G-3 : annuler le lot clients → 409 ; annuler le lot cartes puis le lot clients → OK.
- G-4 : une vente identifiée d'un abonnement → droit avec porteur ; une vente anonyme → sans.
- G-5 : un utilisateur sans `acces.lire` sur l'établissement B ne voit pas la carte de B sur la
  fiche ; avec, il la voit, établissement indiqué.
- G-6 : rattacher une carte d'un établissement hors périmètre → refus sans indication ; une carte
  déjà portée → refus ; audit écrit à chaque geste.
- G-7 : la recherche par n° de carte retrouve un client dont la carte est reprise et rattachée.
- G-8 : l'export d'un client porteur contient sa carte ; après anonymisation, le lien demeure.
- G-9 : le snapshot terminal et l'API partenaire n'ont pas de champ porteur ; la version de
  projection n'avance pas au rattachement.

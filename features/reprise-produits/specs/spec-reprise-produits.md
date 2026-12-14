# Spec — reprise-produits

**Statut :** validée (CP-1, Maxime, 02/12/2026)
Rétropropagation du 10/12/2026 (E1–E12, validée par Maxime).
**Auteur :** Claude Code, pour Maxime
**Date :** 2026-12-02
**Issue :** #348 (lot A de la suite : produits ; lot B tarifs, lot C personnel à suivre)

## Contexte & problème

La reprise initiale sait reprendre les clients, les abonnements en cours et les soldes de cartes
(`ImportType` : customers, subscribers, card_credits, VERIFIED `app/src/Import/Enum/ImportType.php`).
Les produits n'en font pas partie : le type `products` est en commentaire, et
`SPEC-REPRISE-INITIALE.md` §4 le place en deuxième position (« catalogue, avec ses catégories
comptables »). Or les reprises d'abonnés et de cartes exigent que leurs produits existent déjà
(colonne `produit` = `Produit.code`, lié à l'établissement du lot, VERIFIED
`AccessRightRowImporter.php`). Pour la CAMVS (mise en service visée le 01/04/2027, date cible du
#348 : 28/02/2027), un exploitant doit donc pouvoir reprendre son catalogue par fichier plutôt que
de le ressaisir produit par produit.

Faits relevés sur l'existant : `features/reprise-produits/refs/faits-existant.md`.

Arbitrages de Maxime (02/12/2026) :
- un produit repris arrive **toujours en brouillon** ;
- la clé d'une ligne est la **référence d'origine** (`externalRef`, obligatoire) ; le **code produit**
  est facultatif et généré s'il est vide ;
- une **catégorie comptable** introuvable est une **erreur bloquante** ; aucune catégorie n'est créée ;
- **tous les types** de produit sont acceptés, avec des colonnes facultatives pour la carte et la
  périodicité de l'abonnement ;
- au **rejeu**, un produit encore en brouillon est mis à jour ; publié ou archivé, la ligne est
  ignorée avec un avertissement ;
- reprendre des produits exige les droits d'import **et** `offre.creer` ;
- le fichier ne porte **ni taux de TVA ni compte comptable** : la catégorie décide (D123).

## Objectifs (Goals)

- **G-1 — Un type d'import `products`.** La reprise initiale propose « Produits ». Le lot suit le
  cadre existant : dépôt d'un CSV, validation sans écriture (tout le fichier est refusé à la
  première erreur), application, annulation. Un fichier de plus de 5 000 lignes est refusé en bloc
  (erreur de lot, ligne 0), sans autre contrôle (arbitrage sécurité du 02/12 : borner le sondage des
  codes ; ajusté en construction, E3).
- **G-2 — Les colonnes.**
  - Obligatoires : `externalRef` (référence de l'ancien logiciel, unique dans le fichier),
    `libelle`, `type` (code d'un type de produit existant, par exemple `entree_unitaire`,
    `abonnement`, `carte`, `prestation`).
  - Facultatives :
    - `code` : le code produit ; vide → généré comme à l'écran ;
    - `categorieComptable` : libellé d'une catégorie comptable commune ou locale à l'établissement ;
    - `canaux` : parmi `guichet`, `en_ligne`, `borne` (valeurs de l'enum `Canal`), séparés par `|`, casse ignorée ;
    - `description` ;
    - pour un type à carte : `entreesPayees`, `entreesCreditees`, `validiteJours` ;
    - pour un type à formule : `periodicite` (`mensuel`, `annuel`, casse ignorée).
  - Bornes (ajusté en construction : revue sécurité) : `externalRef` 190 caractères, `code` 64, `type` 48,
    `categorieComptable` 120, `libelle` 255, `description` 2000 ; `validiteJours` ≤ 36 500, entrées
    ≤ 100 000 ; `entreesCreditees` ≥ `entreesPayees` ; `entreesCreditees` ou `validiteJours` sans
    `entreesPayees` refusés.
  - Un `externalRef`, un libellé ou une description qui commence par `=`, `+`, `@`, une tabulation, un
    retour chariot ou un saut de ligne est refusé (injection de formule ; `-` permis).
  - Une valeur hors liste, un type inconnu, un nombre non entier ou non positif, une colonne de
    carte sur un type sans carte (ou de formule sur un type sans formule) est une erreur qui nomme
    la ligne.
- **G-3 — La catégorie comptable.** Elle se résout par libellé, parmi les catégories comptables
  communes et locales de l'établissement du lot. Introuvable, ou portée par plusieurs catégories (ambiguë), → erreur qui nomme la ligne et le
  libellé (ajusté en construction : sinon le choix serait arbitraire). Vide → le produit arrive sans catégorie (il ne pourra pas être publié tant qu'on ne lui
  en donne pas). Aucune catégorie n'est jamais créée (D93).
- **G-4 — Toujours en brouillon, toujours sur l'établissement.** Un produit repris est créé en
  brouillon, rattaché au seul établissement du lot — jamais au socle (D92), jamais à un
  établissement lu dans le fichier (D41). Sa publication passe ensuite par l'écran habituel et ses
  contrôles (prix, site, canal, catégorie, carte, formule).
- **G-5 — Le code produit.** Un `code` fourni est repris tel quel s'il est libre. Déjà pris, où que
  ce soit sur la plateforme, → erreur « code indisponible » qui nomme la ligne, sans dire où ni par
  qui il est utilisé. Deux lignes du fichier avec le même code → erreur. Un code fourni ne
  contient que lettres, chiffres, point, tiret, souligné, 64 caractères au plus (ajusté en
  construction : revue adversariale). Le rapport après
  application donne, pour chaque ligne, le code final (utile aux fichiers d'abonnés et de cartes) ; ce
  rapport est conservé sur le lot (`ImportBatch.report`, clé 0 = résumé), lu avec le contenu du lot
  (groupe `import_batch:read_content`, jamais dans la liste), remis à nul à l'annulation car il
  décrirait des produits supprimés ; bouton « Rapport » à l'écran (ajusté en construction : sans lui,
  le code généré n'était visible qu'une fois ; le groupe borne le volume des listes).
- **G-6 — Le rejeu.** Une ligne dont la référence d'origine est déjà connue sur l'établissement :
  - produit en brouillon → il est mis à jour (libellé, catégorie, canaux, description, carte,
    périodicité ; ni le type ni le code ne changent) ;
  - produit publié ou archivé → la ligne est ignorée et signalée en avertissement ; elle ne bloque
    pas le reste du fichier ;
  - produit connu mais qui n'est plus rattaché au seul établissement du lot → ignoré de la même façon,
    message neutre (« produit introuvable sur cet établissement »), sans dire qu'il existe ailleurs
    (cloisonnement) ;
  - une colonne facultative vide laisse la valeur en place ; les colonnes `type` et `code` du fichier
    sont ignorées, les contrôles de facette jugent sur le type réel ; si le produit derrière une
    référence a disparu, la ligne le recrée (ajusté en construction).
- **G-7 — L'annulation reste sûre.** Annuler un lot de produits supprime les produits qu'il a
  créés (avec leur carte et leur formule) et leurs références d'origine. Elle est refusée (409,
  message clair) dès qu'un de ces produits a servi : vente, droit d'accès (abonnement ou carte
  repris), tarif, panier, ou toute autre donnée qui le désigne, y compris par une référence que
  Doctrine ne voit pas. Les mises à jour d'un rejeu ne sont pas défaites ; annuler le lot d'origine
  supprime les produits qu'il a créés, même mis à jour depuis par un rejeu (le rapport du rejeu reste
  affiché). Le contrôle est refait dans la transaction de suppression, sous verrou ; le plafond de
  5 000 lignes vaut aussi pour l'annulation (ajusté en construction).
- **G-8 — Les droits.** Valider et appliquer un lot de produits exigent les droits d'import
  habituels **et** `offre.creer` sur l'établissement ; annuler exige `import.revert` **et**
  `offre.creer`. Sans `offre.creer`, le refus est le même que pour un droit d'import manquant. Sans `offre.creer`,
  les lots de produits sont aussi invisibles en lecture (404 sur le lot, absents de la liste) ; valider,
  appliquer et annuler restent en 403 (D139 ; sinon un agent sans droit verrait le contenu d'un lot de
  catalogue).
- **G-9 — L'écran.** « Produits » apparaît dans la liste des types de la reprise, avec ses colonnes
  attendues (obligatoires et facultatives). Le rapport sépare les erreurs (bloquantes) des
  avertissements (lignes ignorées au rejeu).

## Hors périmètre

- Les **prix** et grilles tarifaires (lot B, `tariffs`), donc toute publication par l'import.
- Le **personnel** (lot C, `staff`).
- Le **taux de TVA**, le **compte comptable** et la règle de produits constatés d'avance du
  produit : ils se règlent à l'écran compta.
- La formule au-delà de la périodicité (SEPA, engagement, renouvellement, jour de prélèvement),
  le stock d'un article de boutique, les photos, options, compléments, champs personnalisés,
  catégories marketing et rayon, libellés traduits (seul le français est repris).
- Les **zones d'accès** d'un produit (nécessaires aux reprises d'abonnés et de cartes) : elles se
  posent à l'écran du produit.
- Un catalogue de **groupe** ou multi-sites : un produit repris appartient au seul établissement du
  lot.
- La création d'un type de produit, le format XLSX.

## Parcours utilisateur / UX

**Reprise initiale → Produits.** L'agent choisit « Produits », lit les colonnes attendues, dépose son
CSV. Le rapport de validation liste les erreurs (rouge, bloquantes : « ligne 7 : catégorie
comptable « Piscine » introuvable ») et les avertissements (« ligne 12 : produit déjà publié, ligne
ignorée »). Après application, le lot affiche le nombre de produits créés et mis à jour, et le code
de chaque produit. Les produits apparaissent dans le catalogue, en brouillon, où l'agent complète
tarifs, zones d'accès et formule avant de publier.

Pas de nouvel écran : `Imports.jsx` s'étend de façon déclarative (`TYPES`, `COLONNES`).

## Contraintes & décisions techniques connues

- **Zone sensible** : base (migration), cloisonnement multi-tenant (`Produit` n'a ni groupe ni
  établissement en propre, seulement un rattachement M2M ; vide = socle visible de tous),
  catalogue qui alimente la caisse et la TVA. Relecture et sécurité en mode adversarial.
- **Écriture directe** : l'import ne passe pas par `ProduitProcessor`. Il doit reproduire ce que
  celui-ci garantit (libellé de recherche, code généré, rattachement à l'établissement) sans
  contourner la garde de publication (jamais `setStatut(Publie)`). Le plan dit s'il réutilise les
  services d'Offre ou justifie l'écriture directe (même dette que `CustomerRowImporter`, D2).
- **Retour arrière** : `ReverseReferenceChecker` ne voit pas `LigneVente.produit`,
  `DroitAcces.produitRef` ni les autres références `Uuid` nues (VERIFIED) : `isReferenced` les
  contrôle explicitement. Le plan en dresse la liste complète.
- **Migration écrite à la main** : `Produit.importBatchRef` (`?Uuid` nu, jamais une relation, D2),
  nullable, `--dump-sql` avant, absence de dérive après.
- **Avertissements** : le cadre en gagne la notion avec `RowWarningsInterface` /
  `ImportBatch.warnings` (CQ-0, #383, fusionnée). Le plan s'appuie sur elle.
- **Migration du rapport** (ajoutée en construction, E1) : `ImportBatch.report`, JSON nullable, écrite à
  la main comme la précédente.
- **Clé d'idempotence** : `ImportedEntityRef` (établissement, type, référence), comme les clients
  (D100).

## Points UNVERIFIED (bloquants pour CP-1)

- [x] Aucun bloquant. À vérifier au plan, sans changer le *quoi* :
  - les types de produit semés en production (le fichier les vise par code) ;
  - le format de la validité d'une carte (`CarteMultiEntrees.validiteDuree`) pour `validiteJours` ;
  - le message actuel de l'écran produit sur un code déjà pris (ne rien révéler d'un autre client).

## Critères d'acceptation

- G-1/G-2 : un CSV de quatre lignes (entrée, abonnement mensuel, carte 10 entrées payées 11
  créditées 365 jours, prestation) se valide puis s'applique : quatre produits en brouillon, une
  carte, une formule mensuelle.
- G-2 : un type inconnu, une périodicité hors liste, `entreesPayees` sur une entrée unitaire →
  lot refusé, chaque ligne nommée, rien d'écrit.
- G-3 : une catégorie inconnue → refus ; une catégorie locale d'un **autre** établissement portant
  ce libellé n'est pas retenue (test à deux établissements).
- G-4 : chaque produit est rattaché à l'établissement du lot et à lui seul ; aucun n'est visible
  d'un autre établissement ; aucun n'est publié.
- G-5 : un code déjà utilisé par un produit d'un autre groupe → refus sans nommer ce groupe ; code
  vide → code généré, rendu dans le rapport.
- G-6 : rejouer le fichier après publication d'un des produits → les brouillons sont mis à jour, le
  publié est inchangé et signalé en avertissement.
- G-7 : annuler un lot dont un produit a été vendu, ou a servi à un abonnement repris, ou a reçu un
  tarif → 409 ; sans usage → les produits, leur carte, leur formule et leurs références
  disparaissent.
- G-8 : un utilisateur avec les droits d'import mais sans `offre.creer` → refus à la validation et
  à l'application ; un rôle personnalisé sans `offre.creer` ne peut plus reprendre de produits
  (contrepartie de D139).
- G-9 : l'écran propose « Produits » et affiche ses colonnes ; test du rendu des avertissements.

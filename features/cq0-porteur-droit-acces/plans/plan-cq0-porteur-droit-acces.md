# Plan — cq0-porteur-droit-acces

**Spec :** `features/cq0-porteur-droit-acces/specs/spec-cq0-porteur-droit-acces.md` (CP-1 validé le 29/11/2026)
**Issue :** #364
**Branche :** `feature/cq0-porteur-droit-acces`
**Auteur :** agent `architecte`. Le texte a été recopié par la session, l'agent n'ayant pas d'outil d'écriture.

## 0. Résumé

Une carte, c'est-à-dire un droit d'accès, peut désormais avoir un porteur facultatif : une fiche client. Ce lien se pose de trois façons :
- à la reprise, par une colonne `clientExternalRef` ;
- à la vente au guichet, quand le client est identifié ;
- à la main, depuis la fiche client, qui sert aussi à le retirer.

La fiche client liste les cartes du client sur tout le groupe, sans montrer les établissements que l'agent ne peut pas lire. Le lien n'est jamais envoyé aux bornes ni à l'API partenaire, et il ne change aucune décision d'accès.

Le plan compte 13 étapes, chacune sous 400 lignes de code, et deux migrations écrites à la main.

## 1. Décisions

- **Q-1 (levée : VERIFIED par la session).** Il n'existe pas de manifeste de module `acces` (`app/src/Acces/*Module.php` absent). Le contrôle d'accès est la **capacité** `controle_acces`, celle des entrées de menu Supervision et Badges dans `AppShell.jsx`. Le bloc frontal teste donc `capacites.includes('controle_acces')`, et reste affiché si `capacites` n'est pas un tableau, comme le repli de `isModuleActive`.
- **D-1. Forme du lien.** Le lien est une ManyToOne `?Client $holder` sur `DroitAcces`.
  - Colonne `holder_id` nullable, clé étrangère vers `crm_client`, index `idx_droit_acces_holder`.
  - Raisons :
    - `ReverseReferenceChecker` voit l'association, ce qui suffit à G-3 ;
    - la clé étrangère protège la base ;
    - le précédent existe déjà (`Membership.payeur`) ;
    - Acces importe déjà `Crm\Entity\Beneficiaire`.
  - D2 tient pour les comportements : Crm ne touche jamais `DroitAcces` et passe par un port `App\Crm\Port\ClientCardsInterface`, implémenté dans Acces.
- **D-2. Invariant de groupe.** Il vit dans l'entité. `assertCanBeHeldBy(Client)` lève `\DomainException` si le groupe du client n'est pas celui de l'établissement du droit (`etablissement->getRegion()?->getGroupe()`). Un groupe inconnu ferme l'échec ; un établissement absent lève `\LogicException`. `setHolder()` appelle ce contrôle, sauf pour `null`. Pas de callback de cycle de vie.
- **D-3. Endpoints.** Ils sont dans Crm, sur la ressource `Client`, avec `read: true` pour cloisonner par groupe et rendre 404 sur un client étranger :
  - `GET /clients/{id}/cartes` ;
  - `POST /clients/{id}/cartes` avec `{identifiant}` ;
  - `POST /clients/{id}/cartes/detacher` avec `{droit}`.

  La logique est dans Acces.
- **D-4. Lecture sur le groupe.** Le service `App\Acces\Service\ClientCardPerimeter` énumère les établissements du groupe (`Etablissement` → `Region` → `IDENTITY(reg.groupe) = :g`, de type `uuid`). Pour chacun, il calcule `CalculateurDroits::codesEffectifs($user, $etabId)` puis `autorise($codes, 'acces', 'lire'|'appairer')`, comme `VerifierChaineProcessor:75`. La requête porte sur le porteur (`IDENTITY(d.holder) = :client`) ; le filtrage par établissement se fait en PHP. Aucun total ni compteur.
- **D-5. Écriture du porteur par la fiche.** On passe par un UPDATE SQL conditionnel et paramétré :
  - pour rattacher : `… SET holder_id = UNHEX(:c) WHERE id = UNHEX(:d) AND holder_id IS NULL` ;
  - pour détacher : `… SET holder_id = NULL WHERE id = UNHEX(:d) AND holder_id = UNHEX(:c)`.

  On ne touche pas à `updated_at`, et `holder` n'entre pas dans `AccessProjectionVersionListener::RIGHT_FIELDS`. `setHolder` à l'ORM ne sert qu'à la création d'un droit (import, vente).
- **D-6. Refus uniformes.** Un même 404 « Carte introuvable. » couvre quatre cas : numéro inconnu, carte sans appairage actif, carte hors du groupe du client, carte sans `acces.appairer` ou `acces.lire`. Le 409 « Cette carte a déjà un porteur, détachez-la d'abord. » ne vient qu'après le contrôle de périmètre. Rattacher une carte déjà rattachée au même client rend 200, sans second audit.
- **D-7. Avertissements d'import.** On ajoute la colonne JSON `import_batch.warnings` (migration), au même format que `errors`. L'interface optionnelle `App\Import\Port\RowWarningsInterface::warnings(rows, Etablissement)` est implémentée par `AccessRightRowImporter`. Les avertissements sont stockés à la validation, puis recalculés à l'application, dans la transaction.
- **D-8. Résolution du porteur à l'import.** La colonne `clientexternalref` (normalisée par le parseur) est lue par `holdersByRef(rows, Groupe)` :
  - lots de 1000 références ;
  - requête `IDENTITY(c.groupe) = :g AND c.externalRef IN (:refs)` ;
  - les clients `Anonymise` et `Fusionne` sont écartés ;
  - le groupe est celui de l'établissement du lot.

  Le message est le même, que la référence existe dans un autre groupe ou nulle part : « ligne N : client REF introuvable ou ambigu dans le groupe, carte reprise au porteur ».
- **D-9. Recherche par carte.** `App\Acces\Adapter\CardHolderSupportSearch` implémente `RechercheSupportInterface`. Il suit la chaîne support → appairage actif → `DroitAcces.holder`, puis délègue à `RechercheSupportParSupport` s'il ne trouve rien. L'alias est dans `services.yaml`, sans `AsDecorator`.
- **D-10. `RattacherSupportProcessor`.** Si l'autre client trouvé n'est pas du groupe de `$data`, la réponse est le même 404 que pour un support inconnu, et non plus un 422 qui servait de sonde entre groupes.
- **D-11. Export RGPD.** Il donne toutes les cartes du client, sans filtre par établissement : c'est le droit d'accès de la personne. Il ne contient aucun identifiant interne de droit.
- **D-12. Audit.** `JournalAudit::enregistrer('acces.carte.rattachee'|'acces.carte.detachee', 'DroitAcces', id, établissement du droit)`, avec `['holder' => uuid|null]`. On y met des identifiants, jamais de noms. C'est l'appelant qui flush.

## 2. Étapes

Pour chaque étape :
- `./bin/garde-fous.sh` doit être vert ;
- les tests ciblés passent par `./infra/test-stack.sh run <jeton> <chemins>` ;
- `git checkout -- app/config/reference.php` avant chaque commit ;
- un commit par étape.

1. **Le modèle (G-1)** :
   - migration `Version20261129090000` : `holder_id`, clé étrangère, index, `down()` symétrique. Le SQL vient de `--dump-sql`, et il faut contrôler qu'aucune dérive ne reste ;
   - `DroitAcces` : propriété `$holder` **sans `#[Groups]`**, `getHolder`, `setHolder`, `assertCanBeHeldBy` ;
   - test `tests/Acces/Unit/DroitAccesHolderTest.php` : un client du groupe est accepté et relu après flush (témoin), un autre groupe lève `DomainException`, l'échec est fermé, un droit sans porteur ne change pas.
2. **Rien ne sort (G-9), tests seuls** dans `tests/Acces/Api/DroitAccesHolderNeSortPasTest.php` :
   - aucune clé `holder` ni identifiant client dans `droit:read`, le snapshot terminal ou l'API partenaire ;
   - la version de projection et `updated_at` ne bougent pas quand on pose un porteur. Témoin : une modification de `creditRestant` fait bien avancer la version.
3. **Plomberie des avertissements (G-2)** :
   - migration `Version20261129091000` (`import_batch.warnings`), `ImportBatch::$warnings` (`import_batch:read`), `RowWarningsInterface` ;
   - stockage dans `ValidateImportBatchProcessor` et `ApplyImportBatchProcessor` ;
   - test `tests/Import/Unit/RowWarningsPlumbingTest.php`.
4. **L'import rattache (G-2)** :
   - `AccessRightRowImporter` : `holdersByRef`, `warnings()`, `setHolder` avant `persist` ; réécrire le docblock qui dit « CQ-0 pas fait » ;
   - `Imports.jsx` : colonne `clientExternalRef (facultatif)` ;
   - test `tests/Import/Api/AccessRightHolderImportTest.php` : trois lignes donnent trois cartes, une seule rattachée, et un avertissement sur la ligne 3. Il vérifie aussi deux groupes portant la même référence, le cas anonymisé, et une colonne absente.
5. **L'annulation (G-3)** :
   - message 409 plus clair dans `RevertImportBatchProcessor` ;
   - test `tests/Import/Api/RevertHolderBatchTest.php` : refus, puis succès une fois les cartes annulées, et le cas multi-établissements. Témoin : sans carte rattachée, l'annulation passe ;
   - `ReverseReferenceCheckerTest` étendu.
6. **La vente (G-4)** :
   - `SaleAccessPairingAdapter::linkHolder()`, appelé après `projeter`, dans son propre try/catch : un porteur raté ne bloque jamais la vente. Il ne pose rien si un porteur existe déjà, et journalise sans nom ;
   - test `tests/Acces/Api/VenteIdentifieeHolderTest.php`.
7. **La lecture (G-5)** :
   - port `ClientCardsInterface::list`, DTO `App\Crm\Dto\ClientCardView`, `ClientCardPerimeter`, `ClientCardsAdapter::list` ;
   - états `active`, `expired`, `blocked` ; `ListClientCardsProvider` ; opération `GET /clients/{id}/cartes` (`crm.lire`) ; alias dans `services.yaml` ;
   - test `tests/Acces/Api/ClientCardsListTest.php`.
8. **Rattacher et détacher (G-6)** :
   - `attach` et `detach` dans l'adaptateur (D-5, D-6, D-12) ;
   - `AttachClientCardProcessor` et `DetachClientCardProcessor`, avec `crm.modifier` ;
   - `acces.appairer` est vérifié sur l'établissement de la carte ;
   - test `tests/Acces/Api/ClientCardsAttachTest.php` : réponses 404 identiques, 409, idempotence, concurrence, audit.
9. **La recherche (G-7)** :
   - `CardHolderSupportSearch`, alias, D-10 ;
   - test `tests/Crm/Api/RechercheClientParCarteTest.php`.
10. **Le RGPD (G-8)** :
    - `exportFor` et la section `cards` dans `PersonalDataExportProvider` ;
    - registre T1 et T4 ;
    - test `tests/Crm/Api/PersonalDataExportCardsTest.php`, dont : le lien demeure après anonymisation.
11. **Frontend, bloc « Cartes et titres » (G-5, G-6)** :
    - `api/client.js`, `components/CartesClient.jsx`, montage dans `Clients.jsx` sous `AbonnementsClient`, `capacites` passé depuis `App.jsx` ;
    - règles d'affichage extraites en fonctions pures et testées par `cartesClient.test.js`.
12. **Frontend, avertissements d'import (G-2)** :
    - `Imports.jsx` : bandeau d'avertissement distinct des erreurs, visible aussi sur le lot appliqué ;
    - test node.
13. **Clôture** :
    - décision ajoutée à `COORDINATION/DECISIONS.md` (prochain numéro libre, figé par `--figer`) ;
    - suite PHP complète ;
    - `/verifier-specs` puis `/point-projet`.

## 3. Couverture

| Objectif | Étapes |
|---|---|
| G-1 | 1, 4, 6, 8 |
| G-2 | 3, 4, 12 |
| G-3 | 1, 5 |
| G-4 | 6 |
| G-5 | 7, 11 |
| G-6 | 8, 11 |
| G-7 | 9 |
| G-8 | 10 |
| G-9 | 1, 2, 8 |

## 4. Fiches à produire

Aucune API nouvelle pour le dépôt : tout est déjà employé dans le code. Il reste une question sur Doctrine ORM 3.6 : un `#[ORM\Index]` explicite sur la colonne de clé étrangère produit-il un second index automatique ? La mesure suffit à trancher, par `--dump-sql` puis le contrôle d'absence de dérive.

## 5. Risques, à signaler à Maxime

1. **Client fusionné.** La fusion ne fait pas suivre les cartes, comme elle ne fait pas suivre `Vente.client` ni `Membership.payeur`.
2. **Anonymisation par durée de conservation.** Une carte reprise encore vivante ne compte pas comme « abonnement vivant ». La fiche peut donc être anonymisée alors que la carte reste valable.
3. **Coût de `ClientCardPerimeter`.** Il fait un calcul de droits par établissement du groupe. À mesurer.
4. **Concurrence import et rattachement manuel.** Le dernier geste l'emporte. C'est acceptable, car un droit en cours de création n'a pas encore d'appairage visible.

## 6. Points d'attaque des relectures adversariales

- **`security-reviewer`** :
  - oracles entre groupes et entre établissements : code, corps et délai de réponse sur l'attachement, `rattacher-support` et `?carte=` ;
  - fuite d'existence en lecture ;
  - IDOR sur `detacher` (la recherche doit se faire par droit **et** porteur) ;
  - écriture de `holder_id` sans passer par l'invariant ;
  - message d'avertissement ;
  - périmètre de l'export ;
  - contenu de l'audit ;
  - portée « soi » (`crm.lire_soi`).
- **`relecteur`** :
  - G-9 par les trois chemins ;
  - `updated_at` lu en base ;
  - une vente identifiée ratée ne passe jamais le billet en `Echec` ;
  - les pièges de requête (garde-fous n°14 et n°16, `UNHEX`) ;
  - les migrations ;
  - le français et l'anglais (D5) ;
  - le frontend : `capacites`, l'état vide distinct de l'échec, les actions masquées.

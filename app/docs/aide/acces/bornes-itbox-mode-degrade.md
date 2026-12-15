---
titre: "Bornes d'accès et fonctionnement hors connexion : ce qui est prêt, ce qui ne l'est pas"
categorie: acces-controle
publicCible: agent
portee: global
moduleLie: acces
statut: publie
resume: "Aucune borne ITBOX n'est pilotée aujourd'hui : Fluvia fournit côté serveur la liste locale et la reprise des passages, testées avec une borne simulée ; le pilote ITBOX est en cours d'intégration."
motsCles: [itbox, borne, terminal, mode degrade, hors ligne, synchronisation, liste locale]
---
## En bref

**Aujourd'hui, Fluvia ne pilote aucune borne ITBOX ni aucun lecteur SmartAccess.** Le pilote de ce
matériel est en cours d'intégration avec IT Cotation : tant qu'il n'est pas livré, aucune borne
physique ne télécharge la liste des droits, ne décide d'un passage ni ne remonte ses passages vers
Fluvia, et **il n'existe pas de « mode dégradé » ITBOX utilisable sur un site**. Cet article décrit
uniquement ce que le **serveur** Fluvia sait faire pour accueillir de telles bornes, et ce qui a été
éprouvé avec une borne **simulée**. Il ne dit rien du comportement du matériel réel.

## Ce que le serveur Fluvia sait faire

Un terminal d'accès (borne) s'enrôle dans l'onglet **Terminaux** de l'écran Accès, avec la
référence de son concentrateur. Il reçoit un jeton qui ne lui donne accès qu'aux portes de ce
concentrateur. Avec ce jeton, un terminal peut appeler Fluvia pour :

- **télécharger une liste locale** des droits valides et des supports révoqués, d'abord en entier
  puis par mises à jour successives (seuls les changements depuis la dernière version) ;
- **demander à Fluvia** si un support peut passer, quand le réseau est là ;
- **remonter en lot** les passages qu'elle a décidés seule pendant une coupure. Fluvia les rejoue dans
  l'ordre chronologique, ignore un passage déjà reçu (pas de double décompte), signale un écart
  d'horloge de plus de 5 minutes, et marque en conflit un passage fait avec un support bloqué entre
  temps.

La liste locale indique aussi, pour un **titre de groupe**, combien de personnes un passage fait
entrer. Une borne qui appliquerait cette liste saurait donc accorder le bon nombre de passages ;
Fluvia ne l'a vérifié qu'avec une borne simulée.

L'onglet **Terminaux** affiche, pour chaque borne enrôlée, l'heure de son dernier appel et s'il a
réussi.

## Une base commune pour tous les matériels

Le jour où un pilote de borne est branché, il s'appuie sur une base déjà écrite et testée dans
Fluvia :

- **reconnaissance des badges RFID existants** : un même badge est reconnu, que le lecteur rende son
  numéro en hexadécimal, en hexadécimal inversé ou en décimal. Les badges déjà distribués par le site
  n'ont pas à être réencodés ;
- **décision de passage** : la même règle que le contrôle en ligne (révocation, zones, horaires,
  anti-retour, crédit, jauge, titre de groupe) ;
- **décision hors connexion** sur la liste locale (support connu, non révoqué, porte autorisée,
  période de validité, crédit suffisant pour le groupe), et remontée en lot au retour du réseau. Les
  autres règles (anti-retour, horaires, jauge) ne sont tranchées qu'au rejeu par Fluvia, qui garde le
  dernier mot ;
- **encodage au comptoir** : lire le badge posé sur l'encodeur et, si le poste le sait, y écrire
  l'autorisation avant de l'appairer.

Cette base est éprouvée avec une borne et un encodeur **simulés**, jamais avec un matériel réel.

## Ce qui n'est pas encore livré

- **Le pilote ITBOX / SmartAccess**, en cours d'intégration avec IT Cotation, qui doit fournir le
  protocole d'échange avec ce matériel. Tant qu'il n'est pas livré, Fluvia ne commande l'ouverture
  d'aucune porte physique : la commande d'ouverture passe par un simulateur.
- **Tout comportement du matériel ITBOX en cas de coupure** (quand et comment une borne bascule sur
  sa liste locale, ce qu'elle fait des passages en attente) : Fluvia ne le connaît pas et ne le
  promet pas. Il sera décrit une fois le pilote livré et essayé sur un site.
- **Le poste d'encodage du comptoir** : le modèle d'encodeur n'est pas encore connu. En attendant, un
  badge s'appaire depuis l'onglet **Badges** en saisissant son numéro (ou en le lisant avec un
  lecteur USB qui le tape dans le champ).

## En attendant, sur un site

- **Contrôler un billet** à la main : l'agent saisit ou scanne le code, Fluvia dit s'il est valide.
- **Ouverture manuelle tracée** : l'agent ouvre avec un motif, le passage est horodaté et attribué.
- **Comptage non nominatif** (bébé, accompagnant, exonéré) : le passage compte dans la fréquentation.

## À savoir pour le jour où une borne sera branchée

Par construction, une liste locale n'est qu'une photographie : un blocage décidé après sa dernière
synchronisation n'y figure pas. Un support bloqué entre deux synchronisations pourrait donc encore
passer sur une borne qui décide sur cette liste ; Fluvia marquerait alors le passage **en conflit**
à la remontée, et c'est là qu'il faudrait regarder en cas de litige.

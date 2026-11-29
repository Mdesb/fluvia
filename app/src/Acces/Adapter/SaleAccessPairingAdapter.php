<?php

declare(strict_types=1);

namespace App\Acces\Adapter;

use App\Acces\Entity\Appairage;
use App\Acces\Entity\DroitAcces;
use App\Acces\Entity\Support;
use App\Acces\Enum\ModeAppairage;
use App\Acces\Enum\TypeSupport as TypeSupportAcces;
use App\Acces\Port\ProjectionDroitInterface;
use App\Acces\Service\AppairageHandler;
use App\Crm\Entity\Client;
use App\Vente\Entity\BilletSupport;
use App\Vente\Enum\StatutAppairage;
use App\Vente\Enum\TypeSupport as TypeSupportVente;
use App\Vente\Port\AppairageAccesInterface;
use App\Vente\Service\GenerateurCodeSupport;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Le pont manquant : un billet vendu devient un droit d'accès, sans passer par l'appairage manuel.
 *
 * ── CE QUI MANQUAIT, ET CE QUI NE MANQUAIT PAS ─────────────────────────────────────────────────
 *
 * `ValiderVenteService:149` appelle `$this->appairage->appairer($support)` **à chaque vente**, depuis
 * toujours. Le port était simplement câblé sur `App\Vente\Port\AppairageAccesStub`, qui bascule un
 * statut sur le `BilletSupport` et **ne parle jamais au module Accès**. Résultat mesuré le 30/08 :
 * cinq billets vendus, cinq supports d'accès, et **aucun croisement** — le tourniquet répondait
 * « Support inconnu » à un code qu'il savait pourtant vérifier (la signature HMAC est reconnue par
 * `ValidationPassageHandler`, c'est le `Acces\Entity\Support` qui n'existait pas).
 *
 * Rien n'était donc à écrire du côté vente, ni à inventer côté accès : la projection existe
 * (`ProjectionDroitInterface`), l'appairage existe (`AppairageHandler`), et tous deux fonctionnent.
 * Il manquait **l'implémentation du port**, c'est-à-dire précisément ce que le stub annonçait tenir
 * en attendant.
 *
 * ── ⚠ ON PROJETTE MÊME QUAND LE PRODUIT NE DÉCLARE AUCUNE ZONE (D86, D87) ─────────────────────
 *
 * Jusqu'au 30/08, ce port ne projetait rien pour un produit sans zone : `DroitAcces::ouvre()` rendait
 * alors `true` sur une collection vide, et chaque billet vendu aurait ouvert toutes les portes.
 * Depuis D87, un droit sans espace n'ouvre AUCUNE porte ; et D86 veut que tout billet vendu soit
 * connu du contrôle. On projette donc toujours — le détail est dans `appairer()`.
 *
 * ── ⚠ ET POURQUOI « PAS DE ZONE » N'EST PAS UN ÉCHEC ──────────────────────────────────────────
 *
 * `ValiderVenteService` traite `false` comme un échec d'appairage : le support reste en « echec » et
 * **sa remise est bloquée**. Rendre `false` pour un produit sans zone bloquerait donc la remise de
 * tous les billets de tous les produits — c'est-à-dire casserait toutes les ventes aujourd'hui.
 *
 * Et ce serait faux au fond : **un produit sans zone ne rate pas son appairage.** Il réussit, et le
 * droit projeté n'ouvre aucune porte tant qu'aucune zone n'est déclarée (D87). On rend donc `true` :
 * le billet est remis.
 *
 * `false` reste réservé à un vrai échec — un code déjà appairé, un support bloqué — c'est-à-dire aux
 * cas où remettre le billet serait une faute.
 */
final class SaleAccessPairingAdapter implements AppairageAccesInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProjectionDroitInterface $projection,
        private readonly AppairageHandler $pairings,
        private readonly GenerateurCodeSupport $codeGenerator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function appairer(BilletSupport $support): bool
    {
        // Filet défensif hérité du stub : l'identifiant est normalement posé par
        // `ValiderVenteService::creerSupport()`. Un appelant direct du port (ré-appairage) peut
        // arriver sans.
        if ($support->getIdentifiantSupport() === null) {
            $support->setIdentifiantSupport($this->codeGenerator->genererPourType($support->getType()));
        }

        $identifier = (string) $support->getIdentifiantSupport();

        // Conservé du stub : `ECHEC…` simule un refus d'appairage (CA-12). Ce n'est pas décoratif —
        // c'est le seul moyen d'éprouver le chemin d'échec depuis un test de bout en bout.
        if (str_starts_with($identifier, 'ECHEC')) {
            $support->setStatutAppairage(StatutAppairage::Echec);

            return false;
        }

        $establishment = $support->getVente()?->getEtablissement();

        // ⚠ `LigneVente::getProduit()` REND UN `Uuid`, PAS UN `Produit`.
        //
        // C'est le patron D2 : une référence vers un autre module est une colonne `uuid` nue, sans
        // relation Doctrine. Le nom du getter est trompeur pour qui vient d'`Offre`, où `getProduit()`
        // rend bien l'entité — deux méthodes homonymes, deux formes. Une première version appelait
        // `->getId()` dessus : « Call to undefined method UuidV4::getId() », en pleine validation de
        // vente. Vérifier la signature, jamais deviner d'après le nom.
        $productRef = $support->getLigne()?->getProduit();

        if ($establishment === null) {
            // Sans établissement, ni la projection ni le cloisonnement ne sont calculables. On ne
            // devine pas : on n'ouvre rien, et on ne bloque pas la remise pour autant.
            $support->setStatutAppairage(StatutAppairage::Actif);

            return true;
        }

        // ⚠ IL N'Y A PLUS DE GARDE DE ZONE ICI, ET SON RETRAIT A DEMANDÉ DEUX CHANGEMENTS DANS
        // L'ORDRE INVERSE DE CELUI QU'ON CROIT.
        //
        // Jusqu'au 30/08, cette méthode ne projetait RIEN quand le produit ne déclarait aucune zone.
        // C'était nécessaire : `DroitAcces::ouvre()` rendait alors `true` sur une collection vide —
        // un droit sans espace ouvrait TOUT. Projeter sans condition aurait fait de chaque billet
        // vendu un passe-partout des huit espaces, silencieusement.
        //
        // ⚠ Mais cette garde était FAUSSE, pas seulement prudente. D86 : un billet vendu doit
        // TOUJOURS être connu du contrôle d'accès, même sans zone — sinon l'agent qui contrôle à la
        // main, là où il n'y a pas de matériel, n'a **rien à interroger**. Ne rien projeter rendait
        // le billet inexistant côté accès, ce qui est exactement le cas que Maxime a signalé.
        //
        // Une seule condition traitait donc deux besoins opposés : ne pas ouvrir toutes les portes,
        // et rester vérifiable. `ouvre()` strict (D87, posé par `allaccess-8e`) prend le premier ;
        // cette méthode garde le second.
        //
        // L'ORDRE ÉTAIT CONTRE-INTUITIF ET IL A ÉTÉ TENU : l'inversion d'abord, le retrait ensuite.
        // Dans l'autre sens, chaque billet vendu serait devenu un passe-partout entre les deux.

        // ⚠ UN BILLET EST SON CODE ; UNE CARTE EST UN OBJET QU'ON PREND DANS UN TIROIR.
        //
        // Un billet imprime EST son identifiant : le papier sort de l'imprimante avec le code
        // dessus, et il n'existait pas avant la vente. Une carte est un support physique VIERGE
        // qu'un agent choisit et associe au droit — son identifiant existe avant la vente, et ce
        // n'est pas celui que la vente genere.
        //
        // Appairer une carte a la vente lierait donc le droit a un code que personne ne porte, et
        // empecherait ensuite d'y lier la vraie carte : « Support deja appaire a un droit actif ».
        // 15 tests de `CardRechargeTest` l'ont dit, et l'en-tete de leur fichier explique pourquoi
        // l'appairage explicite est « precondition sine qua non » pour une carte.
        //
        // ⚠ Et ce n'est pas une exception technique : c'est la seule difference qui compte ici. On
        // n'automatise que ce dont la vente CONNAIT le support, parce qu'elle vient de le fabriquer.
        if (in_array($support->getType(), [TypeSupportVente::Carte, TypeSupportVente::Bracelet], true)) {
            $support->setStatutAppairage(StatutAppairage::Actif);

            return true;
        }

        try {
            // La projection est rejouee dans TOUS les cas : c'est elle qui rafraichit le credit
            // restant d'une carte. `StubProjectionDroit` distingue deja une premiere projection
            // d'une re-projection — il n'applique la validite qu'a la premiere, pour ne pas
            // reinitialiser celle d'une carte rechargee.
            $right = $this->projection->projeter($support->getId(), $establishment);

            // ⚠ MAIS ON N'APPAIRE PAS DEUX FOIS, ET LA NUANCE A COUTE 15 TESTS.
            //
            // Appairer, c'est LIER un support neuf a un droit. Recharger, c'est CREDITER un support
            // qui l'est deja. Les deux passent par ce meme port, et se ressemblent au point qu'on
            // les confond — mais `AppairageHandler` refuse le second, a juste titre :
            // « Support deja appaire a un droit actif : revocation prealable requise (CA-2). »
            //
            // Le refus etait correct ; c'est l'appel qui ne l'etait pas. Tant que ma garde de zone
            // existait, une recharge ne projetait rien et le cas restait invisible : le retrait de
            // la garde ne l'a pas cree, il l'a REVELE.
            $existant = $this->em->getRepository(Support::class)->findOneBy(['identifiant' => $identifier]);
            $dejaAppaire = $existant instanceof Support
                && null !== $this->em->getRepository(Appairage::class)->findOneBy(['support' => $existant, 'actif' => true]);

            if (!$dejaAppaire) {
                $this->pairings->appairer(
                    $identifier,
                    $this->accessType($support->getType()),
                    $right,
                    ModeAppairage::Caisse,
                    $establishment,
                );
                // Le porteur n'est posé qu'à la PREMIÈRE projection d'un billet, une fois l'appairage
                // réussi (revue, étapes 6-7) : une recharge ne doit pas re-rattacher une carte
                // détachée à la main, ni donner au payeur d'une recharge une carte qui n'est pas la
                // sienne ; un appairage raté ne laisse pas de droit orphelin rattaché à une fiche.
                $this->linkHolder($support, $right);
            }
        } catch (\Throwable $e) {
            // ⚠ UN ÉCHEC ICI NE DOIT PAS ANNULER LA VENTE. `appairer()` est appelé DANS la
            // transaction de validation : laisser remonter un conflit ferait échouer un encaissement
            // déjà accepté par le client. Le contrat du port prévoit exactement ce cas — `false`
            // bloque la remise du support, ce qui est la bonne sanction : le billet n'ouvrira rien,
            // donc il ne doit pas être remis comme s'il ouvrait.
            $this->logger->error('Appairage à la vente refusé par le module Accès.', [
                'support' => (string) $support->getId(),
                'identifiant' => $identifier,
                'raison' => $e->getMessage(),
            ]);

            $support->setStatutAppairage(StatutAppairage::Echec);

            return false;
        }

        $support->setStatutAppairage(StatutAppairage::Actif);

        return true;
    }

    /**
     * CQ-0 (G-4) : une vente identifiée pose la fiche client comme porteur du droit projeté.
     *
     * ⚠ UN PORTEUR RATÉ NE BLOQUE JAMAIS LA VENTE. Le porteur est une commodité de lecture (« les
     * cartes de ce client ») ; l'encaissement est déjà accepté et le billet doit être remis. Toute
     * refus de l'entité est donc avalé ici, journalisé sans nom, et ne touche pas au statut d'appairage.
     *
     * On ne pose rien si un porteur existe déjà : une re-projection (recharge) ne doit pas écraser
     * un rattachement fait à la main depuis. Un client d'un autre groupe est refusé par l'entité
     * (`DroitAcces::setHolder`, D-2) : la vente passe, sans porteur.
     */
    private function linkHolder(BilletSupport $support, DroitAcces $right): void
    {
        try {
            $clientId = $support->getVente()?->getClient();
            if ($clientId === null || $right->getHolder() !== null) {
                return;
            }

            $client = $this->em->getRepository(Client::class)->find($clientId);
            if (!$client instanceof Client) {
                $this->logger->warning('Porteur non posé à la vente : fiche client introuvable.', [
                    'droit' => (string) $right->getId(),
                    'client' => (string) $clientId,
                ]);

                return;
            }

            $right->setHolder($client);
        } catch (\LogicException $e) {
            // Seuls les refus de l'entité (autre groupe, groupe inconnu — DomainException hérite de
            // LogicException) sont avalés. Une erreur de base n'est pas « un porteur raté » : la
            // masquer laisserait la vente continuer sur un EntityManager fermé (revue sécurité).
            $this->logger->warning('Porteur non posé à la vente : la vente continue sans porteur.', [
                'droit' => (string) $right->getId(),
                'raison' => $e::class,
            ]);
        }
    }

    public function invalider(BilletSupport $support): void
    {
        $support->setStatutAppairage(StatutAppairage::Invalide);

        $identifier = $support->getIdentifiantSupport();
        if ($identifier === null) {
            return;
        }

        // ⚠ ET ON RÉVOQUE AUSSI CÔTÉ ACCÈS, SANS QUOI L'ANNULATION SERAIT DÉCORATIVE.
        //
        // Le stub se contentait du statut côté vente. Maintenant que l'appairage existe réellement,
        // ne pas le révoquer laisserait un billet annulé continuer d'ouvrir la porte — un défaut que
        // le stub ne pouvait pas avoir, et que son remplacement introduirait si on l'oubliait.
        $accessSupport = $this->em->getRepository(Support::class)->findOneBy(['identifiant' => $identifier]);
        if (!$accessSupport instanceof Support) {
            return;
        }

        $activePairing = $this->em->getRepository(Appairage::class)->findOneBy(['support' => $accessSupport, 'actif' => true]);
        if ($activePairing instanceof Appairage) {
            $this->pairings->revoquer($activePairing);
        }
    }

    /**
     * Le type côté vente décrit ce qu'on remet au client ; le type côté accès décrit la technologie
     * lue par l'équipement. La correspondance est de présentation — la validation d'un passage
     * retrouve le support par son identifiant, jamais par son type.
     */
    private function accessType(TypeSupportVente $type): TypeSupportAcces
    {
        return match ($type) {
            TypeSupportVente::Wallet => TypeSupportAcces::Wallet,
            TypeSupportVente::Carte, TypeSupportVente::Bracelet => TypeSupportAcces::Rfid,
            default => TypeSupportAcces::Qr,
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Acces\Api;

use App\Acces\Adapter\SaleAccessPairingAdapter;
use App\Acces\Entity\Appairage;
use App\Acces\Entity\DroitAcces;
use App\Acces\Entity\Support;
use App\Caisse\Entity\Caisse;
use App\Caisse\Entity\PointDeVente;
use App\Crm\DataFixtures\CrmFixtures;
use App\Crm\Entity\Client as CrmClient;
use App\Crm\Enum\TypeClient;
use App\DataFixtures\SocleFixtures;
use App\Offre\DataFixtures\OffreFixtures;
use App\Offre\Entity\Produit;
use App\Organisation\Entity\Etablissement;
use App\Securite\Entity\Utilisateur;
use App\Securite\Service\ContexteEtablissement;
use App\Tests\Acces\AccesApiTestCase;
use App\Vente\DataFixtures\VenteFixtures;
use App\Vente\Entity\BilletSupport;
use App\Vente\Enum\StatutAppairage;
use Doctrine\ORM\EntityManagerInterface;

/**
 * G-4 (CQ-0) : une vente identifiée pose la fiche client comme porteur du droit projeté.
 *
 * ⚠ Le témoin est le premier test : sans lui, « vente anonyme : aucun porteur » et « autre groupe :
 * aucun porteur » passeraient aussi si la vente ne posait jamais rien.
 */
final class VenteIdentifieeHolderTest extends AccesApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get(CrmFixtures::class)->load($this->em());
    }

    public function testUneVenteIdentifieePoseLePorteur(): void
    {
        $client = $this->newClient(SocleFixtures::ETAB_A_NOM);

        $sale = $this->sellEntry((string) $client->getId());

        $right = $this->rightOf($sale['identifier']);
        self::assertSame((string) $client->getId(), (string) $right->getHolder()?->getId());
    }

    public function testUneVenteAnonymeNePoseAucunPorteur(): void
    {
        $sale = $this->sellEntry(null);

        // Le droit existe (témoin) : c'est bien l'absence de porteur qui est mesurée.
        self::assertNull($this->rightOf($sale['identifier'])->getHolder());
    }

    public function testUnClientDUnAutreGroupeNeBloquePasLaVente(): void
    {
        $stranger = $this->newClient(CrmFixtures::ETAB_C_NOM);

        $sale = $this->sellEntry((string) $stranger->getId());

        $this->em()->clear();
        $billet = $this->em()->find(BilletSupport::class, $sale['support']);
        self::assertSame(StatutAppairage::Actif, $billet?->getStatutAppairage(), 'Le billet est remis, pas en échec.');
        self::assertNull($this->rightOf($sale['identifier'])->getHolder(), 'Aucun porteur d\'un autre groupe.');
    }

    public function testUneReProjectionNEcrasePasLePorteur(): void
    {
        $first = $this->newClient(SocleFixtures::ETAB_A_NOM);
        $second = $this->newClient(SocleFixtures::ETAB_A_NOM);
        $sale = $this->sellEntry((string) $first->getId());

        $right = $this->rightOf($sale['identifier']);
        self::assertSame((string) $first->getId(), (string) $right->getHolder()?->getId());
        $right->setHolder($this->em()->find(CrmClient::class, $second->getId()));
        $this->em()->flush();
        $this->em()->clear();

        $billet = $this->em()->find(BilletSupport::class, $sale['support']);
        self::assertInstanceOf(BilletSupport::class, $billet);
        static::getContainer()->get(SaleAccessPairingAdapter::class)->appairer($billet);
        $this->em()->flush();
        $this->em()->clear();

        self::assertSame(
            (string) $second->getId(),
            (string) $this->rightOf($sale['identifier'])->getHolder()?->getId(),
            'Le porteur posé depuis ne doit pas être écrasé par la vente.',
        );
    }

    public function testUneCarteDetacheeNEstPasReRattacheeParUneReProjection(): void
    {
        $buyer = $this->newClient(SocleFixtures::ETAB_A_NOM);
        $sale = $this->sellEntry((string) $buyer->getId());
        $right = $this->rightOf($sale['identifier']);
        self::assertNotNull($right->getHolder(), 'témoin : la vente identifiée a posé le porteur');
        $right->setHolder(null);
        $this->em()->flush();
        $this->em()->clear();

        $billet = $this->em()->find(BilletSupport::class, $sale['support']);
        self::assertInstanceOf(BilletSupport::class, $billet);
        static::getContainer()->get(SaleAccessPairingAdapter::class)->appairer($billet);
        $this->em()->flush();

        self::assertNull($this->rightOf($sale['identifier'])->getHolder(), 'une recharge ne re-rattache pas une carte détachée');
    }

    private function rightOf(string $identifier): DroitAcces
    {
        $this->em()->clear();
        $support = $this->em()->getRepository(Support::class)->findOneBy(['identifiant' => $identifier]);
        self::assertNotNull($support, 'Le support doit exister côté Accès.');
        $pairing = $this->em()->getRepository(Appairage::class)->findOneBy(['support' => $support, 'actif' => true]);
        self::assertNotNull($pairing, 'Le support doit avoir un appairage actif.');
        $right = $pairing->getDroit();
        self::assertInstanceOf(DroitAcces::class, $right);

        return $right;
    }

    private function newClient(string $establishmentName): CrmClient
    {
        $site = $this->em()->getRepository(Etablissement::class)->findOneBy(['nom' => $establishmentName]);
        self::assertInstanceOf(Etablissement::class, $site);
        $client = (new CrmClient())->setType(TypeClient::Physique)->setGroupe($site->getRegion()?->getGroupe())
            ->setEtablissementCreation($site)->setNom('Porteur ' . bin2hex(random_bytes(3)));
        $this->em()->persist($client);
        $this->em()->flush();

        return $client;
    }

    /** @return array{identifier: string, support: string} */
    private function sellEntry(?string $clientId): array
    {
        $client = static::createClient();
        $client->disableReboot();

        $token = $this->jeton($client, SocleFixtures::ADMIN_EMAIL, SocleFixtures::ADMIN_MDP);
        $idA = $this->idEtablissement(SocleFixtures::ETAB_A_NOM);
        $headers = ['auth_bearer' => $token, 'headers' => [ContexteEtablissement::HEADER => $idA]];

        $session = $client->request('POST', '/api/sessions-caisse/ouvrir', $headers + [
            'json' => [
                'pointDeVente' => '/api/point_de_ventes/' . $this->entite(PointDeVente::class, ['libelle' => VenteFixtures::PDV_LIBELLE])->getId(),
                'caisse' => '/api/caisses/' . $this->entite(Caisse::class, ['libelle' => VenteFixtures::CAISSE_LIBELLE])->getId(),
                'regisseur' => '/api/utilisateurs/' . $this->entite(Utilisateur::class, ['email' => SocleFixtures::ADMIN_EMAIL])->getId(),
                'codeRegisseur' => 'CODE-REGIE-2026',
                'fondDeCaisse' => '50.00',
            ],
        ])->toArray();

        $body = ['session' => '/api/session_caisses/' . $session['id']];
        if ($clientId !== null) {
            $body['client'] = $clientId;
        }
        $sale = $client->request('POST', '/api/ventes', $headers + ['json' => $body])->toArray();

        $client->request('POST', '/api/ventes/' . $sale['id'] . '/lignes', $headers + [
            'json' => [
                'produit' => '/api/produits/' . $this->entite(Produit::class, ['libelleRecherche' => OffreFixtures::PRODUIT_ENTREE])->getId(),
                'typeTarif' => '/api/type_tarifs/' . $this->idTarif(OffreFixtures::TARIF_PLEIN),
                'quantite' => 1,
            ],
        ]);
        self::assertResponseIsSuccessful("ajout de la ligne d'entrée");

        $client->request('POST', '/api/ventes/' . $sale['id'] . '/paiements', $headers + ['json' => ['moyen' => 'cb']]);
        $client->request('POST', '/api/ventes/' . $sale['id'] . '/valider', $headers + ['json' => []]);
        self::assertResponseIsSuccessful('validation de la vente');

        $this->em()->clear();
        /** @var list<BilletSupport> $supports */
        $supports = $this->em()->getRepository(BilletSupport::class)->findBy(['vente' => $sale['id']]);
        self::assertCount(1, $supports);
        self::assertNotNull($supports[0]->getIdentifiantSupport());

        return ['identifier' => (string) $supports[0]->getIdentifiantSupport(), 'support' => (string) $supports[0]->getId()];
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em;
    }
}

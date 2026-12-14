<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use App\Acces\DataFixtures\AccesFixtures;
use App\Acces\Entity\DroitAcces;
use App\Acces\Entity\EspaceAcces;
use App\Acces\Entity\ProductAccessZone;
use App\Acces\Enum\TypeDroitAcces;
use App\Crm\DataFixtures\CrmFixtures;
use App\Crm\Entity\Client as CrmClient;
use App\DataFixtures\SocleFixtures;
use App\Offre\DataFixtures\OffreFixtures;
use App\Offre\Entity\Produit;
use App\Organisation\Entity\Etablissement;
use App\Tests\Import\ImportApiTestCase;
use App\Vente\DataFixtures\VenteFixtures;

/**
 * #364 (CQ-0, G-3) — on ne défait pas un lot clients dont une carte porte encore un client.
 *
 * Le refus doit tenir même quand la carte est dans un AUTRE établissement du groupe : le client est
 * du groupe, et le message ne dit pas où se trouve la carte.
 */
final class RevertHolderBatchTest extends ImportApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $container = static::getContainer();
        $em = $this->em();
        foreach ([OffreFixtures::class, VenteFixtures::class, AccesFixtures::class, CrmFixtures::class] as $classe) {
            $container->get($classe)->load($em);
        }
        self::ensureKernelShutdown();
    }

    public function testACustomerBatchWithAttachedCardsCannotBeRevertedUntilTheCardsAre(): void
    {
        [$http, $entete] = $this->adminSurA();
        $this->declareZone();
        $code = $this->entite(Produit::class, ['libelleRecherche' => OffreFixtures::PRODUIT_GOLD])->getCode();
        $fin = (new \DateTimeImmutable('+3 months'))->format('Y-m-d');

        $clients = $this->deposit($http, $entete, "externalRef;type;nom\nCLI-1;physique;Porteur\n", 'customers', 'clients.csv');
        $http->request('POST', '/api/imports/' . $clients['id'] . '/appliquer', $entete);
        self::assertResponseIsSuccessful();
        $cards = $this->deposit($http, $entete, "externalRef;supportIdentifiant;produit;dateFin;clientExternalRef\nOLD-1;HOLD-1;$code;$fin;CLI-1\n", 'subscribers', 'cartes.csv');
        self::assertSame('validated', $cards['status'], json_encode($cards['errors'] ?? null));
        $http->request('POST', '/api/imports/' . $cards['id'] . '/appliquer', $entete);
        self::assertResponseIsSuccessful();

        $refus = $http->request('POST', '/api/imports/' . $clients['id'] . '/annuler', $entete);
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('carte rattachée', $refus->toArray(false)['detail'] ?? $refus->getContent(false));
        self::assertSame(1, $this->em()->getRepository(CrmClient::class)->count(['nom' => 'Porteur']), 'rien n\'est supprimé');

        // On annule les cartes, puis les clients.
        $http->request('POST', '/api/imports/' . $cards['id'] . '/annuler', $entete);
        self::assertResponseIsSuccessful();
        $http->request('POST', '/api/imports/' . $clients['id'] . '/annuler', $entete);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame(0, $this->em()->getRepository(CrmClient::class)->count(['nom' => 'Porteur']));
    }

    public function testWithoutAnyAttachedCardTheCustomerBatchIsReverted(): void
    {
        [$http, $entete] = $this->adminSurA();
        $clients = $this->deposit($http, $entete, "externalRef;type;nom\nCLI-2;physique;Sans carte\n", 'customers', 'clients.csv');
        $http->request('POST', '/api/imports/' . $clients['id'] . '/appliquer', $entete);
        self::assertResponseIsSuccessful();

        // Une carte qui existe mais SANS porteur ne retient pas le lot.
        $this->em()->persist((new DroitAcces())->setSourceType(TypeDroitAcces::Abonnement)->setEtablissement($this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_A_NOM])));
        $this->em()->flush();

        $http->request('POST', '/api/imports/' . $clients['id'] . '/annuler', $entete);
        self::assertResponseIsSuccessful();
    }

    public function testACardOfAnotherEstablishmentOfTheSameGroupAlsoBlocksAndStaysUnnamed(): void
    {
        [$http, $entete] = $this->adminSurA();
        $clients = $this->deposit($http, $entete, "externalRef;type;nom\nCLI-3;physique;Partagé\n", 'customers', 'clients.csv');
        $http->request('POST', '/api/imports/' . $clients['id'] . '/appliquer', $entete);
        self::assertResponseIsSuccessful();

        $holder = $this->entite(CrmClient::class, ['nom' => 'Partagé']);
        $siteB = $this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_B_NOM]);
        $this->em()->persist((new DroitAcces())->setSourceType(TypeDroitAcces::Abonnement)->setEtablissement($siteB)->setHolder($holder));
        $this->em()->flush();

        $refus = $http->request('POST', '/api/imports/' . $clients['id'] . '/annuler', $entete);
        self::assertResponseStatusCodeSame(409);
        $corps = $refus->getContent(false);
        self::assertNotEmpty($corps, 'sinon l\'absence du nom ne prouverait rien');
        self::assertStringContainsString('annulation refusée', $corps);
        self::assertStringNotContainsString(SocleFixtures::ETAB_B_NOM, $corps, 'le refus ne nomme pas l\'établissement de la carte');
        self::assertStringNotContainsString((string) $siteB->getId(), $corps);
        $this->em()->clear();
        self::assertSame(1, $this->em()->getRepository(CrmClient::class)->count(['nom' => 'Partagé']));
    }

    /** @param array<string, mixed> $entete @return array<string, mixed> */
    private function deposit(\ApiPlatform\Symfony\Bundle\Test\Client $http, array $entete, string $csv, string $type, string $name): array
    {
        return $http->request('POST', '/api/imports', $entete + ['json' => [
            'type' => $type, 'fileName' => $name, 'mimeType' => 'text/csv', 'content' => base64_encode($csv),
        ]])->toArray(false);
    }

    private function declareZone(): void
    {
        $produit = $this->entite(Produit::class, ['libelleRecherche' => OffreFixtures::PRODUIT_GOLD]);
        $espace = $this->entite(EspaceAcces::class, ['libelle' => AccesFixtures::ESPACE_LIBELLE]);
        $etab = $this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_A_NOM]);
        $this->em()->persist((new ProductAccessZone($produit->getId(), $espace))->setEstablishment($etab));
        $this->em()->flush();
        $this->em()->clear();
    }
}

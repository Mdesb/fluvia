<?php

declare(strict_types=1);

namespace App\Tests\Crm\Api;

use App\Acces\Entity\Appairage;
use App\Acces\Entity\DroitAcces;
use App\Acces\Entity\Support;
use App\Acces\Enum\ModeAppairage;
use App\Acces\Enum\TypeDroitAcces;
use App\Acces\Enum\TypeSupport;
use App\Crm\DataFixtures\CrmFixtures;
use App\Crm\Entity\Client as CrmClient;
use App\Crm\Enum\PrivacyRequestOrigin;
use App\Crm\Enum\StatutClient;
use App\Crm\Enum\TypeClient;
use App\Crm\Service\EffacementRgpdHandler;
use App\DataFixtures\SocleFixtures;
use App\Organisation\Entity\Etablissement;
use App\Securite\Entity\Utilisateur;
use App\Tests\Acces\AccesApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * G-8 (CQ-0, D-11) : l'export RGPD d'une personne liste ses cartes ; l'anonymisation laisse le lien.
 *
 * ⚠ Le témoin positif (la carte du porteur figure dans l'export) donne son sens à « cards vide » :
 * sans lui, ce test passerait aussi si la section ne contenait jamais rien.
 */
final class PersonalDataExportCardsTest extends AccesApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get(CrmFixtures::class)->load($this->em());
    }

    public function testLExportDUnPorteurContientSesCartesDeTousLesEtablissements(): void
    {
        $client = $this->newClient();
        $this->newCard($client, SocleFixtures::ETAB_A_NOM, 'EXPORT-A');
        $this->newCard($client, SocleFixtures::ETAB_B_NOM, 'EXPORT-B');

        $export = $this->export($client)->toArray();

        self::assertSame(1, $export['version']);
        self::assertCount(2, $export['cards']);
        $byNumber = array_column($export['cards'], null, 'supportNumber');
        self::assertSame(SocleFixtures::ETAB_A_NOM, $byNumber['EXPORT-A']['establishment']);
        self::assertSame(SocleFixtures::ETAB_B_NOM, $byNumber['EXPORT-B']['establishment']);
        self::assertSame('active', $byNumber['EXPORT-A']['state']);
        self::assertSame(['supportNumber', 'product', 'establishment', 'validFrom', 'validUntil', 'state'], array_keys($byNumber['EXPORT-A']));
        // Aucun identifiant interne de droit ni d'établissement dans la section.
        $raw = (string) json_encode($export['cards']);
        foreach ($this->em()->getRepository(DroitAcces::class)->findBy(['holder' => $client]) as $right) {
            self::assertStringNotContainsString((string) $right->getId(), $raw);
        }
        self::assertStringNotContainsString($this->idEtablissement(SocleFixtures::ETAB_B_NOM), $raw);
    }

    public function testUnClientSansCarteDonneCardsVide(): void
    {
        $export = $this->export($this->newClient())->toArray();

        self::assertArrayHasKey('cards', $export);
        self::assertSame([], $export['cards']);
    }

    public function testApresAnonymisationLeDroitGardeSonPorteurEtLaCarteResteVisible(): void
    {
        $client = $this->newClient();
        $this->newCard($client, SocleFixtures::ETAB_A_NOM, 'ANONYME-1');
        $clientId = $client->getId();

        $admin = $this->entite(Utilisateur::class, ['email' => SocleFixtures::ADMIN_EMAIL]);
        $handler = static::getContainer()->get(EffacementRgpdHandler::class);
        $handler->anonymiseWithoutRequest($this->em()->find(CrmClient::class, $clientId), PrivacyRequestOrigin::Purge, $admin);
        $this->em()->flush();
        $this->em()->clear();

        $right = $this->em()->getRepository(DroitAcces::class)->findOneBy(['holder' => $clientId]);
        self::assertInstanceOf(DroitAcces::class, $right, 'le droit garde son porteur');
        self::assertSame($clientId->toRfc4122(), $right->getHolder()?->getId()->toRfc4122());

        $fiche = $this->em()->find(CrmClient::class, $clientId);
        self::assertSame(StatutClient::Anonymise, $fiche->getStatut());
        self::assertNull($fiche->getNom());

        [$http, $entete] = $this->adminSurA();
        $cards = $http->request('GET', '/api/clients/' . $clientId . '/cartes', $entete)->toArray();
        self::assertSame(['ANONYME-1'], array_column($cards, 'supportNumber'));
    }

    public function testUnClientDUnAutreGroupeRend404(): void
    {
        $stranger = $this->newClient(CrmFixtures::ETAB_C_NOM);
        $this->newCard($stranger, CrmFixtures::ETAB_C_NOM, 'ETRANGER-1');

        $this->export($stranger, 404);
    }

    private function export(CrmClient $client, int $status = 200): \Symfony\Contracts\HttpClient\ResponseInterface
    {
        [$http, $entete] = $this->adminSurA();
        $response = $http->request('GET', '/api/clients/' . $client->getId() . '/personal-data-export', $entete);
        self::assertResponseStatusCodeSame($status);

        return $response;
    }

    private function newClient(string $establishmentName = SocleFixtures::ETAB_A_NOM): CrmClient
    {
        $site = $this->em()->getRepository(Etablissement::class)->findOneBy(['nom' => $establishmentName]);
        self::assertInstanceOf(Etablissement::class, $site);
        $client = (new CrmClient())->setType(TypeClient::Physique)->setGroupe($site->getRegion()?->getGroupe())
            ->setEtablissementCreation($site)->setNom('Porteur ' . bin2hex(random_bytes(3)));
        $this->em()->persist($client);
        $this->em()->flush();

        return $client;
    }

    private function newCard(CrmClient $client, string $establishmentName, string $number): void
    {
        $site = $this->em()->getRepository(Etablissement::class)->findOneBy(['nom' => $establishmentName]);
        self::assertInstanceOf(Etablissement::class, $site);

        $right = (new DroitAcces())->setSourceType(TypeDroitAcces::Abonnement)->setEtablissement($site)
            ->setFenetreFin(new \DateTimeImmutable('+30 days'));
        $right->setHolder($this->em()->find(CrmClient::class, $client->getId()));
        $support = (new Support())->setIdentifiant($number)->setType(TypeSupport::Rfid)->setEtablissement($site);
        $pairing = (new Appairage())->setSupport($support)->setDroit($right)->setMode(ModeAppairage::Caisse)
            ->setEtablissement($site);
        $this->em()->persist($right);
        $this->em()->persist($support);
        $this->em()->persist($pairing);
        $this->em()->flush();
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Acces\Unit;

use App\Acces\Entity\DroitAcces;
use App\Acces\Enum\TypeDroitAcces;
use App\Crm\DataFixtures\CrmFixtures;
use App\Crm\Entity\Client as CrmClient;
use App\Crm\Enum\TypeClient;
use App\DataFixtures\SocleFixtures;
use App\Organisation\Entity\Etablissement;
use App\Organisation\Entity\Groupe;
use App\Organisation\Entity\Region;
use App\Tests\Acces\AccesApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * G-1 (CQ-0) : le porteur d'un droit est un client DU GROUPE de l'établissement du droit.
 *
 * ⚠ Le témoin positif est le premier test : un porteur du groupe est accepté ET relu après flush.
 * Sans lui, les refus ci-dessous passeraient aussi si `setHolder()` refusait tout.
 */
final class DroitAccesHolderTest extends AccesApiTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $this->em = $em;
        static::getContainer()->get(CrmFixtures::class)->load($em);
    }

    public function testUnClientDuGroupeEstAccepteEtRelu(): void
    {
        $droit = $this->newRight();
        $client = $this->clientOfGroup(SocleFixtures::ETAB_A_NOM);

        $droit->setHolder($client);
        $this->em->persist($droit);
        $this->em->flush();
        $id = $droit->getId();
        $this->em->clear();

        $reloaded = $this->em->find(DroitAcces::class, $id);
        self::assertInstanceOf(DroitAcces::class, $reloaded);
        self::assertSame((string) $client->getId(), (string) $reloaded->getHolder()?->getId());
    }

    public function testUnClientDUnAutreGroupeEstRefuseEtRienNEstPose(): void
    {
        $droit = $this->newRight();
        $stranger = $this->clientOfGroup(CrmFixtures::ETAB_C_NOM);

        try {
            $droit->setHolder($stranger);
            self::fail('Un client d\'un autre groupe doit être refusé.');
        } catch (\DomainException) {
            self::assertNull($droit->getHolder(), 'Le refus ne laisse aucun porteur à moitié posé.');
        }

        // Le même client est accepté par un droit de SON groupe : le refus vient du groupe, pas du client.
        $droitC = $this->newRight(CrmFixtures::ETAB_C_NOM);
        $droitC->setHolder($stranger);
        self::assertSame($stranger, $droitC->getHolder());
    }

    public function testUnDroitPorteNeChangePasDEtablissementHorsDuGroupe(): void
    {
        $droit = $this->newRight();
        $droit->setHolder($this->clientOfGroup(SocleFixtures::ETAB_A_NOM));
        $siteA = $droit->getEtablissement();
        $siteC = $this->em->getRepository(Etablissement::class)->findOneBy(['nom' => CrmFixtures::ETAB_C_NOM]);
        self::assertInstanceOf(Etablissement::class, $siteC);

        try {
            $droit->setEtablissement($siteC);
            self::fail('Un droit porté ne doit pas passer dans un établissement d\'un autre groupe.');
        } catch (\DomainException) {
            self::assertSame($siteA, $droit->getEtablissement(), 'Le refus laisse l\'établissement d\'origine.');
        }

        // Témoin : le même déplacement d'un droit SANS porteur passe.
        $free = $this->newRight();
        $free->setEtablissement($siteC);
        self::assertSame($siteC, $free->getEtablissement());
    }

    public function testLEchecEstFermeSurUnGroupeInconnu(): void
    {
        $droit = $this->newRight();

        // Client sans groupe.
        $orphanClient = (new CrmClient())->setType(TypeClient::Physique)->setNom('Sans groupe');
        try {
            $droit->setHolder($orphanClient);
            self::fail('Un client sans groupe doit être refusé.');
        } catch (\DomainException) {
            self::assertNull($droit->getHolder());
        }

        // Établissement du droit sans région, donc sans groupe.
        $orphanSite = (new Etablissement())->setNom('Site sans région');
        $orphanRight = (new DroitAcces())->setSourceType(TypeDroitAcces::Abonnement)->setEtablissement($orphanSite);
        try {
            $orphanRight->setHolder($this->clientOfGroup(SocleFixtures::ETAB_A_NOM));
            self::fail('Un établissement sans groupe doit refuser tout porteur.');
        } catch (\DomainException) {
            self::assertNull($orphanRight->getHolder());
        }

        // Région sans groupe.
        $orphanSite->setRegion((new Region())->setNom('Région sans groupe'));
        try {
            $orphanRight->setHolder($this->clientOfGroup(SocleFixtures::ETAB_A_NOM));
            self::fail('Une région sans groupe doit refuser tout porteur.');
        } catch (\DomainException) {
            self::assertNull($orphanRight->getHolder());
        }
    }

    public function testUnDroitSansEtablissementLeveUneLogicException(): void
    {
        $droit = (new DroitAcces())->setSourceType(TypeDroitAcces::Abonnement);

        try {
            $droit->setHolder($this->clientOfGroup(SocleFixtures::ETAB_A_NOM));
            self::fail('Un droit sans établissement doit refuser tout porteur.');
        } catch (\LogicException $e) {
            // DomainException hérite de LogicException : on exige la classe exacte.
            self::assertSame(\LogicException::class, $e::class);
        }
    }

    public function testUnDroitSansPorteurNeChangePas(): void
    {
        $droit = $this->newRight();
        self::assertNull($droit->getHolder(), 'Par défaut : la carte est au porteur.');

        $droit->setHolder(null);
        $this->em->persist($droit);
        $this->em->flush();
        $id = $droit->getId();
        $this->em->clear();

        self::assertNull($this->em->find(DroitAcces::class, $id)?->getHolder());

        // Retirer un porteur posé est permis, y compris pour un droit sans établissement.
        $withHolder = $this->newRight()->setHolder($this->clientOfGroup(SocleFixtures::ETAB_A_NOM));
        $withHolder->setHolder(null);
        self::assertNull($withHolder->getHolder());
    }

    private function newRight(string $establishmentName = SocleFixtures::ETAB_A_NOM): DroitAcces
    {
        $site = $this->em->getRepository(Etablissement::class)->findOneBy(['nom' => $establishmentName]);
        self::assertInstanceOf(Etablissement::class, $site);

        return (new DroitAcces())->setSourceType(TypeDroitAcces::Abonnement)->setEtablissement($site);
    }

    /** Un client persisté dans le groupe de l'établissement donné. */
    private function clientOfGroup(string $establishmentName): CrmClient
    {
        $site = $this->em->getRepository(Etablissement::class)->findOneBy(['nom' => $establishmentName]);
        self::assertInstanceOf(Etablissement::class, $site);
        $group = $site->getRegion()?->getGroupe();
        self::assertInstanceOf(Groupe::class, $group);

        $client = (new CrmClient())->setType(TypeClient::Physique)->setGroupe($group)
            ->setEtablissementCreation($site)->setNom('Porteur ' . bin2hex(random_bytes(3)));
        $this->em->persist($client);
        $this->em->flush();

        return $client;
    }
}
